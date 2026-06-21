<?php
require_once __DIR__ . '/includes/auth.php';

start_app_session();

$googleConfig = require __DIR__ . '/config/google.php';

if (
    empty($googleConfig['client_id'])
    || empty($googleConfig['client_secret'])
    || empty($googleConfig['redirect_uri'])
) {
    header('Location: /glambook/login.php?error=google_config');
    exit;
}

$state = bin2hex(random_bytes(16));
$_SESSION['google_oauth_state'] = $state;

$query = http_build_query([
    'client_id' => $googleConfig['client_id'],
    'redirect_uri' => $googleConfig['redirect_uri'],
    'response_type' => 'code',
    'scope' => 'openid email profile',
    'state' => $state,
    'access_type' => 'online',
    'prompt' => 'select_account',
]);

header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $query);
exit;
