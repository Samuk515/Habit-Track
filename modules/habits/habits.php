<?php
declare(strict_types=1);
require __DIR__ . '/../../includes/auth.php';
requireLogin();
require __DIR__ . '/../../includes/functions.php';
require __DIR__ . '/../../includes/db.php';
require __DIR__ . '/../../includes/csrf.php';

const MEASUREMENT_TYPES = ['boolean', 'count', 'duration', 'weight', 'distance', 'rating', 'percentage', 'steps', 'custom', 'money', 'time_of_day', 'score', 'volume', 'partial'];
const NO_TARGET_TYPES = ['boolean', 'partial'];
const BOUNDED_TYPES = [
    'rating' => [1, 5],
    'percentage' => [0, 100],
];

function formatTargetValueForInput(string $measurementType, ?float $targetValue): string
{
    if ($targetValue === null) {
        return '';
    }
    if ($measurementType === 'time_of_day') {
        $minutes = (int) $targetValue;
        $hh = intdiv($minutes, 60);
        $mm = $minutes % 60;
        return sprintf('%02d:%02d', $hh, $mm);
    }
    return formatDecimalValue($targetValue);
}

$errors = [];
$userId = (int) $_SESSION['user_id'];

// Failed-edit state, if a POST update below fails validation — used
// to reopen the dialog with the attempted values instead of losing them.
$failedEditHabitId = null;
$failedEditValues = null;

$catStmt = mysqli_prepare($conn, 'SELECT category_id, category_name FROM CATEGORY WHERE user_id = ? ORDER BY category_name');
mysqli_stmt_bind_param($catStmt, 'i', $userId);
mysqli_stmt_execute($catStmt);
$catResult = mysqli_stmt_get_result($catStmt);
$categories = mysqli_fetch_all($catResult, MYSQLI_ASSOC);
mysqli_stmt_close($catStmt);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'add' || $action === 'update') {

        $habitName = trim($_POST['habit_name'] ?? '');
        $categoryId = $_POST['category_id'] ?? '';
        $habitNature = $_POST['habit_nature'] ?? '';
        $measurementType = $_POST['measurement_type'] ?? '';
        $targetValueRaw = trim($_POST['target_value'] ?? '');
        $targetMinValueRaw = trim($_POST['target_min_value'] ?? '');
        $targetMaxValueRaw = trim($_POST['target_max_value'] ?? '');
        $targetUnitRaw = trim($_POST['target_unit'] ?? '');
        $targetType = $_POST['target_type'] ?? '';
        $description = trim($_POST['description'] ?? '');

        if ($habitName === '') {
            $errors[] = 'Habit name is required.';
        }

        $ownsCategory = false;
        foreach ($categories as $cat) {
            if ((string) $cat['category_id'] === (string) $categoryId) {
                $ownsCategory = true;
                break;
            }
        }
        if (!$ownsCategory) {
            $errors[] = 'Please select a valid category.';
        }

        if (!in_array($habitNature, ['good', 'bad'], true)) {
            $errors[] = 'Please select a valid habit type.';
        }

        if (!in_array($measurementType, MEASUREMENT_TYPES, true)) {
            $errors[] = 'Please select a valid measurement type.';
        }

        if (!in_array($targetType, ['daily', 'twice a week', 'weekly'], true)) {
            $errors[] = 'Please select a valid target type.';
        }
        $targetValue = null;
        $targetMinValue = null;
        $targetMaxValue = null;
        $targetDirection = 'at_least';
        $targetUnit = $targetUnitRaw !== '' ? $targetUnitRaw : null;
        if ($targetUnit !== null && strlen($targetUnit) > 30) {
            $errors[] = 'Target unit must be 30 characters or less.';
        }
        if (in_array($measurementType, NO_TARGET_TYPES, true)) {
            $targetValue = null;
            $targetUnit = null;
        } elseif ($measurementType === 'time_of_day') {
            $targetUnit = null;
            if ($targetValueRaw !== '') {
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $targetValueRaw)) {
                    $errors[] = 'Please enter a valid time.';
                } else {
                    [$hh, $mm] = explode(':', $targetValueRaw);
                    $targetValue = (float) (((int) $hh) * 60 + (int) $mm);
                }
            }
        } else {
            $parseTargetBound = static function (string $rawValue, string $label) use (&$errors, $measurementType): ?float {
                if ($rawValue === '') {
                    return null;
                }

                if (!preg_match('/^(?:\d+(?:\.\d{1,3})?|\.\d{1,3})$/', $rawValue)
                    || !is_finite((float) $rawValue)) {
                    $errors[] = "$label must be a valid number.";
                    return null;
                }

                $bound = (float) $rawValue;
                if ($bound > 999999999.999) {
                    $errors[] = "$label is too large.";
                }
                if (isset(BOUNDED_TYPES[$measurementType])) {
                    [$min, $max] = BOUNDED_TYPES[$measurementType];
                    if ($bound < $min || $bound > $max) {
                        $errors[] = "$label must be between $min and $max.";
                    }
                } elseif ($bound < 0) {
                    $errors[] = "$label cannot be negative.";
                }
                return $bound;
            };

            $targetMinValue = $parseTargetBound($targetMinValueRaw, 'Minimum target');
            $targetMaxValue = $parseTargetBound($targetMaxValueRaw, 'Maximum target');
            if ($targetMinValue !== null && $targetMaxValue !== null && $targetMinValue > $targetMaxValue) {
                $errors[] = 'Minimum target cannot be greater than maximum target.';
            }
            $targetValue = $targetMinValue ?? $targetMaxValue;
            $targetDirection = $targetMinValue === null && $targetMaxValue !== null ? 'at_most' : 'at_least';
        }

        if ($action === 'add') {
            if (empty($errors)) {
                $categoryId = (int) $categoryId;

                $stmt = mysqli_prepare($conn, 'INSERT INTO HABIT (category_id, habit_name, habit_nature, measurement_type, target_value, target_min_value, target_max_value, target_unit, target_direction, target_type, description) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                mysqli_stmt_bind_param($stmt, 'isssdddssss', $categoryId, $habitName, $habitNature, $measurementType, $targetValue, $targetMinValue, $targetMaxValue, $targetUnit, $targetDirection, $targetType, $description);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                header('Location: habits.php');
                exit;
            }
        }

        if ($action === 'update') {
            $habitId = $_POST['habit_id'] ?? '';
            if (filter_var($habitId, FILTER_VALIDATE_INT) === false) {
                $errors[] = 'Invalid habit.';
            } else {
                $habitId = (int) $habitId;
            }

            if (empty($errors)) {
                $categoryId = (int) $categoryId;

                $ownerStmt = mysqli_prepare($conn, 'SELECT habit_id FROM HABIT
                    WHERE habit_id = ? AND category_id IN (SELECT category_id FROM CATEGORY WHERE user_id = ?)');
                mysqli_stmt_bind_param($ownerStmt, 'ii', $habitId, $userId);
                mysqli_stmt_execute($ownerStmt);
                $ownerResult = mysqli_stmt_get_result($ownerStmt);
                $ownsHabit = mysqli_fetch_assoc($ownerResult);
                mysqli_stmt_close($ownerStmt);

                if (!$ownsHabit) {
                    $errors[] = 'Habit not found.';
                } else {
                    $stmt = mysqli_prepare($conn, 'UPDATE HABIT
                    SET habit_name = ?, category_id = ?, habit_nature = ?, measurement_type = ?, target_value = ?, target_min_value = ?, target_max_value = ?, target_unit = ?, target_direction = ?, target_type = ?, description = ?
                    WHERE habit_id = ? AND category_id IN (SELECT category_id FROM CATEGORY WHERE user_id = ?)');
                    mysqli_stmt_bind_param($stmt, 'sissdddssssii', $habitName, $categoryId, $habitNature, $measurementType, $targetValue, $targetMinValue, $targetMaxValue, $targetUnit, $targetDirection, $targetType, $description, $habitId, $userId);
                    $updateSucceeded = mysqli_stmt_execute($stmt);
                    if (!$updateSucceeded) {
                        error_log('Habit update failed: ' . mysqli_stmt_error($stmt));
                        $errors[] = 'Could not save this habit. Please try again.';
                    }
                    mysqli_stmt_close($stmt);

                    if ($updateSucceeded && !recalculateDirectHabitLogStatuses($conn, $habitId)) {
                        $errors[] = 'Habit updated, but check-in statuses could not be refreshed. Please try again.';
                    } elseif ($updateSucceeded) {
                        calculateAndSaveStreak($conn, $habitId);
                        header('Location: habits.php');
                        exit;
                    }
                }
            }

            if (!empty($errors)) {
                $failedEditHabitId = $habitId ?? null;
                $failedEditValues = [
                    'id' => $failedEditHabitId,
                    'name' => $habitName,
                    'category_id' => (int) $categoryId,
                    'nature' => $habitNature,
                    'measurement_type' => $measurementType,
                    'target_value' => $targetValue,
                    'target_min_value' => $targetMinValue,
                    'target_max_value' => $targetMaxValue,
                    'target_unit' => $targetUnit,
                    'target_direction' => $targetDirection,
                    'target_type' => $targetType,
                    'description' => $description,
                ];
            }
        }
    }

    if ($action === 'delete') {
        $habitId = $_POST['habit_id'] ?? '';

        if (filter_var($habitId, FILTER_VALIDATE_INT) !== false) {
            $habitId = (int) $habitId;

            // Ownership verified ONCE, here — every cascading delete
            // below trusts this habit_id without re-checking.
            $ownStmt = mysqli_prepare($conn, 'SELECT habit_id FROM HABIT WHERE habit_id = ? AND category_id IN (SELECT category_id FROM CATEGORY WHERE user_id = ?)');
            mysqli_stmt_bind_param($ownStmt, 'ii', $habitId, $userId);
            mysqli_stmt_execute($ownStmt);
            $ownResult = mysqli_stmt_get_result($ownStmt);
            $owns = mysqli_fetch_assoc($ownResult);
            mysqli_stmt_close($ownStmt);

            if ($owns) {
                // Deleting a single habit needs the same cascade
                // categories.php already does for deleting a whole
                // category — this was previously missing here, which
                // meant deleting a habit directly (not via its
                // category) silently orphaned its SUBTASK, HABIT_LOG,
                // and STREAK rows instead of cleaning them up.
                mysqli_begin_transaction($conn);
                $cascadeOk = true;

                $steps = [
                    'DELETE FROM Bad_Habit_Progress WHERE log_id IN (
                        SELECT log_id FROM HABIT_LOG WHERE habit_id = ?
                    )',
                    'DELETE FROM CALENDAR_EVENT WHERE subtask_id IN (
                        SELECT subtask_id FROM SUBTASK WHERE habit_id = ?
                    )',
                    'DELETE FROM REMINDER WHERE subtask_id IN (
                        SELECT subtask_id FROM SUBTASK WHERE habit_id = ?
                    )',
                    'DELETE FROM HABIT_LOG WHERE habit_id = ?',
                    'DELETE FROM SUBTASK WHERE habit_id = ?',
                    'DELETE FROM STREAK WHERE habit_id = ?',
                ];

                foreach ($steps as $sql) {
                    $stmt = mysqli_prepare($conn, $sql);
                    mysqli_stmt_bind_param($stmt, 'i', $habitId);
                    if (!mysqli_stmt_execute($stmt)) {
                        $cascadeOk = false;
                    }
                    mysqli_stmt_close($stmt);
                    if (!$cascadeOk) {
                        break;
                    }
                }

                if ($cascadeOk) {
                    $finalStmt = mysqli_prepare($conn, 'DELETE FROM HABIT WHERE habit_id = ? AND category_id IN (SELECT category_id FROM CATEGORY WHERE user_id = ?)');
                    mysqli_stmt_bind_param($finalStmt, 'ii', $habitId, $userId);
                    $cascadeOk = mysqli_stmt_execute($finalStmt);
                    mysqli_stmt_close($finalStmt);
                }

                if ($cascadeOk) {
                    mysqli_commit($conn);
                    header('Location: habits.php');
                    exit;
                }

                mysqli_rollback($conn);
                $errors[] = 'Could not delete this habit. Please try again.';
            }
        }
    }
}

// DataTables handles pagination client-side now — fetch everything,
// no LIMIT/OFFSET or page math needed server-side anymore.
$habitStmt = mysqli_prepare($conn, 'SELECT HABIT.*, CATEGORY.category_name, COUNT(SUBTASK.subtask_id) AS subtask_count
  FROM HABIT
  INNER JOIN CATEGORY ON HABIT.category_id = CATEGORY.category_id
  LEFT JOIN SUBTASK ON SUBTASK.habit_id = HABIT.habit_id
  WHERE CATEGORY.user_id = ?
  GROUP BY HABIT.habit_id
  ORDER BY HABIT.created_at DESC');
mysqli_stmt_bind_param($habitStmt, 'i', $userId);
mysqli_stmt_execute($habitStmt);
$habitResult = mysqli_stmt_get_result($habitStmt);
$habits = mysqli_fetch_all($habitResult, MYSQLI_ASSOC);
mysqli_stmt_close($habitStmt);

$measurementLabels = [
    'boolean' => 'Simple (yes/no)',
    'count' => 'Count',
    'duration' => 'Duration',
    'weight' => 'Weight (kg)',
    'distance' => 'Distance (km)',
    'rating' => 'Rating (1–5)',
    'percentage' => 'Percentage',
    'steps' => 'Steps',
    'custom' => 'Custom',
    'money' => 'Money (Rs.)',
    'time_of_day' => 'Time of day',
    'score' => 'Score',
    'volume' => 'Volume (ml)',
    'partial' => 'Partial completion',
];

// Every habit's full data, for the edit dialog to look up client-side
// — no AJAX round trip needed when Edit is clicked.
$habitsForJs = array_map(function ($h) {
    return [
        'id' => (int) $h['habit_id'],
        'name' => $h['habit_name'],
        'category_id' => (int) $h['category_id'],
        'nature' => $h['habit_nature'],
        'measurement_type' => $h['measurement_type'],
        'target_value' => $h['target_value'] !== null ? (float) $h['target_value'] : null,
        'target_min_value' => $h['target_min_value'] !== null ? (float) $h['target_min_value'] : null,
        'target_max_value' => $h['target_max_value'] !== null ? (float) $h['target_max_value'] : null,
        'target_unit' => $h['target_unit'],
        'target_direction' => $h['target_direction'],
        'target_type' => $h['target_type'],
        'description' => $h['description'],
    ];
}, $habits);
?>
<!DOCTYPE html>
<html>
<head>
  <title>Habits — Habit Track</title>
  <link rel="stylesheet" href="/assets/css/style.css">
  <link rel="stylesheet" href="https://code.jquery.com/ui/1.13.2/themes/base/jquery-ui.css">
  <link href="https://cdn.datatables.net/v/dt/dt-3.0.2/datatables.min.css" rel="stylesheet">
  <link rel="stylesheet" href="habits.css?v=20261126-1">
</head>
<body>
  <div class="app-layout">
    <div class="sidebar">
      <?php require __DIR__ . '/../../includes/logo.php'; ?>
      <a href="../dashboard/dashboard.php" class="nav-item">Dashboard</a>
      <a href="habits.php" class="nav-item active">Habits</a>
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
      <div class="page-header"><h1>Habits</h1></div>

      <?php foreach ($errors as $err): ?>
        <div class="error-box"><?php echo htmlspecialchars($err); ?></div>
      <?php endforeach; ?>

      <?php
      $renderMeasurementOptions = function () use ($measurementLabels) {
          foreach ($measurementLabels as $value => $label) {
              echo "<option value=\"" . htmlspecialchars($value) . "\">" . htmlspecialchars($label) . "</option>";
          }
      };
      ?>

      <?php if (empty($categories)): ?>
        <div class="empty-state">
          <p>You need at least one category before adding a habit.</p>
          <a href="../categories/categories.php">Create a category →</a>
        </div>
      <?php else: ?>
        <div class="auth-card habit-form-card">
          <form method="POST" action="habits.php">
            <?php echo csrfTokenInput(); ?>
            <input type="hidden" name="action" value="add">

            <div class="field"><input type="text" name="habit_name" placeholder="Habit name" required></div>

            <div class="field">
              <select name="category_id" required class="select-input">
                <option value="">Select category</option>
                <?php foreach ($categories as $cat): ?>
                  <option value="<?php echo $cat['category_id']; ?>"><?php echo htmlspecialchars($cat['category_name']); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="field">
              <select name="habit_nature" class="select-input">
                <option value="good">Good habit</option>
                <option value="bad">Bad habit</option>
              </select>
            </div>

            <div class="field">
              <select name="measurement_type" class="select-input measurement-select">
                <?php $renderMeasurementOptions(); ?>
              </select>
            </div>

            <div class="field target-value-field"><input type="time" name="target_value" placeholder="Reference time"></div>
            <div class="field target-min-value-field"><input type="number" name="target_min_value" step="any" min="0" placeholder="Minimum (optional)"></div>
            <div class="field target-max-value-field"><input type="number" name="target_max_value" step="any" min="0" placeholder="Maximum (optional)"></div>
            <div class="field target-unit-field"><input type="text" name="target_unit" maxlength="30" placeholder="Unit (e.g. minutes, hours, kg, km)"></div>
            <p class="field-help target-bounds-help">Set a minimum, maximum, or both. For example, sleep between 7 and 8 hours; use a maximum for screen time.</p>

            <div class="field">
              <select name="target_type" class="select-input">
                <option value="daily">Daily</option>
                <option value="twice a week">Twice a week</option>
                <option value="weekly">Weekly</option>
              </select>
            </div>

            <div class="field"><input type="text" name="description" placeholder="Description (optional)"></div>

            <button type="submit" class="btn-primary">Add Habit</button>
          </form>
        </div>
      <?php endif; ?>

      <?php if (empty($habits)): ?>
        <div class="empty-state"><p>No habits yet.</p></div>
      <?php else: ?>
        <table id="habits-table" class="data-table">
          <thead>
            <tr>
              <th>Habit</th>
              <th>Category</th>
              <th>Type</th>
              <th>Measure</th>
              <th>Target</th>
              <th>Frequency</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($habits as $h): ?>
              <tr>
                <td><?php echo htmlspecialchars($h['habit_name']); ?></td>
                <td><?php echo htmlspecialchars($h['category_name']); ?></td>
                <td><span class="badge-<?php echo $h['habit_nature']; ?>"><?php echo ucfirst($h['habit_nature']); ?></span></td>
                <td><?php echo htmlspecialchars($measurementLabels[$h['measurement_type']] ?? $h['measurement_type']); ?></td>
                <td><?php echo $h['measurement_type'] === 'time_of_day' && $h['target_value'] !== null
                    ? htmlspecialchars('Reference: ' . formatMeasurementTarget('time_of_day', (float) $h['target_value']))
                    : htmlspecialchars(formatMeasurementBounds(
                        $h['target_min_value'] !== null ? (float) $h['target_min_value'] : null,
                        $h['target_max_value'] !== null ? (float) $h['target_max_value'] : null,
                        $h['target_unit']
                    )); ?></td>
                <td><?php echo ucfirst($h['target_type']); ?></td>
                <td class="actions-cell">
                  <button type="button" class="btn-edit" onclick="openEditHabitDialog(<?php echo (int) $h['habit_id']; ?>)">Edit</button>
                  <a href="../subtasks/subtasks.php?habit_id=<?php echo $h['habit_id']; ?>" class="link-purple">Manage subtasks</a>
                  <?php if ($h['habit_nature'] === 'bad'): ?>
                    <a href="../bad-habit-progress/bad-habit-progress.php?habit_id=<?php echo $h['habit_id']; ?>" class="link-coral">Log progress</a>
                  <?php endif; ?>
                  <form method="POST" action="habits.php" style="display:inline;">
                    <?php echo csrfTokenInput(); ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="habit_id" value="<?php echo $h['habit_id']; ?>">
                    <?php
                      $subtaskCount = (int) $h['subtask_count'];
                      $habitDeleteMsg = 'Delete "' . $h['habit_name'] . '"? This will also delete '
                          . $subtaskCount . ' subtask(s) and all logged history for this habit. This cannot be undone.';
                    ?>
                    <button type="button" class="btn-delete" data-confirm-message="<?php echo htmlspecialchars($habitDeleteMsg); ?>">Delete</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <!-- Edit dialog — jQuery UI manages show/hide; lives outside the
           table entirely so DataTables never has to reason about it. -->
      <div id="edit-habit-dialog" title="Edit Habit" style="display:none;">
        <form method="POST" action="habits.php" id="edit-habit-form">
          <?php echo csrfTokenInput(); ?>
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="habit_id" id="edit-habit-id">

          <div class="field"><input type="text" name="habit_name" id="edit-habit-name" required></div>

          <div class="field">
            <select name="category_id" id="edit-habit-category" required class="select-input">
              <?php foreach ($categories as $cat): ?>
                <option value="<?php echo $cat['category_id']; ?>"><?php echo htmlspecialchars($cat['category_name']); ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="field">
            <select name="habit_nature" id="edit-habit-nature" class="select-input">
              <option value="good">Good habit</option>
              <option value="bad">Bad habit</option>
            </select>
          </div>

          <div class="field">
            <select name="measurement_type" id="edit-habit-measurement" class="select-input measurement-select">
              <?php $renderMeasurementOptions(); ?>
            </select>
          </div>

          <div class="field target-value-field"><input type="time" name="target_value" id="edit-habit-target-value" placeholder="Reference time"></div>
          <div class="field target-min-value-field"><input type="number" name="target_min_value" id="edit-habit-target-min-value" step="any" min="0" placeholder="Minimum (optional)"></div>
          <div class="field target-max-value-field"><input type="number" name="target_max_value" id="edit-habit-target-max-value" step="any" min="0" placeholder="Maximum (optional)"></div>
          <div class="field target-unit-field"><input type="text" name="target_unit" id="edit-habit-target-unit" maxlength="30" placeholder="Unit (e.g. minutes, hours, kg, km)"></div>
          <p class="field-help target-bounds-help">Set a minimum, maximum, or both. For example, sleep between 7 and 8 hours; use a maximum for screen time.</p>

          <div class="field">
            <select name="target_type" id="edit-habit-target-type" class="select-input">
              <option value="daily">Daily</option>
              <option value="twice a week">Twice a week</option>
              <option value="weekly">Weekly</option>
            </select>
          </div>

          <div class="field"><input type="text" name="description" id="edit-habit-description" placeholder="Description (optional)"></div>

          <button type="submit" class="btn-primary">Save changes</button>
        </form>
      </div> 

    </div>
  </div>

  <script>
    window.HABITS_DATA = <?php echo json_encode($habitsForJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.FAILED_EDIT = <?php echo $failedEditValues ? json_encode($failedEditValues, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : 'null'; ?>;
  </script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.5.1/jquery.min.js" integrity="sha512-bLT0Qm9VnAYZDflyKcBaQ2gg0hSYNQrJ8RilYldYQ1FxQYoCLtUjuuRuZo+fjqhx/qtq/1itJ0C2ejDxltZVFg==" crossorigin="anonymous"></script>
  <script src="https://code.jquery.com/ui/1.13.2/jquery-ui.min.js"></script>
  <script src="https://cdn.datatables.net/v/dt/dt-3.0.2/datatables.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <script src="/assets/js/confirm-delete.js"></script>
  <script src="habits.js"></script>
  <script src="habits-datatable.js"></script>
  <script src="/assets/js/reminder-notifications.js"></script>
</body>
</html>