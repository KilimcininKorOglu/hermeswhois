<?php
/**
 * Saves the theme that a visitor chose with the button of the header.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/page-parts.php';

const THEME_COOKIE_SECONDS = 31536000;

header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

if (is_foreign_origin()) {
    http_response_code(403);
    exit;
}

$theme = $_POST['theme'] ?? null;

if (!is_string($theme) || !isset(THEME_COLORS[$theme])) {
    http_response_code(400);
    exit;
}

setcookie('theme', $theme, [
    'expires' => time() + THEME_COOKIE_SECONDS,
    'path' => '/',
    'secure' => str_starts_with(site_origin(), 'https://'),
    'httponly' => true,
    'samesite' => 'Lax',
]);
http_response_code(204);
