<?php
declare(strict_types=1);
require __DIR__ . '/../../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Authentication required.']);
    exit;
}

require __DIR__ . '/../../includes/db.php';

$userId = (int) $_SESSION['user_id'];
$preferenceStmt = mysqli_prepare($conn, 'SELECT notifications_enabled FROM USER WHERE user_id = ?');
if (!$preferenceStmt) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load notification settings.']);
    exit;
}
mysqli_stmt_bind_param($preferenceStmt, 'i', $userId);
mysqli_stmt_execute($preferenceStmt);
$preferenceResult = mysqli_stmt_get_result($preferenceStmt);
$preferenceRow = mysqli_fetch_assoc($preferenceResult);
mysqli_stmt_close($preferenceStmt);

$reminderStmt = mysqli_prepare($conn, 'SELECT REMINDER.reminder_id, REMINDER.subtask_id, REMINDER.label, REMINDER.reminder_time,
    REMINDER.once_date, REMINDER.weekly_day, REMINDER.reminder_type,
    SUBTASK.subtask_name, HABIT.habit_name
    FROM REMINDER
    LEFT JOIN SUBTASK ON REMINDER.subtask_id = SUBTASK.subtask_id
    LEFT JOIN HABIT ON SUBTASK.habit_id = HABIT.habit_id
    WHERE REMINDER.user_id = ? AND REMINDER.is_active = 1');
if (!$reminderStmt) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load reminders.']);
    exit;
}
mysqli_stmt_bind_param($reminderStmt, 'i', $userId);
mysqli_stmt_execute($reminderStmt);
$reminderResult = mysqli_stmt_get_result($reminderStmt);
$reminders = [];
while ($row = mysqli_fetch_assoc($reminderResult)) {
    $reminders[] = [
        'id' => (int) $row['reminder_id'],
        'time' => substr($row['reminder_time'], 0, 5),
        'label' => $row['subtask_id'] === null
            ? (string) $row['label']
            : $row['habit_name'] . ' — ' . $row['subtask_name'],
        'type' => $row['reminder_type'],
        'date' => $row['once_date'],
        'weekday' => $row['weekly_day'] !== null ? (int) $row['weekly_day'] : null,
    ];
}
mysqli_stmt_close($reminderStmt);

echo json_encode([
    'enabled' => $preferenceRow ? (bool) $preferenceRow['notifications_enabled'] : false,
    'reminders' => $reminders,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
