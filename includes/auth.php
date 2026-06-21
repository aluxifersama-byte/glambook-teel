<?php

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

function is_logged_in(): bool
{
    start_app_session();

    return isset($_SESSION['user_id']);
}

function current_user(): ?array
{
    start_app_session();

    if (!is_logged_in()) {
        return null;
    }

    return [
        'user_id' => (int) $_SESSION['user_id'],
        'role' => $_SESSION['role'] ?? '',
        'email' => $_SESSION['email'] ?? '',
        'phone_number' => $_SESSION['phone_number'] ?? '',
    ];
}

function current_user_id(): ?int
{
    start_app_session();

    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}

function current_user_role(): ?string
{
    start_app_session();

    return $_SESSION['role'] ?? null;
}

function login_user(array $user): void
{
    start_app_session();
    session_regenerate_id(true);

    $_SESSION['user_id'] = (int) $user['user_id'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['email'] = $user['email'];
    $_SESSION['phone_number'] = $user['phone_number'];
}

function logout_user(): void
{
    start_app_session();
    session_unset();
    session_destroy();
}

function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: /glambook/login.php');
        exit;
    }
}

function require_role($roles): void
{
    require_login();

    $allowedRoles = is_array($roles) ? $roles : [$roles];

    if (!in_array(current_user_role(), $allowedRoles, true)) {
        header('Location: /glambook/login.php');
        exit;
    }
}
