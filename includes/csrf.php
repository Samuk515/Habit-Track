<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function generateCsrfToken(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(mixed $token): bool
{
    if (!is_string($_SESSION['csrf_token'] ?? null)
        || !is_string($token)
        || $token === ''
    ) {
        return false;
    }
    // hash_equals() prevents timing-attack comparison of the token
    return hash_equals($_SESSION['csrf_token'], $token);
}

function csrfTokenInput(): string
{
    return '<input type="hidden" name="csrf_token" value="'
        . htmlspecialchars(generateCsrfToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '">';
}

function requireValidCsrfToken(mixed $token = null): void
{
    $token ??= $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    if (!verifyCsrfToken($token)) {
        http_response_code(403);
        exit('Invalid request. Reload the page and try again.');
    }
}