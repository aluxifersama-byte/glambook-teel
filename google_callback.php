<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';

function write_google_debug(string $message): void
{
    error_log('[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, 3, __DIR__ . '/google_oauth_debug.log');
}

function redirect_google_error(string $code, string $debugMessage = ''): void
{
    if ($debugMessage !== '') {
        write_google_debug($debugMessage);
    }

    header('Location: /glambook/login.php?error=' . urlencode($code));
    exit;
}

function post_form(string $url, array $data, string $label): ?array
{
    $body = http_build_query($data);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false || $statusCode < 200 || $statusCode >= 300) {
            $safeError = 'no response';
            $decodedResponse = is_string($response) ? json_decode($response, true) : null;

            if (is_array($decodedResponse) && isset($decodedResponse['error'])) {
                $safeError = $decodedResponse['error'];
            } elseif ($curlError !== '') {
                $safeError = $curlError;
            }

            write_google_debug($label . ' failed. HTTP ' . $statusCode . '. Reason: ' . $safeError);

            return null;
        }

        return json_decode($response, true);
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $body,
            'timeout' => 15,
        ],
    ]);

    $response = @file_get_contents($url, false, $context);

    if ($response === false) {
        write_google_debug($label . ' failed using file_get_contents.');
    }

    return $response === false ? null : json_decode($response, true);
}

function get_json_with_bearer(string $url, string $accessToken): ?array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false || $statusCode < 200 || $statusCode >= 300) {
            write_google_debug('Google userinfo failed. HTTP ' . $statusCode . '. Reason: ' . ($curlError ?: 'invalid response'));

            return null;
        }

        return json_decode($response, true);
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "Authorization: Bearer {$accessToken}\r\n",
            'timeout' => 15,
        ],
    ]);

    $response = @file_get_contents($url, false, $context);

    if ($response === false) {
        write_google_debug('Google userinfo failed using file_get_contents.');
    }

    return $response === false ? null : json_decode($response, true);
}

function base64url_decode_json(string $value): ?array
{
    $remainder = strlen($value) % 4;

    if ($remainder) {
        $value .= str_repeat('=', 4 - $remainder);
    }

    $json = base64_decode(strtr($value, '-_', '+/'));

    return $json === false ? null : json_decode($json, true);
}

function decode_google_id_token(string $idToken, string $clientId): ?array
{
    $parts = explode('.', $idToken);

    if (count($parts) !== 3) {
        return null;
    }

    $payload = base64url_decode_json($parts[1]);

    if (!is_array($payload)) {
        return null;
    }

    if (($payload['aud'] ?? '') !== $clientId) {
        return null;
    }

    if (isset($payload['exp']) && (int) $payload['exp'] < time()) {
        return null;
    }

    return $payload;
}

function google_placeholder_phone(PDO $pdo): string
{
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $candidate = 'g' . substr(bin2hex(random_bytes(8)), 0, 14);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE phone_number = :phone_number');
        $stmt->execute(['phone_number' => $candidate]);

        if ((int) $stmt->fetchColumn() === 0) {
            return $candidate;
        }
    }

    return 'g' . substr(preg_replace('/[^a-z0-9]/i', '', uniqid('', true)), 0, 14);
}

function google_phone_needs_setup(?string $phoneNumber): bool
{
    $phoneNumber = trim($phoneNumber ?? '');

    return (bool) preg_match('/^(g_[0-9]+|gclient[0-9]+|g[a-f0-9]{14})$/i', $phoneNumber);
}

function clean_google_name(?string $value, string $fallback): string
{
    $value = trim($value ?? '');

    return $value === '' ? $fallback : substr($value, 0, 120);
}

start_app_session();

if (isset($_GET['error'])) {
    redirect_google_error('google_cancelled', 'Google returned an error before the callback could continue.');
}

$state = $_GET['state'] ?? '';
$expectedState = $_SESSION['google_oauth_state'] ?? '';
unset($_SESSION['google_oauth_state']);

if ($state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
    redirect_google_error('google_state', 'Google state verification failed.');
}

$code = $_GET['code'] ?? '';

if ($code === '') {
    redirect_google_error('google_failed', 'Google callback did not include an authorization code.');
}

$googleConfig = require __DIR__ . '/config/google.php';

$tokenData = post_form('https://oauth2.googleapis.com/token', [
    'code' => $code,
    'client_id' => $googleConfig['client_id'] ?? '',
    'client_secret' => $googleConfig['client_secret'] ?? '',
    'redirect_uri' => $googleConfig['redirect_uri'] ?? '',
    'grant_type' => 'authorization_code',
], 'Google token exchange');

if (empty($tokenData['access_token'])) {
    redirect_google_error('google_token', 'Google token exchange did not return an access token.');
}

$googleUser = get_json_with_bearer('https://www.googleapis.com/oauth2/v3/userinfo', $tokenData['access_token']);

if (!$googleUser && !empty($tokenData['id_token'])) {
    $googleUser = decode_google_id_token($tokenData['id_token'], $googleConfig['client_id'] ?? '');
}

$googleId = trim($googleUser['sub'] ?? '');
$email = trim($googleUser['email'] ?? '');
$firstName = clean_google_name($googleUser['given_name'] ?? '', 'Google');
$lastName = clean_google_name($googleUser['family_name'] ?? '', 'Client');

if ($googleId === '' || $email === '') {
    redirect_google_error('google_failed', 'Google profile was missing required subject or email.');
}

try {
    $pdo = get_db_connection();

    $stmt = $pdo->prepare(
        'SELECT user_id, phone_number, email, role, password_hash, is_active
         FROM users
         WHERE google_id = :google_id
         LIMIT 1'
    );
    $stmt->execute(['google_id' => $googleId]);
    $user = $stmt->fetch();

    if ($user) {
        if ($user['role'] !== 'client' || (int) $user['is_active'] !== 1) {
            redirect_google_error('google_not_allowed', 'Google ID matched a non-client or inactive account.');
        }

        login_user($user);
        if (google_phone_needs_setup($user['phone_number'] ?? '')) {
            header('Location: /glambook/google_phone_setup.php');
            exit;
        }

        header('Location: /glambook/client_dashboard.php');
        exit;
    }

    $stmt = $pdo->prepare(
        'SELECT user_id, phone_number, email, role, password_hash, is_active
         FROM users
         WHERE email = :email
         LIMIT 1'
    );
    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch();

    if ($user) {
        if ($user['role'] !== 'client') {
            redirect_google_error('google_client_only', 'Google email matched a staff account.');
        }

        if ((int) $user['is_active'] !== 1) {
            redirect_google_error('google_not_allowed', 'Google email matched an inactive client account.');
        }

        $authProvider = empty($user['password_hash']) ? 'google' : 'hybrid';

        $stmt = $pdo->prepare(
            'UPDATE users
             SET google_id = :google_id, auth_provider = :auth_provider
             WHERE user_id = :user_id'
        );
        $stmt->execute([
            'google_id' => $googleId,
            'auth_provider' => $authProvider,
            'user_id' => $user['user_id'],
        ]);

        $user['google_id'] = $googleId;
        login_user($user);
        if (google_phone_needs_setup($user['phone_number'] ?? '')) {
            header('Location: /glambook/google_phone_setup.php');
            exit;
        }

        header('Location: /glambook/client_dashboard.php');
        exit;
    }

    $pdo->beginTransaction();

    $phonePlaceholder = google_placeholder_phone($pdo);

    $stmt = $pdo->prepare(
        'INSERT INTO users
            (phone_number, email, role, google_id, auth_provider, password_hash, is_active)
         VALUES
            (:phone_number, :email, \'client\', :google_id, \'google\', NULL, 1)'
    );
    $stmt->execute([
        'phone_number' => $phonePlaceholder,
        'email' => $email,
        'google_id' => $googleId,
    ]);

    $userId = (int) $pdo->lastInsertId();

    $stmt = $pdo->prepare(
        'INSERT INTO client_profiles
            (client_id, fname, lname, allergies_text, allergies_consent, reward_points_balance, no_show_count)
         VALUES
            (:client_id, :fname, :lname, NULL, 0, 0, 0)'
    );
    $stmt->execute([
        'client_id' => $userId,
        'fname' => $firstName,
        'lname' => $lastName,
    ]);

    $pdo->commit();

    login_user([
        'user_id' => $userId,
        'role' => 'client',
        'email' => $email,
        'phone_number' => $phonePlaceholder,
    ]);

    header('Location: /glambook/google_phone_setup.php');
    exit;
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    redirect_google_error('google_failed', 'Database error during Google login. SQLSTATE: ' . $exception->getCode());
}
