<?php
declare(strict_types=1);

function redirect(string $url): void {
    header('Location: ' . $url);
    exit;
}

function add_calendar_milestone(mysqli $conn, int $userId, string $eventDate, string $title, ?string $description = null): array
{
    $title = trim($title);
    if ($title === '' || strlen($title) > 100) {
        return ['success' => false, 'error' => 'Title is required (max 100 characters).'];
    }

    $dateObj = DateTime::createFromFormat('Y-m-d', $eventDate);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $eventDate) {
        return ['success' => false, 'error' => 'Invalid date.'];
    }

    $description = $description !== null && trim($description) !== ''
        ? trim($description)
        : null;

    $stmt = mysqli_prepare($conn, "INSERT INTO CALENDAR_EVENT (user_id, habit_id, subtask_id, label, event_date, description, event_type) VALUES (?, NULL, NULL, ?, ?, ?, 'milestone')");
    if (!$stmt) {
        return ['success' => false, 'error' => 'Database error.'];
    }

    mysqli_stmt_bind_param($stmt, 'isss', $userId, $title, $eventDate, $description);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    return $ok
        ? ['success' => true]
        : ['success' => false, 'error' => 'Could not save milestone.'];
}

function habitGoalForDays(string $targetType, int $days): float
{
    if ($days <= 0) {
        return 0.0;
    }

    return match ($targetType) {
        'twice a week' => $days * 2 / 7,
        'weekly' => $days / 7,
        default => (float) $days,
    };
}

function formatDecimalValue(float $value): string
{
    return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
}

function formatMeasurementTarget(string $measurementType, ?float $targetValue, ?string $targetUnit = null): string
{
    if ($targetValue === null) {
        return '—';
    }

    if ($measurementType === 'time_of_day') {
        $minutes = (int) $targetValue;
        $value = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    } else {
        $value = formatDecimalValue($targetValue);
    }

    return $value . ($targetUnit ? ' ' . $targetUnit : '');
}

function formatMeasurementBounds(
    ?float $minimumValue,
    ?float $maximumValue,
    ?string $targetUnit = null
): string
{
    $unit = $targetUnit ? ' ' . $targetUnit : '';
    if ($minimumValue !== null && $maximumValue !== null) {
        return 'Between ' . formatDecimalValue($minimumValue) . ' and ' . formatDecimalValue($maximumValue) . $unit;
    }
    if ($minimumValue !== null) {
        return 'At least ' . formatDecimalValue($minimumValue) . $unit;
    }
    if ($maximumValue !== null) {
        return 'No more than ' . formatDecimalValue($maximumValue) . $unit;
    }
    return '—';
}

function measurementTargetReached(
    ?float $minimumValue,
    ?float $maximumValue,
    float $actualValue,
    string $measurementType
): bool
{
    if (($minimumValue === null && $maximumValue === null) || $measurementType === 'time_of_day') {
        return true;
    }

    return ($minimumValue === null || $actualValue >= $minimumValue)
        && ($maximumValue === null || $actualValue <= $maximumValue);
}

function recalculateDirectHabitLogStatuses(mysqli $conn, int $habitId): bool
{
    $stmt = mysqli_prepare($conn, "UPDATE HABIT_LOG AS habit_log
        INNER JOIN HABIT AS tracked_habit ON tracked_habit.habit_id = habit_log.habit_id
        SET habit_log.status = CASE
            WHEN tracked_habit.measurement_type = 'time_of_day'
              OR (tracked_habit.target_min_value IS NULL AND tracked_habit.target_max_value IS NULL)
              OR (
                  (tracked_habit.target_min_value IS NULL OR habit_log.value >= tracked_habit.target_min_value)
                  AND (tracked_habit.target_max_value IS NULL OR habit_log.value <= tracked_habit.target_max_value)
              )
            THEN 'done' ELSE 'partial' END
        WHERE habit_log.habit_id = ?
          AND habit_log.subtask_id IS NULL
          AND habit_log.value IS NOT NULL
          AND habit_log.status IN ('done', 'partial')");
    if (!$stmt) {
        error_log('Habit log status refresh prepare failed: ' . mysqli_error($conn));
        return false;
    }

    mysqli_stmt_bind_param($stmt, 'i', $habitId);
    $ok = mysqli_stmt_execute($stmt);
    if (!$ok) {
        error_log('Habit log status refresh failed: ' . mysqli_stmt_error($stmt));
    }
    mysqli_stmt_close($stmt);

    return $ok;
}

function computeStreak(array $logDates, string $targetType, string $now = 'today'): array
{
    $longestStreak = 0;
    $currentStreak = 0;

    if ($targetType === 'daily') {
        // Consecutive days — a streak is any run of days with a 'done'
        // log, and it stays alive while the last log was today or yesterday.
        $runLength = 0;
        $previousDate = null;

        foreach ($logDates as $dateStr) {
            $date = new DateTime($dateStr);
            if ($previousDate !== null && (int) $previousDate->diff($date)->days === 1) {
                $runLength++;
            } else {
                $runLength = 1;
            }
            $longestStreak = max($longestStreak, $runLength);
            $previousDate = $date;
        }

        if ($previousDate !== null) {
            $daysSinceLast = (int) $previousDate->diff(new DateTime($now))->days;
            if ($daysSinceLast <= 1) {
                $currentStreak = $runLength;
            }
        }

        return [$currentStreak, $longestStreak];
    }

    // twice-a-week and weekly both measure streaks in whole weeks, so the
    // only difference is how many completions a week needs:
    // weekly => at least 1, twice a week => at least 2.
    $minPerWeek = $targetType === 'twice a week' ? 2 : 1;

    // Bucket distinct log dates into ISO weeks and count how many
    // qualifying days each week contains.
    $weekCounts = [];
    foreach ($logDates as $dateStr) {
        $dt = new DateTime($dateStr);
        $weekKey = sprintf('%04d-%02d', (int) $dt->format('o'), (int) $dt->format('W'));
        $weekCounts[$weekKey] = ($weekCounts[$weekKey] ?? 0) + 1;
    }

    // Keep only the weeks that met the cadence, keyed by their Monday —
    // so a week with too few logs is dropped before the run scan.
    $satisfiedMondays = [];
    foreach ($weekCounts as $weekKey => $count) {
        if ($count >= $minPerWeek) {
            [$year, $week] = explode('-', $weekKey);
            $monday = new DateTime();
            $monday->setISODate((int) $year, (int) $week);
            $satisfiedMondays[] = $monday;
        }
    }
    usort($satisfiedMondays, function ($a, $b) {
        return $a <=> $b;
    });

    // A streak run spans consecutive weeks whose Mondays are 7 days apart.
    $runLength = 0;
    $previousMonday = null;
    foreach ($satisfiedMondays as $monday) {
        if ($previousMonday !== null && (int) $previousMonday->diff($monday)->days === 7) {
            $runLength++;
        } else {
            $runLength = 1;
        }
        $longestStreak = max($longestStreak, $runLength);
        $previousMonday = $monday;
    }

    // The streak stays "live" while the last satisfied week is this week
    // or the week before — mirrors the daily rule's "today or yesterday" grace.
    if ($previousMonday !== null) {
        $today = new DateTime($now);
        $todayMonday = new DateTime();
        $todayMonday->setISODate((int) $today->format('o'), (int) $today->format('W'));
        $weeksSinceLast = (int) round($todayMonday->diff($previousMonday)->days / 7);
        if ($weeksSinceLast <= 1) {
            $currentStreak = $runLength;
        }
    }

    return [$currentStreak, $longestStreak];
}

function calculateAndSaveStreak(mysqli $conn, int $habitId): void
{
    $typeStmt = mysqli_prepare($conn, 'SELECT target_type, habit_nature FROM HABIT WHERE habit_id = ?');
    mysqli_stmt_bind_param($typeStmt, 'i', $habitId);
    mysqli_stmt_execute($typeStmt);
    $typeResult = mysqli_stmt_get_result($typeStmt);
    $habitRow = mysqli_fetch_assoc($typeResult);
    mysqli_stmt_close($typeStmt);
    if (!$habitRow || $habitRow['habit_nature'] !== 'good') {
        $deleteStmt = mysqli_prepare($conn, 'DELETE FROM STREAK WHERE habit_id = ?');
        mysqli_stmt_bind_param($deleteStmt, 'i', $habitId);
        mysqli_stmt_execute($deleteStmt);
        mysqli_stmt_close($deleteStmt);
        return;
    }
    $targetType = (string) $habitRow['target_type'];

    $stmt = mysqli_prepare($conn, "SELECT DISTINCT parent_log.log_date
        FROM HABIT_LOG AS parent_log
        INNER JOIN HABIT AS tracked_habit ON tracked_habit.habit_id = parent_log.habit_id
        WHERE parent_log.habit_id = ?
          AND tracked_habit.habit_nature = 'good'
          AND parent_log.status = 'done'
          AND (
            parent_log.subtask_id IS NULL
            OR (
              EXISTS (
                SELECT 1 FROM SUBTASK AS required_subtask
                WHERE required_subtask.habit_id = parent_log.habit_id
                  AND required_subtask.is_optional = 0
              )
              AND NOT EXISTS (
                  SELECT 1 FROM SUBTASK AS required_subtask
                  WHERE required_subtask.habit_id = parent_log.habit_id
                    AND required_subtask.is_optional = 0
                    AND NOT EXISTS (
                        SELECT 1 FROM HABIT_LOG AS subtask_log
                        WHERE subtask_log.habit_id = parent_log.habit_id
                          AND subtask_log.subtask_id = required_subtask.subtask_id
                          AND subtask_log.log_date = parent_log.log_date
                          AND subtask_log.status = 'done'
                    )
              )
              AND (
                  (tracked_habit.target_min_value IS NULL AND tracked_habit.target_max_value IS NULL)
                  OR tracked_habit.measurement_type = 'time_of_day'
                  OR (
                      (tracked_habit.target_min_value IS NULL OR (
                          SELECT COALESCE(SUM(measured_log.value), 0)
                          FROM HABIT_LOG AS measured_log
                          WHERE measured_log.habit_id = parent_log.habit_id
                            AND measured_log.log_date = parent_log.log_date
                            AND measured_log.subtask_id IS NOT NULL
                            AND measured_log.status = 'done'
                      ) >= tracked_habit.target_min_value)
                      AND
                      (tracked_habit.target_max_value IS NULL OR (
                          SELECT COALESCE(SUM(measured_log.value), 0)
                          FROM HABIT_LOG AS measured_log
                          WHERE measured_log.habit_id = parent_log.habit_id
                            AND measured_log.log_date = parent_log.log_date
                            AND measured_log.subtask_id IS NOT NULL
                            AND measured_log.status = 'done'
                      ) <= tracked_habit.target_max_value)
                  )
              )
            )
          )
        ORDER BY parent_log.log_date ASC");
    mysqli_stmt_bind_param($stmt, 'i', $habitId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    // mysqli has no fetchAll(FETCH_COLUMN) equivalent — collect the
    // single column manually while walking the result set.
    $dates = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $dates[] = $row['log_date'];
    }
    mysqli_stmt_close($stmt);

    [$currentStreak, $longestStreak] = computeStreak($dates, $targetType);

    $upsert = mysqli_prepare($conn, '
        INSERT INTO STREAK (habit_id, current_streak, longest_streak)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE
            current_streak = VALUES(current_streak),
            longest_streak = VALUES(longest_streak)
    ');
    mysqli_stmt_bind_param($upsert, 'iii', $habitId, $currentStreak, $longestStreak);
    mysqli_stmt_execute($upsert);
    mysqli_stmt_close($upsert);
}