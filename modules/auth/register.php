<?php
declare(strict_types=1);
require_once '../../includes/db.php';
require_once '../../includes/csrf.php';
require_once '../../includes/email_verification.php';
global $conn;

$errors = [];
$name = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();

    $nameInput = $_POST['name'] ?? '';
    $emailInput = $_POST['email'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $confirmPasswordInput = $_POST['confirm_password'] ?? '';
    $name = is_string($nameInput) ? trim($nameInput) : '';
    $email = is_string($emailInput) ? trim($emailInput) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';
    $confirmPassword = is_string($confirmPasswordInput) ? $confirmPasswordInput : '';

    // 1. Validate everything BEFORE any database write
    if ($name === '' || $email === '' || $password === '') {
        $errors[] = 'All fields are required.';
    }
    if (empty($errors) && strlen($name) > 100) {
        $errors[] = 'Name must be 100 bytes or fewer.';
    }
    if (empty($errors) && strlen($email) > 150) {
        $errors[] = 'Email address must be 150 bytes or fewer.';
    }
    if (empty($errors) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (empty($errors) && (strlen($password) < 8 || strlen($password) > 72)) {
        $errors[] = 'Password must be between 8 and 72 bytes.';
    }
    if (empty($errors) && $password !== $confirmPassword) {
        $errors[] = 'Passwords do not match.';
    }

    // 2. Uniqueness check — only runs if the basic checks passed
    if (empty($errors)) {
        $checkStmt = mysqli_prepare($conn, 'SELECT user_id FROM USER WHERE email = ?');
        mysqli_stmt_bind_param($checkStmt, 's', $email);
        mysqli_stmt_execute($checkStmt);
        $checkResult = mysqli_stmt_get_result($checkStmt);

        if (mysqli_fetch_assoc($checkResult)) {
            $errors[] = 'An account with this email already exists.';
        }
        mysqli_stmt_close($checkStmt);
    }

    // 3. Write only after every validation branch above is clean
    if (empty($errors)) {
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

        $insertStmt = mysqli_prepare(
            $conn,
            'INSERT INTO USER (name, email, password, email_verified_at, created_at) VALUES (?, ?, ?, NULL, NOW())'
        );
        mysqli_stmt_bind_param($insertStmt, 'sss', $name, $email, $hashedPassword);

        if (mysqli_stmt_execute($insertStmt)) {
            $userId = mysqli_insert_id($conn);
            mysqli_stmt_close($insertStmt);
            $verification = createEmailVerificationToken($conn, (int) $userId);
            $emailSent = sendVerificationEmail($email, $name, $verification['token'], $verification['code']);

            header('Location: /modules/auth/login.php?registered=1&verification_sent=' . ($emailSent ? '1' : '0'));
            exit;
        }

        $errors[] = 'Registration failed. Please try again.';
        mysqli_stmt_close($insertStmt);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Register — Habit Track</title>
<link rel="stylesheet" href="auth.css">
</head>
<body>
<div class="auth-wrapper">
    <div class="auth-card">
        <?php require_once '../../includes/logo.php'; ?>
        <h1 class="auth-title">Create your account</h1>

        <?php if (!empty($errors)): ?>
        <div class="auth-errors">
            <ul>
                <?php foreach ($errors as $error): ?>
                <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <form method="POST" action="register.php" novalidate>
            <?= csrfTokenInput() ?>
            <label for="name">Full name</label>
            <input type="text" id="name" name="name" value="<?= htmlspecialchars($name) ?>" maxlength="100" required>

            <label for="email">Email</label>
            <input type="email" id="email" name="email" value="<?= htmlspecialchars($email) ?>" maxlength="150" required>

            <label for="password">Password</label>
            <div class="password-field">
                <input type="password" id="password" name="password" required minlength="8" maxlength="72">
                <button type="button" class="toggle-password" data-target="password" aria-label="Show password">👁</button>
            </div>

            <label for="confirm_password">Confirm password</label>
            <div class="password-field">
                <input type="password" id="confirm_password" name="confirm_password" required minlength="8" maxlength="72">
                <button type="button" class="toggle-password" data-target="confirm_password" aria-label="Show password">👁</button>
            </div>
            <p id="match-feedback" class="match-feedback"></p>

            <button type="submit" id="submit-btn" class="btn-submit">Create account</button>
        </form>

        <p class="auth-switch">Already have an account? <a href="login.php">Log in</a></p>
    </div>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.5.1/jquery.min.js" integrity="sha512-bLT0Qm9VnAYZDflyKcBaQ2gg0hSYNQrJ8RilYldYQ1FxQYoCLtUjuuRuZo+fjqhx/qtq/1itJ0C2ejDxltZVFg==" crossorigin="anonymous"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery-validate/1.19.5/jquery.validate.js"></script>
<script src="register.js"></script>
<script src="auth.js"></script>
</body>
</html>
