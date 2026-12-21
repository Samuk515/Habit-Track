<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../includes/functions.php';

$cases = [
    ['daily weekly goal', habitGoalForDays('daily', 7), 7.0],
    ['twice-weekly goal', habitGoalForDays('twice a week', 7), 2.0],
    ['weekly goal', habitGoalForDays('weekly', 7), 1.0],
    ['30-day weekly goal', habitGoalForDays('weekly', 30), 30 / 7],
];

foreach ($cases as [$name, $actual, $expected]) {
    if (abs($actual - $expected) > 0.000001) {
        throw new RuntimeException("$name: expected $expected, got $actual");
    }
}

if (computeStreak(['2026-11-01', '2026-11-02', '2026-11-04'], 'daily', '2026-11-04') !== [1, 2]) {
    throw new RuntimeException('Daily streak must reset after a missed day while retaining the longest run.');
}

if (computeStreak(['2026-11-02', '2026-11-03', '2026-11-09', '2026-11-10'], 'twice a week', '2026-11-11') !== [2, 2]) {
    throw new RuntimeException('Twice-weekly streaks must require two distinct check-in days per ISO week.');
}

if (formatDecimalValue(12.5) !== '12.5' || formatDecimalValue(0.0) !== '0') {
    throw new RuntimeException('Decimal values must display without unnecessary trailing zeroes.');
}

if (formatMeasurementTarget('time_of_day', 510.0) !== '08:30'
    || formatMeasurementTarget('duration', 1.5, 'hours') !== '1.5 hours') {
    throw new RuntimeException('Measurement targets must preserve their display format and units.');
}

if (measurementTargetReached(5.0, null, 4.5, 'count')
    || !measurementTargetReached(5.0, null, 5.0, 'count')
    || !measurementTargetReached(null, 8.0, 7.0, 'weight')
    || measurementTargetReached(null, 8.0, 9.0, 'weight')
    || !measurementTargetReached(7.0, 8.0, 7.0, 'duration')
    || !measurementTargetReached(7.0, 8.0, 8.0, 'duration')
    || measurementTargetReached(7.0, 8.0, 6.9, 'duration')
    || measurementTargetReached(7.0, 8.0, 8.1, 'duration')
    || !measurementTargetReached(null, null, 0.0, 'count')
    || !measurementTargetReached(8.0, null, 4.0, 'time_of_day')) {
    throw new RuntimeException('Measured check-ins must fall within configured target bounds.');
}

if (formatMeasurementBounds(7.0, 8.0, 'hours') !== 'Between 7 and 8 hours'
    || formatMeasurementBounds(7.0, null, 'hours') !== 'At least 7 hours'
    || formatMeasurementBounds(null, 8.0, 'hours') !== 'No more than 8 hours') {
    throw new RuntimeException('Target boundaries must format in plain language.');
}

echo "Habit goal tests passed.\n";
