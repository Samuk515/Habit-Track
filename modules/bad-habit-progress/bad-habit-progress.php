<?php
declare(strict_types=1);
require __DIR__ . '/../../includes/auth.php';
requireLogin();
require __DIR__ . '/../../includes/functions.php';
require __DIR__ . '/../../includes/db.php';
require __DIR__ . '/../../includes/csrf.php';

$userId = (int) $_SESSION['user_id'];
$errors = [];

$habitId = $_GET['habit_id'] ?? ($_POST['habit_id'] ?? '');
if (filter_var($habitId, FILTER_VALIDATE_INT) === false) {
    die('Invalid habit.');
}
$habitId = (int) $habitId;

$ownerStmt = mysqli_prepare($conn, 'SELECT HABIT.habit_id, HABIT.habit_name, HABIT.habit_nature FROM HABIT
    INNER JOIN CATEGORY ON HABIT.category_id = CATEGORY.category_id
    WHERE HABIT.habit_id = ? AND CATEGORY.user_id = ?');
mysqli_stmt_bind_param($ownerStmt, 'ii', $habitId, $userId);
mysqli_stmt_execute($ownerStmt);
$ownerResult = mysqli_stmt_get_result($ownerStmt);
$habit = mysqli_fetch_assoc($ownerResult);
mysqli_stmt_close($ownerStmt);

if (!$habit) {
    die('Habit not found.');
}
if ($habit['habit_nature'] !== 'bad') {
    die('This page only applies to bad habits.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $value = trim($_POST['value'] ?? '');
        $unit = trim($_POST['unit'] ?? '');
        $notes = trim($_POST['notes'] ?? '');

        if ($value === '') {
            $value = null;
        } elseif (!preg_match('/^(?:\d+(?:\.\d{1,3})?|\.\d{1,3})$/', $value)
            || !is_finite((float) $value)) {
            $errors[] = 'Value must be a valid number.';
        } else {
            $value = (float) $value;
            if ($value < 0 || $value > 999999999.999) {
                $errors[] = 'Value must be between 0 and 999999999.999.';
            }
        }

        if ($unit === '') {
            $unit = null;
        } elseif (strlen($unit) > 30) {
            $errors[] = 'Unit must be 30 characters or less.';
        }

        if (strlen($notes) > 255) {
            $errors[] = 'Notes must be 255 characters or less.';
        }

        if (empty($errors)) {
            $stmt = mysqli_prepare($conn, 'INSERT INTO BAD_HABIT_OCCURRENCE (habit_id, occurred_at, value, unit, notes) VALUES (?, NOW(), ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'idss', $habitId, $value, $unit, $notes);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            redirect('bad-habit-progress.php?habit_id=' . $habitId);
        }
    }

    if ($action === 'delete') {
        $occurrenceId = $_POST['occurrence_id'] ?? '';

        if (filter_var($occurrenceId, FILTER_VALIDATE_INT) === false) {
            $errors[] = 'Invalid occurrence.';
        }

        if (empty($errors)) {
            $occurrenceId = (int) $occurrenceId;

            $stmt = mysqli_prepare($conn, 'DELETE FROM BAD_HABIT_OCCURRENCE WHERE occurrence_id = ? AND habit_id = ?');
            mysqli_stmt_bind_param($stmt, 'ii', $occurrenceId, $habitId);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            redirect('bad-habit-progress.php?habit_id=' . $habitId);
        }
    }
}

$progressStmt = mysqli_prepare($conn, 'SELECT occurrence_id, occurred_at, value, unit, notes
    FROM BAD_HABIT_OCCURRENCE
    WHERE habit_id = ?
    ORDER BY occurred_at DESC, occurrence_id DESC');
mysqli_stmt_bind_param($progressStmt, 'i', $habitId);
mysqli_stmt_execute($progressStmt);
$progressResult = mysqli_stmt_get_result($progressStmt);
$progressEntries = mysqli_fetch_all($progressResult, MYSQLI_ASSOC);
mysqli_stmt_close($progressStmt);
?>
<!DOCTYPE html>
<html>
<head>
  <title>Progress — Habit Track</title>
  <link rel="stylesheet" href="/assets/css/style.css">
  <link rel="stylesheet" href="bad-habit-progress.css?v=20260801-2">
</head>
<body>
  <div class="app-layout">
    <div class="sidebar">
      <?php require __DIR__ . '/../../includes/logo.php'; ?>
      <a href="../dashboard/dashboard.php" class="nav-item">Dashboard</a>
      <a href="../habits/habits.php" class="nav-item active">Habits</a>
      <a href="../categories/categories.php" class="nav-item">Categories</a>
      <a href="../reminders/reminders.php" class="nav-item">Reminders</a>
      <a href="../calendar/calendar.php" class="nav-item">Calendar</a>
      <a href="../settings/settings.php" class="nav-item">Settings</a>
      <div class="sidebar-footer">
        <form method="POST" action="../auth/logout.php" class="logout-form">
          <?php echo csrfTokenInput(); ?>
          <button type="submit" class="nav-item">Logout</button>
        </form>
      </div>
    </div>
    <div class="main-content">
      <a href="../habits/habits.php" class="back-link">← Back to Habits</a>
      <div class="page-header">
        <h1><?php echo htmlspecialchars($habit['habit_name']); ?> — Progress</h1>
      </div>

      <?php foreach ($errors as $err): ?>
        <div class="error-box"><?php echo htmlspecialchars($err); ?></div>
      <?php endforeach; ?>

      <div class="auth-card progress-form-card">
        <form method="POST" action="bad-habit-progress.php?habit_id=<?php echo $habitId; ?>">
          <?php echo csrfTokenInput(); ?>
          <input type="hidden" name="action" value="add">
          <input type="hidden" name="habit_id" value="<?php echo $habitId; ?>">

          <div class="field"><input type="number" name="value" step="any" min="0" placeholder="Quantity (optional)"></div>
          <div class="field"><input type="text" name="unit" maxlength="30" placeholder="Unit (optional, e.g. cigarettes)"></div>
          <div class="field"><input type="text" name="notes" placeholder="Notes — what happened, any trigger?"></div>

          <button type="submit" class="btn-primary btn-danger">Add entry</button>
        </form>
      </div>

      <?php if (empty($progressEntries)): ?>
        <div class="empty-state"><p>No occurrences recorded yet.</p></div>
      <?php else: ?>
        <div class="progress-list">
          <?php foreach ($progressEntries as $p): ?>
            <div class="auth-card progress-card">
              <div>
                <div class="progress-date"><?php echo htmlspecialchars($p['occurred_at']); ?></div>
                <div class="progress-value">
                  <?php echo $p['value'] !== null ? htmlspecialchars(formatDecimalValue((float) $p['value']) . ($p['unit'] ? ' ' . $p['unit'] : '')) : 'Occurred'; ?>
                </div>
                <?php if ($p['notes']): ?>
                  <div class="progress-notes"><?php echo htmlspecialchars($p['notes']); ?></div>
                <?php endif; ?>
              </div>
              <form method="POST" action="bad-habit-progress.php?habit_id=<?php echo $habitId; ?>">
                <?php echo csrfTokenInput(); ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="habit_id" value="<?php echo $habitId; ?>">
                <input type="hidden" name="occurrence_id" value="<?php echo $p['occurrence_id']; ?>">
                <button type="submit" class="btn-delete">Delete</button>
              </form>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
  <script src="/assets/js/reminder-notifications.js"></script>
</body>
</html>