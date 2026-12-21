<?php
declare(strict_types=1);
require __DIR__ . '/../../includes/auth.php';
requireLogin();
require __DIR__ . '/../../includes/functions.php';
require __DIR__ . '/../../includes/db.php';
require __DIR__ . '/../../includes/csrf.php';

$userId = (int) $_SESSION['user_id'];
$errors = [];
$failedHabitValue = null;
$failedHabitId = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'toggle_done') {

        $habitId = $_POST['habit_id'] ?? '';

        if (filter_var($habitId, FILTER_VALIDATE_INT) === false) {
            $errors[] = 'Invalid habit selected.';
        } else {
            $habitId = (int) $habitId;
        }

        // Ownership check — HABIT has no user_id column directly, so
        // this walks HABIT -> CATEGORY -> user_id, same JOIN pattern
        // used everywhere else below HABIT in the schema.
        if (empty($errors)) {
            $ownerStmt = mysqli_prepare($conn, 'SELECT HABIT.habit_id, HABIT.habit_name, HABIT.habit_nature,
                (SELECT COUNT(*) FROM SUBTASK WHERE SUBTASK.habit_id = HABIT.habit_id AND SUBTASK.is_optional = 0) AS required_subtasks
                FROM HABIT
                INNER JOIN CATEGORY ON HABIT.category_id = CATEGORY.category_id
                WHERE HABIT.habit_id = ? AND CATEGORY.user_id = ?');
            mysqli_stmt_bind_param($ownerStmt, 'ii', $habitId, $userId);
            mysqli_stmt_execute($ownerStmt);
            $ownerResult = mysqli_stmt_get_result($ownerStmt);
            $habit = mysqli_fetch_assoc($ownerResult);
            mysqli_stmt_close($ownerStmt);

            if (!$habit) {
                $errors[] = 'Habit not found.';
            } elseif ($habit['habit_nature'] !== 'good') {
                $errors[] = 'Bad habits are logged as occurrences, not completed check-ins.';
            } elseif ((int) $habit['required_subtasks'] > 0) {
                $errors[] = 'Complete the required subtasks to mark this habit done.';
            }
        }

        // Only touch HABIT_LOG once ownership is confirmed and the
        // habit id is a validated int — no write before both checks pass.
        if (empty($errors)) {
            $logStmt = mysqli_prepare($conn, 'SELECT log_id FROM HABIT_LOG WHERE habit_id = ? AND log_date = CURDATE() AND subtask_id IS NULL');
            mysqli_stmt_bind_param($logStmt, 'i', $habitId);
            mysqli_stmt_execute($logStmt);
            $logResult = mysqli_stmt_get_result($logStmt);
            $todayLog = mysqli_fetch_assoc($logResult);
            mysqli_stmt_close($logStmt);

            if ($todayLog) {
                $logId = (int) $todayLog['log_id'];
              $clearEventStmt = mysqli_prepare($conn, 'DELETE FROM CALENDAR_EVENT WHERE ref_id = ?');
              mysqli_stmt_bind_param($clearEventStmt, 'i', $logId);
              mysqli_stmt_execute($clearEventStmt);
              mysqli_stmt_close($clearEventStmt);

                $deleteStmt = mysqli_prepare($conn, 'DELETE FROM HABIT_LOG WHERE log_id = ?');
                mysqli_stmt_bind_param($deleteStmt, 'i', $logId);
                mysqli_stmt_execute($deleteStmt);
                mysqli_stmt_close($deleteStmt);
            } else {
                $insertStmt = mysqli_prepare($conn, "INSERT INTO HABIT_LOG (habit_id, log_date, status) VALUES (?, CURDATE(), 'done')");
                mysqli_stmt_bind_param($insertStmt, 'i', $habitId);
                mysqli_stmt_execute($insertStmt);
              $logId = (int) mysqli_insert_id($conn);
                mysqli_stmt_close($insertStmt);

              $eventLabel = $habit['habit_name'];
              $eventStmt = mysqli_prepare($conn, "INSERT INTO CALENDAR_EVENT (user_id, habit_id, label, event_date, event_type, ref_id) VALUES (?, ?, ?, CURDATE(), 'habit_log', ?)");
              mysqli_stmt_bind_param($eventStmt, 'iisi', $userId, $habitId, $eventLabel, $logId);
              mysqli_stmt_execute($eventStmt);
              mysqli_stmt_close($eventStmt);
            }

            calculateAndSaveStreak($conn, $habitId);

            redirect('dashboard.php');
        }
    }

    if ($action === 'log_value') {
        $habitId = $_POST['habit_id'] ?? '';
        $valueRaw = trim($_POST['habit_value'] ?? '');
        $failedHabitValue = $valueRaw;
        $failedHabitId = (string) $habitId;

        if (filter_var($habitId, FILTER_VALIDATE_INT) === false) {
            $errors[] = 'Invalid habit selected.';
        } else {
            $habitId = (int) $habitId;
        }

        if (empty($errors)) {
            $ownerStmt = mysqli_prepare($conn, 'SELECT HABIT.habit_id, HABIT.habit_name, HABIT.habit_nature,
                HABIT.measurement_type, HABIT.target_value, HABIT.target_min_value,
                HABIT.target_max_value, HABIT.target_unit,
                (SELECT COUNT(*) FROM SUBTASK WHERE SUBTASK.habit_id = HABIT.habit_id AND SUBTASK.is_optional = 0) AS required_subtasks
                FROM HABIT
                INNER JOIN CATEGORY ON HABIT.category_id = CATEGORY.category_id
                WHERE HABIT.habit_id = ? AND CATEGORY.user_id = ?');
            mysqli_stmt_bind_param($ownerStmt, 'ii', $habitId, $userId);
            mysqli_stmt_execute($ownerStmt);
            $ownerResult = mysqli_stmt_get_result($ownerStmt);
            $habit = mysqli_fetch_assoc($ownerResult);
            mysqli_stmt_close($ownerStmt);

            if (!$habit || $habit['habit_nature'] !== 'good') {
                $errors[] = 'Habit not found.';
            } elseif ((int) $habit['required_subtasks'] > 0) {
                $errors[] = 'Log this habit through its required subtasks.';
            } elseif (in_array($habit['measurement_type'], ['boolean', 'partial'], true)) {
                $errors[] = 'This habit does not accept a numeric value.';
            }
        }

        $logValue = null;
        if (empty($errors) && $habit['measurement_type'] === 'time_of_day') {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $valueRaw)) {
                $errors[] = 'Please enter a valid time.';
            } else {
                [$hours, $minutes] = explode(':', $valueRaw);
                $logValue = (float) (((int) $hours * 60) + (int) $minutes);
            }
        } elseif (empty($errors)) {
            if (!preg_match('/^(?:\d+(?:\.\d{1,3})?|\.\d{1,3})$/', $valueRaw)
                || !is_finite((float) $valueRaw)) {
                $errors[] = 'Value must be a valid number.';
            } else {
                $logValue = (float) $valueRaw;
                if ($logValue > 999999999.999) {
                    $errors[] = 'Value is too large.';
                }
                if ($habit['measurement_type'] === 'rating' && ($logValue < 1 || $logValue > 5)) {
                    $errors[] = 'Rating must be between 1 and 5.';
                } elseif ($habit['measurement_type'] === 'percentage' && ($logValue < 0 || $logValue > 100)) {
                    $errors[] = 'Percentage must be between 0 and 100.';
                }
            }
        }

        if (empty($errors)) {
            $logUnit = $habit['measurement_type'] === 'time_of_day'
                ? null
                : ($habit['target_unit'] ?: null);
            $logStatus = measurementTargetReached(
                $habit['target_min_value'] !== null ? (float) $habit['target_min_value'] : null,
                $habit['target_max_value'] !== null ? (float) $habit['target_max_value'] : null,
                $logValue,
                $habit['measurement_type']
            ) ? 'done' : 'partial';
            $existingStmt = mysqli_prepare($conn, 'SELECT log_id FROM HABIT_LOG WHERE habit_id = ? AND log_date = CURDATE() AND subtask_id IS NULL');
            mysqli_stmt_bind_param($existingStmt, 'i', $habitId);
            mysqli_stmt_execute($existingStmt);
            $existingResult = mysqli_stmt_get_result($existingStmt);
            $existing = mysqli_fetch_assoc($existingResult);
            mysqli_stmt_close($existingStmt);

            if ($existing) {
                $logId = (int) $existing['log_id'];
                $updateStmt = mysqli_prepare($conn, 'UPDATE HABIT_LOG SET value = ?, unit = ?, status = ? WHERE log_id = ?');
                mysqli_stmt_bind_param($updateStmt, 'dssi', $logValue, $logUnit, $logStatus, $logId);
                mysqli_stmt_execute($updateStmt);
                mysqli_stmt_close($updateStmt);
                $clearEventStmt = mysqli_prepare($conn, 'DELETE FROM CALENDAR_EVENT WHERE ref_id = ?');
                mysqli_stmt_bind_param($clearEventStmt, 'i', $logId);
                mysqli_stmt_execute($clearEventStmt);
                mysqli_stmt_close($clearEventStmt);
            } else {
                $insertStmt = mysqli_prepare($conn, 'INSERT INTO HABIT_LOG (habit_id, log_date, value, unit, status) VALUES (?, CURDATE(), ?, ?, ?)');
                mysqli_stmt_bind_param($insertStmt, 'idss', $habitId, $logValue, $logUnit, $logStatus);
                mysqli_stmt_execute($insertStmt);
                $logId = (int) mysqli_insert_id($conn);
                mysqli_stmt_close($insertStmt);
            }

            $valueLabel = $habit['measurement_type'] === 'time_of_day'
                ? formatMeasurementTarget('time_of_day', $logValue)
                : formatDecimalValue($logValue) . ($logUnit ? ' ' . $logUnit : '');
            $eventLabel = $habit['habit_name'] . ' (' . $valueLabel . ')';
            if ($logStatus === 'partial') {
                $eventLabel .= ' · below target';
            }
            $eventStmt = mysqli_prepare($conn, "INSERT INTO CALENDAR_EVENT (user_id, habit_id, label, event_date, event_type, ref_id) VALUES (?, ?, ?, CURDATE(), 'habit_log', ?)");
            mysqli_stmt_bind_param($eventStmt, 'iisi', $userId, $habitId, $eventLabel, $logId);
            mysqli_stmt_execute($eventStmt);
            mysqli_stmt_close($eventStmt);

            calculateAndSaveStreak($conn, $habitId);
            redirect('dashboard.php');
        }
    }
}

$streakHabitStmt = mysqli_prepare($conn, 'SELECT HABIT.habit_id
    FROM HABIT
    INNER JOIN CATEGORY ON HABIT.category_id = CATEGORY.category_id
    WHERE CATEGORY.user_id = ?');
mysqli_stmt_bind_param($streakHabitStmt, 'i', $userId);
mysqli_stmt_execute($streakHabitStmt);
$streakHabitResult = mysqli_stmt_get_result($streakHabitStmt);
while ($streakHabit = mysqli_fetch_assoc($streakHabitResult)) {
    calculateAndSaveStreak($conn, (int) $streakHabit['habit_id']);
}
mysqli_stmt_close($streakHabitStmt);

$stmt = mysqli_prepare($conn, "SELECT
    HABIT.habit_id, HABIT.habit_name, HABIT.habit_nature, HABIT.target_type,
    HABIT.measurement_type, HABIT.target_value, HABIT.target_min_value,
    HABIT.target_max_value, HABIT.target_unit,
    EXISTS (SELECT 1 FROM SUBTASK WHERE SUBTASK.habit_id = HABIT.habit_id AND SUBTASK.is_optional = 0) AS has_required_subtasks,
    CATEGORY.category_name,
    CASE WHEN EXISTS (
        SELECT 1 FROM HABIT_LOG AS direct_log
        WHERE direct_log.habit_id = HABIT.habit_id
          AND direct_log.log_date = CURDATE()
          AND direct_log.subtask_id IS NULL
          AND direct_log.status = 'done'
    ) OR (
        EXISTS (SELECT 1 FROM SUBTASK AS required_subtask
            WHERE required_subtask.habit_id = HABIT.habit_id AND required_subtask.is_optional = 0)
        AND NOT EXISTS (
            SELECT 1 FROM SUBTASK AS required_subtask
            WHERE required_subtask.habit_id = HABIT.habit_id
              AND required_subtask.is_optional = 0
              AND NOT EXISTS (
                  SELECT 1 FROM HABIT_LOG AS subtask_log
                  WHERE subtask_log.habit_id = HABIT.habit_id
                    AND subtask_log.subtask_id = required_subtask.subtask_id
                    AND subtask_log.log_date = CURDATE()
                    AND subtask_log.status = 'done'
              )
        )
        AND (
            (HABIT.target_min_value IS NULL AND HABIT.target_max_value IS NULL)
            OR HABIT.measurement_type = 'time_of_day'
            OR (
                (HABIT.target_min_value IS NULL OR (
                    SELECT COALESCE(SUM(measured_log.value), 0)
                    FROM HABIT_LOG AS measured_log
                    WHERE measured_log.habit_id = HABIT.habit_id
                      AND measured_log.log_date = CURDATE()
                      AND measured_log.subtask_id IS NOT NULL
                      AND measured_log.status = 'done'
                ) >= HABIT.target_min_value)
                AND
                (HABIT.target_max_value IS NULL OR (
                    SELECT COALESCE(SUM(measured_log.value), 0)
                    FROM HABIT_LOG AS measured_log
                    WHERE measured_log.habit_id = HABIT.habit_id
                      AND measured_log.log_date = CURDATE()
                      AND measured_log.subtask_id IS NOT NULL
                      AND measured_log.status = 'done'
                ) <= HABIT.target_max_value)
            )
        )
    ) THEN 'done' ELSE NULL END AS today_status,
    (SELECT direct_log.value FROM HABIT_LOG AS direct_log
      WHERE direct_log.habit_id = HABIT.habit_id
        AND direct_log.log_date = CURDATE()
        AND direct_log.subtask_id IS NULL
      LIMIT 1) AS today_value,
    (SELECT direct_log.unit FROM HABIT_LOG AS direct_log
      WHERE direct_log.habit_id = HABIT.habit_id
        AND direct_log.log_date = CURDATE()
        AND direct_log.subtask_id IS NULL
      LIMIT 1) AS today_unit,
    COALESCE(STREAK.current_streak, 0) AS current_streak,
    COALESCE(STREAK.longest_streak, 0) AS longest_streak
  FROM HABIT
  INNER JOIN CATEGORY ON HABIT.category_id = CATEGORY.category_id
  LEFT JOIN STREAK ON STREAK.habit_id = HABIT.habit_id
  WHERE CATEGORY.user_id = ? AND HABIT.habit_nature = 'good'
  ORDER BY HABIT.created_at DESC");
mysqli_stmt_bind_param($stmt, 'i', $userId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$habits = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$badHabitStmt = mysqli_prepare($conn, "SELECT HABIT.habit_id, HABIT.habit_name, CATEGORY.category_name,
        COALESCE(SUM(CASE
            WHEN BAD_HABIT_OCCURRENCE.occurred_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
              AND BAD_HABIT_OCCURRENCE.occurred_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
            THEN 1 ELSE 0 END), 0) AS recent_occurrences,
        COALESCE(SUM(CASE
            WHEN BAD_HABIT_OCCURRENCE.occurred_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
              AND BAD_HABIT_OCCURRENCE.occurred_at < DATE_SUB(CURDATE(), INTERVAL 6 DAY)
            THEN 1 ELSE 0 END), 0) AS previous_occurrences
    FROM HABIT
    INNER JOIN CATEGORY ON HABIT.category_id = CATEGORY.category_id
    LEFT JOIN BAD_HABIT_OCCURRENCE ON BAD_HABIT_OCCURRENCE.habit_id = HABIT.habit_id
    WHERE CATEGORY.user_id = ? AND HABIT.habit_nature = 'bad'
    GROUP BY HABIT.habit_id
    ORDER BY HABIT.created_at DESC");
mysqli_stmt_bind_param($badHabitStmt, 'i', $userId);
mysqli_stmt_execute($badHabitStmt);
$badHabitResult = mysqli_stmt_get_result($badHabitStmt);
$badHabits = mysqli_fetch_all($badHabitResult, MYSQLI_ASSOC);
mysqli_stmt_close($badHabitStmt);

$logStmt = mysqli_prepare($conn, "SELECT HABIT_LOG.habit_id, HABIT_LOG.log_date
  FROM HABIT_LOG
  INNER JOIN HABIT ON HABIT_LOG.habit_id = HABIT.habit_id
  INNER JOIN CATEGORY ON HABIT.category_id = CATEGORY.category_id
  WHERE CATEGORY.user_id = ?
    AND HABIT.habit_nature = 'good'
    AND HABIT_LOG.status = 'done'
    AND HABIT_LOG.log_date >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
    AND (
      HABIT_LOG.subtask_id IS NULL
      OR (
        EXISTS (SELECT 1 FROM SUBTASK AS required_subtask
          WHERE required_subtask.habit_id = HABIT.habit_id AND required_subtask.is_optional = 0)
        AND NOT EXISTS (
          SELECT 1 FROM SUBTASK AS required_subtask
          WHERE required_subtask.habit_id = HABIT.habit_id
            AND required_subtask.is_optional = 0
            AND NOT EXISTS (
              SELECT 1 FROM HABIT_LOG AS subtask_log
              WHERE subtask_log.habit_id = HABIT.habit_id
                AND subtask_log.subtask_id = required_subtask.subtask_id
                AND subtask_log.log_date = HABIT_LOG.log_date
                AND subtask_log.status = 'done'
            )
        )
        AND (
            (HABIT.target_min_value IS NULL AND HABIT.target_max_value IS NULL)
            OR HABIT.measurement_type = 'time_of_day'
            OR (
                (HABIT.target_min_value IS NULL OR (
                    SELECT COALESCE(SUM(measured_log.value), 0)
                    FROM HABIT_LOG AS measured_log
                    WHERE measured_log.habit_id = HABIT.habit_id
                      AND measured_log.log_date = HABIT_LOG.log_date
                      AND measured_log.subtask_id IS NOT NULL
                      AND measured_log.status = 'done'
                ) >= HABIT.target_min_value)
                AND
                (HABIT.target_max_value IS NULL OR (
                    SELECT COALESCE(SUM(measured_log.value), 0)
                    FROM HABIT_LOG AS measured_log
                    WHERE measured_log.habit_id = HABIT.habit_id
                      AND measured_log.log_date = HABIT_LOG.log_date
                      AND measured_log.subtask_id IS NOT NULL
                      AND measured_log.status = 'done'
                ) <= HABIT.target_max_value)
            )
        )
      )
    )
  ORDER BY HABIT_LOG.log_date ASC");
mysqli_stmt_bind_param($logStmt, 'i', $userId);
mysqli_stmt_execute($logStmt);
$logResult = mysqli_stmt_get_result($logStmt);
$recentLogs = mysqli_fetch_all($logResult, MYSQLI_ASSOC);
mysqli_stmt_close($logStmt);

$logsByHabit = [];
foreach ($recentLogs as $log) {
  $habitLogId = (int) $log['habit_id'];
  $logDate = $log['log_date'];
  $logsByHabit[$habitLogId][$logDate] = true;
}

$today = new DateTimeImmutable('today');
$habitInsights = [];
$monthlyDone = 0.0;
$weeklyDone = 0.0;
$previousWeeklyDone = 0.0;
$monthlyExpected = 0.0;
$weeklyExpected = 0.0;
$monthlyGoalGap = 0.0;
$activeStreakCount = 0;

foreach ($habits as $habitIndex => $habit) {
  $habitId = (int) $habit['habit_id'];
  $weeklyDates = [];
  $monthlyHabitDone = 0;
  $previousWeeklyHabitDone = 0;

  for ($offset = 29; $offset >= 0; $offset--) {
    $date = $today->sub(new DateInterval('P' . $offset . 'D'))->format('Y-m-d');
    $isDone = !empty($logsByHabit[$habitId][$date]);
    if ($isDone) {
      $monthlyHabitDone++;
      if ($offset >= 7 && $offset < 14) {
        $previousWeeklyHabitDone++;
      }
    }
    if ($offset < 7) {
      $weeklyDates[] = [
        'label' => $today->sub(new DateInterval('P' . $offset . 'D'))->format('D'),
        'done' => $isDone,
      ];
    }
  }

  $weeklyHabitDone = count(array_filter($weeklyDates, static fn (array $date): bool => $date['done']));
  $weeklyHabitTarget = habitGoalForDays((string) $habit['target_type'], 7);
  $monthlyHabitTarget = habitGoalForDays((string) $habit['target_type'], 30);
  $weeklyDone += min($weeklyHabitDone, $weeklyHabitTarget);
  $previousWeeklyDone += min($previousWeeklyHabitDone, $weeklyHabitTarget);
  $monthlyDone += min($monthlyHabitDone, $monthlyHabitTarget);
  $weeklyExpected += $weeklyHabitTarget;
  $monthlyExpected += $monthlyHabitTarget;
  $monthlyGoalGap += max(0.0, $monthlyHabitTarget - $monthlyHabitDone);
  if ((int) $habit['current_streak'] > 0) {
    $activeStreakCount++;
  }

  $habits[$habitIndex]['weekly_percentage'] = $weeklyHabitTarget > 0
    ? (int) round((min($weeklyHabitDone, $weeklyHabitTarget) / $weeklyHabitTarget) * 100)
    : 0;
  $previousHabitWeeklyPercentage = $weeklyHabitTarget > 0
    ? (int) round((min($previousWeeklyHabitDone, $weeklyHabitTarget) / $weeklyHabitTarget) * 100)
    : 0;
  $habits[$habitIndex]['weekly_change'] = $habits[$habitIndex]['weekly_percentage'] - $previousHabitWeeklyPercentage;
  $habits[$habitIndex]['monthly_percentage'] = $monthlyHabitTarget > 0
    ? (int) round((min($monthlyHabitDone, $monthlyHabitTarget) / $monthlyHabitTarget) * 100)
    : 0;
  $habits[$habitIndex]['weekly_dates'] = $weeklyDates;
}

$weeklyPercentage = $weeklyExpected > 0 ? (int) round(($weeklyDone / $weeklyExpected) * 100) : 0;
$previousWeeklyPercentage = $weeklyExpected > 0 ? (int) round(($previousWeeklyDone / $weeklyExpected) * 100) : 0;
$weeklyChange = $weeklyPercentage - $previousWeeklyPercentage;
$monthlyPercentage = $monthlyExpected > 0 ? (int) round(($monthlyDone / $monthlyExpected) * 100) : 0;
usort($habits, static function (array $first, array $second): int {
  return $second['monthly_percentage'] <=> $first['monthly_percentage'];
});
$mostConsistent = $habits[0] ?? null;
$leastConsistent = $habits ? $habits[count($habits) - 1] : null;
?>
<!DOCTYPE html>
<html>
<head>
  <title>Dashboard — Habit Track</title>
  <link rel="stylesheet" href="/assets/css/style.css">
  <link rel="stylesheet" href="dashboard.css?v=20261126-1">
</head>
<body>
  <div class="app-layout">
    <div class="sidebar">
      <?php require __DIR__ . '/../../includes/logo.php'; ?>
      <a href="dashboard.php" class="nav-item active">Dashboard</a>
      <a href="../habits/habits.php" class="nav-item">Habits</a>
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
      <div class="page-header">
        <h1>Welcome, <?php echo htmlspecialchars($_SESSION['name']); ?></h1>
      </div>

      <?php foreach ($errors as $err): ?>
        <div class="error-box"><?php echo htmlspecialchars($err); ?></div>
      <?php endforeach; ?>

      <?php if (empty($habits) && empty($badHabits)): ?>
        <div class="empty-state">
          <p>No habits yet — <a href="../habits/habits.php">create your first one →</a></p>
        </div>
      <?php else: ?>
        <?php if (empty($habits)): ?>
          <div class="empty-state"><p>No good habits to check in today. Add one from <a href="../habits/habits.php">Habits</a>.</p></div>
        <?php else: ?>
        <div class="habit-grid">
          <?php foreach ($habits as $h): ?>
            <?php $isDone = $h['today_status'] === 'done'; ?>
            <div class="auth-card habit-card">
              <div class="habit-category"><?php echo htmlspecialchars($h['category_name']); ?></div>
              <?php if ($h['current_streak'] > 0): ?>
                <div class="habit-streak">🔥 <?php echo (int) $h['current_streak']; ?> <?php echo $h['target_type'] === 'daily' ? 'days' : 'weeks'; ?></div>
              <?php endif; ?>
              <div class="habit-name"><?php echo htmlspecialchars($h['habit_name']); ?></div>
              <?php if ($h['measurement_type'] === 'time_of_day' && $h['target_value'] !== null): ?>
                <div class="habit-category">Reference time: <?php echo htmlspecialchars(formatMeasurementTarget('time_of_day', (float) $h['target_value'])); ?></div>
              <?php elseif ($h['target_min_value'] !== null || $h['target_max_value'] !== null): ?>
                <div class="habit-category">Target: <?php echo htmlspecialchars(formatMeasurementBounds(
                    $h['target_min_value'] !== null ? (float) $h['target_min_value'] : null,
                    $h['target_max_value'] !== null ? (float) $h['target_max_value'] : null,
                    $h['target_unit']
                )); ?></div>
              <?php endif; ?>
              <?php if ($h['has_required_subtasks']): ?>
                <a href="../subtasks/subtasks.php?habit_id=<?php echo $h['habit_id']; ?>" class="btn-primary">
                  <?php echo $isDone ? 'Review subtasks' : 'Log subtasks'; ?>
                </a>
              <?php elseif (!in_array($h['measurement_type'], ['boolean', 'partial'], true)): ?>
                <?php
                  $fieldValue = (string) $h['habit_id'] === $failedHabitId
                    ? $failedHabitValue
                    : ($h['today_value'] !== null
                      ? ($h['measurement_type'] === 'time_of_day'
                        ? formatMeasurementTarget('time_of_day', (float) $h['today_value'])
                        : formatDecimalValue((float) $h['today_value']))
                      : '');
                ?>
                <?php if ($h['today_value'] !== null && !$isDone): ?>
                  <div class="habit-category">Target not met — today: <?php echo htmlspecialchars(formatMeasurementTarget($h['measurement_type'], (float) $h['today_value'], $h['today_unit'])); ?> (goal: <?php echo htmlspecialchars(formatMeasurementBounds(
                      $h['target_min_value'] !== null ? (float) $h['target_min_value'] : null,
                      $h['target_max_value'] !== null ? (float) $h['target_max_value'] : null,
                      $h['target_unit']
                  )); ?>)</div>
                <?php elseif ($h['today_value'] !== null): ?>
                  <div class="habit-category">Recorded: <?php echo htmlspecialchars(formatMeasurementTarget($h['measurement_type'], (float) $h['today_value'], $h['today_unit'])); ?></div>
                <?php endif; ?>
                <form method="POST" action="dashboard.php">
                  <?php echo csrfTokenInput(); ?>
                  <input type="hidden" name="action" value="log_value">
                  <input type="hidden" name="habit_id" value="<?php echo $h['habit_id']; ?>">
                  <?php if ($h['measurement_type'] === 'time_of_day'): ?>
                    <div class="field"><input type="time" name="habit_value" value="<?php echo htmlspecialchars((string) $fieldValue); ?>" required></div>
                  <?php else: ?>
                    <?php
                      $valueMin = $h['measurement_type'] === 'rating' ? 1 : 0;
                      $valueMax = match ($h['measurement_type']) {
                        'rating' => 5,
                        'percentage' => 100,
                        default => null,
                      };
                    ?>
                    <div class="field"><input type="number" name="habit_value" value="<?php echo htmlspecialchars((string) $fieldValue); ?>" step="any" min="<?php echo $valueMin; ?>"<?php echo $valueMax !== null ? ' max="' . $valueMax . '"' : ''; ?> required></div>
                  <?php endif; ?>
                  <button type="submit" class="btn-primary"><?php echo $h['today_value'] !== null ? 'Update value' : 'Save value'; ?></button>
                </form>
                <?php if ($isDone || $h['today_value'] !== null): ?>
                  <form method="POST" action="dashboard.php">
                    <?php echo csrfTokenInput(); ?>
                    <input type="hidden" name="action" value="toggle_done">
                    <input type="hidden" name="habit_id" value="<?php echo $h['habit_id']; ?>">
                    <button type="submit" class="btn-secondary">Undo check-in</button>
                  </form>
                <?php endif; ?>
              <?php else: ?>
                <form method="POST" action="dashboard.php">
                  <?php echo csrfTokenInput(); ?>
                  <input type="hidden" name="action" value="toggle_done">
                  <input type="hidden" name="habit_id" value="<?php echo $h['habit_id']; ?>">
                  <button type="submit" class="btn-primary<?php echo $isDone ? ' btn-done' : ''; ?>">
                    <?php echo $isDone ? 'Undo' : 'Mark done'; ?>
                  </button>
                </form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>

        <section class="insights-section" aria-labelledby="insights-heading">
          <div class="section-heading-row">
            <div>
              <p class="eyebrow">Your rhythm</p>
              <h2 id="insights-heading" class="section-heading">Habit Insights</h2>
            </div>
            <span class="insights-period">Last 30 days</span>
          </div>

          <div class="insight-summary-grid">
            <div class="insight-stat"><span>Weekly goal completion</span><strong><?php echo $weeklyPercentage; ?>%</strong><small><?php echo formatDecimalValue($weeklyDone); ?> of <?php echo formatDecimalValue($weeklyExpected); ?> goal check-ins</small><small class="trend-note <?php echo $weeklyChange > 0 ? 'trend-positive' : ($weeklyChange < 0 ? 'trend-attention' : ''); ?>"><?php echo $weeklyChange > 0 ? '+' : ''; ?><?php echo $weeklyChange; ?> percentage points vs previous 7 days</small></div>
            <div class="insight-stat"><span>Monthly goal completion</span><strong><?php echo $monthlyPercentage; ?>%</strong><small><?php echo formatDecimalValue($monthlyDone); ?> of <?php echo formatDecimalValue($monthlyExpected); ?> normalized goal check-ins</small></div>
            <div class="insight-stat"><span>Active streaks</span><strong><?php echo $activeStreakCount; ?></strong><small>good habits on track</small></div>
            <div class="insight-stat"><span>Good habits</span><strong><?php echo count($habits); ?></strong><small>tracked in your dashboard</small></div>
            <div class="insight-stat"><span>Goal gap</span><strong><?php echo formatDecimalValue($monthlyGoalGap); ?></strong><small>unmet target units in 30 days</small></div>
          </div>

          <div class="insights-main-grid">
            <div class="insight-panel consistency-panel">
              <div class="panel-heading"><div><h3>Consistency snapshot</h3><p>Based on the last 30 days.</p></div></div>
              <?php if ($mostConsistent): ?>
                <div class="consistency-row"><span>Most consistent</span><strong><?php echo htmlspecialchars($mostConsistent['habit_name']); ?></strong><b><?php echo $mostConsistent['monthly_percentage']; ?>%</b></div>
                <div class="consistency-row"><span>Needs attention</span><strong><?php echo htmlspecialchars($leastConsistent['habit_name']); ?></strong><b><?php echo $leastConsistent['monthly_percentage']; ?>%</b></div>
              <?php endif; ?>
            </div>
          </div>

          <div class="insight-panel habit-progress-panel">
            <div class="panel-heading"><div><h3>Habit-by-habit progress</h3><p>Daily completion across the current week.</p></div></div>
            <div class="habit-progress-list">
              <?php foreach ($habits as $habit): ?>
                <div class="habit-progress-row">
                  <div class="habit-progress-meta"><strong><?php echo htmlspecialchars($habit['habit_name']); ?></strong><span><?php echo $habit['weekly_percentage']; ?>% of weekly target · <?php echo (int) $habit['current_streak']; ?> <?php echo $habit['target_type'] === 'daily' ? 'day' : 'week'; ?> streak · <?php echo $habit['weekly_change'] > 0 ? '+' : ''; ?><?php echo $habit['weekly_change']; ?> pts vs prior 7 days</span></div>
                  <div class="progress-bars">
                    <?php foreach ($habit['weekly_dates'] as $date): ?>
                      <div class="progress-day"><span class="progress-bar <?php echo $date['done'] ? 'progress-bar-done' : ''; ?>"></span><small><?php echo htmlspecialchars($date['label']); ?></small></div>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </section>
        <?php endif; ?>

        <?php if (!empty($badHabits)): ?>
          <section class="insights-section" aria-labelledby="bad-habits-heading">
            <div class="section-heading-row">
              <div>
                <p class="eyebrow">Track without judgment</p>
                <h2 id="bad-habits-heading" class="section-heading">Habits to reduce</h2>
                <p class="trend-caption">Compare occurrence counts over the last 7 days with the previous 7 days.</p>
              </div>
            </div>
            <div class="habit-grid">
              <?php foreach ($badHabits as $badHabit): ?>
                <div class="auth-card habit-card">
                  <div class="habit-category"><?php echo htmlspecialchars($badHabit['category_name']); ?></div>
                  <div class="habit-name"><?php echo htmlspecialchars($badHabit['habit_name']); ?></div>
                  <?php
                    $recentOccurrences = (int) $badHabit['recent_occurrences'];
                    $previousOccurrences = (int) $badHabit['previous_occurrences'];
                    if ($recentOccurrences === 0) {
                      $occurrenceTrend = $previousOccurrences > 0
                        ? 'No occurrences this week · ' . $previousOccurrences . ' fewer than the previous 7 days'
                        : 'No occurrences in the past 7 days';
                      $occurrenceTrendClass = 'trend-positive';
                    } elseif ($recentOccurrences < $previousOccurrences) {
                      $occurrenceTrend = ($previousOccurrences - $recentOccurrences) . ' fewer than the previous 7 days';
                      $occurrenceTrendClass = 'trend-positive';
                    } elseif ($recentOccurrences > $previousOccurrences) {
                      $occurrenceTrend = ($recentOccurrences - $previousOccurrences) . ' more than the previous 7 days';
                      $occurrenceTrendClass = 'trend-attention';
                    } else {
                      $occurrenceTrend = 'No change from the previous 7 days';
                      $occurrenceTrendClass = '';
                    }
                  ?>
                  <div class="habit-category"><?php echo $recentOccurrences; ?> occurrence(s) in the past 7 days</div>
                  <p class="habit-trend <?php echo $occurrenceTrendClass; ?>"><?php echo htmlspecialchars($occurrenceTrend); ?></p>
                  <a href="../bad-habit-progress/bad-habit-progress.php?habit_id=<?php echo (int) $badHabit['habit_id']; ?>" class="btn-primary">Log occurrence</a>
                </div>
              <?php endforeach; ?>
            </div>
          </section>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
  <script src="/assets/js/reminder-notifications.js"></script>
</body>
</html>