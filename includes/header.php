<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';

start_app_session();

$pageTitle = $pageTitle ?? page_title('Home');
$bodyClass = $bodyClass ?? '';
$mainClass = $mainClass ?? 'page-shell';
$showSiteHeader = $showSiteHeader ?? true;
$assetVersion = (string) (@filemtime(__DIR__ . '/../assets/css/style.css') ?: time());
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Rounded:opsz,wght,FILL,GRAD@24,500,0,0">
    <link rel="stylesheet" href="<?= e(app_url('assets/css/style.css?v=' . $assetVersion)) ?>">
</head>
<body class="<?= e($bodyClass) ?>">
    <?php if ($showSiteHeader): ?>
        <header class="site-header">
            <a class="brand" href="<?= e(app_url()) ?>">GlamBook</a>
            <nav class="main-nav" aria-label="Main navigation">
                <a href="<?= e(app_url()) ?>">Home</a>
                <?php if (is_logged_in()): ?>
                    <a href="<?= e(app_url('logout.php')) ?>">Logout</a>
                <?php else: ?>
                    <a href="<?= e(app_url('login.php')) ?>">Login</a>
                <?php endif; ?>
            </nav>
        </header>
    <?php endif; ?>

    <main class="<?= e($mainClass) ?>">
