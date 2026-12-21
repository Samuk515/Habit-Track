<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/csrf.php';

function assertCsrf(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
}

$token = generateCsrfToken();
assertCsrf(verifyCsrfToken($token), 'Generated CSRF token should validate.');
assertCsrf(!verifyCsrfToken('invalid-token'), 'Invalid CSRF token should be rejected.');
assertCsrf(!verifyCsrfToken(['invalid']), 'Non-string CSRF token should be rejected.');
assertCsrf(str_contains(csrfTokenInput(), 'name="csrf_token"'), 'CSRF input helper should render the expected field.');

echo "CSRF tests passed.\n";
