<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db.php';

function current_client_context(): array
{
    $currentUser = current_user();

    $context = [
        'user_id' => $currentUser['user_id'] ?? 0,
        'name' => $currentUser['email'] ?? 'Client',
        'first_name' => 'Client',
        'last_name' => '',
        'email' => $currentUser['email'] ?? '',
        'phone_number' => $currentUser['phone_number'] ?? '',
        'allergies_text' => '',
        'allergies_consent' => 0,
        'reward_points_balance' => 0,
        'no_show_count' => 0,
        'initial' => 'C',
    ];

    if (!$currentUser) {
        return $context;
    }

    try {
        $pdo = get_db_connection();
        $stmt = $pdo->prepare(
            'SELECT fname, lname, allergies_text, allergies_consent, reward_points_balance, no_show_count
             FROM client_profiles
             WHERE client_id = :client_id
             LIMIT 1'
        );
        $stmt->execute(['client_id' => $currentUser['user_id']]);
        $profile = $stmt->fetch();

        if ($profile) {
            $fullName = trim($profile['fname'] . ' ' . $profile['lname']);

            $context['name'] = $fullName !== '' ? $fullName : $context['name'];
            $context['first_name'] = $profile['fname'];
            $context['last_name'] = $profile['lname'];
            $context['allergies_text'] = $profile['allergies_text'] ?? '';
            $context['allergies_consent'] = (int) $profile['allergies_consent'];
            $context['reward_points_balance'] = (int) $profile['reward_points_balance'];
            $context['no_show_count'] = (int) $profile['no_show_count'];
        }
    } catch (PDOException $exception) {
        // Keep the page usable if the local database is temporarily unavailable.
    }

    $context['initial'] = strtoupper(substr($context['name'], 0, 1));

    return $context;
}
