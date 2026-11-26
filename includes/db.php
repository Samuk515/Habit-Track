<?php
declare(strict_types=1);

$host = getenv('DB_HOST') ?: '127.0.0.1';
$db = getenv('DB_NAME') ?: 'habit_track_db';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';
$charset = 'utf8mb4';

$conn = mysqli_connect($host, $user, $pass, $db);

if (!$conn) {
    error_log('DB connection failed: ' . mysqli_connect_error());
    die('A system error occurred. Please try again later.');
}

mysqli_set_charset($conn, $charset);

$ddlStatements = [
    "CREATE TABLE IF NOT EXISTS USER (
        user_id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(150) NOT NULL UNIQUE,
        secondary_email VARCHAR(150) DEFAULT NULL,
        password VARCHAR(255) NOT NULL,
        notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
        email_verified_at TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS EMAIL_VERIFICATION (
        verification_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        expires_at TIMESTAMP NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES USER(user_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS CATEGORY (
        category_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        category_name VARCHAR(100) NOT NULL,
        description VARCHAR(255),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES USER(user_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS HABIT (
        habit_id INT AUTO_INCREMENT PRIMARY KEY,
        category_id INT NOT NULL,
        habit_name VARCHAR(100) NOT NULL,
        habit_nature ENUM('good', 'bad') NOT NULL DEFAULT 'good',
        measurement_type ENUM('boolean', 'count', 'duration', 'weight', 'distance', 'rating', 'percentage', 'steps', 'custom', 'money', 'time_of_day', 'score', 'volume', 'partial') NOT NULL DEFAULT 'boolean',
        target_value DECIMAL(12,3) NULL,
        target_min_value DECIMAL(12,3) NULL,
        target_max_value DECIMAL(12,3) NULL,
        target_unit VARCHAR(30) NULL,
        target_direction ENUM('at_least', 'at_most') NOT NULL DEFAULT 'at_least',
        target_type ENUM('daily', 'twice a week', 'weekly') NOT NULL DEFAULT 'daily',
        description TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (category_id) REFERENCES CATEGORY(category_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS SUBTASK (
        subtask_id INT AUTO_INCREMENT PRIMARY KEY,
        habit_id INT NOT NULL,
        subtask_name VARCHAR(150) NOT NULL,
        description VARCHAR(255),
        is_optional TINYINT(1) NOT NULL DEFAULT 0,
        order_no INT NOT NULL DEFAULT 0,
        FOREIGN KEY (habit_id) REFERENCES HABIT(habit_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS HABIT_LOG (
        log_id INT AUTO_INCREMENT PRIMARY KEY,
        habit_id INT NOT NULL,
        subtask_id INT NULL,
        subtask_key INT GENERATED ALWAYS AS (IFNULL(subtask_id, 0)) VIRTUAL,
        log_date DATE NOT NULL,
        value DECIMAL(12,3) NULL,
        unit VARCHAR(30) NULL,
        status ENUM('done','skipped','partial') NOT NULL DEFAULT 'done',
        notes VARCHAR(255),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (habit_id) REFERENCES HABIT(habit_id) ON DELETE CASCADE,
        FOREIGN KEY (subtask_id) REFERENCES SUBTASK(subtask_id) ON DELETE SET NULL,
        UNIQUE KEY unique_habit_subtask_per_day (habit_id, log_date, subtask_key)
    )",
    "CREATE TABLE IF NOT EXISTS STREAK (
        streak_id INT AUTO_INCREMENT PRIMARY KEY,
        habit_id INT NOT NULL UNIQUE,
        current_streak INT NOT NULL DEFAULT 0,
        longest_streak INT NOT NULL DEFAULT 0,
        FOREIGN KEY (habit_id) REFERENCES HABIT(habit_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS Bad_Habit_Progress (
        progress_id INT AUTO_INCREMENT PRIMARY KEY,
        log_id INT NOT NULL,
        log_date DATE NOT NULL,
        value INT NULL,
        notes VARCHAR(255),
        FOREIGN KEY (log_id) REFERENCES HABIT_LOG(log_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS BAD_HABIT_OCCURRENCE (
        occurrence_id INT AUTO_INCREMENT PRIMARY KEY,
        habit_id INT NOT NULL,
        occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        value DECIMAL(12,3) NULL,
        unit VARCHAR(30) NULL,
        notes VARCHAR(255) NULL,
        legacy_progress_id INT NULL UNIQUE,
        FOREIGN KEY (habit_id) REFERENCES HABIT(habit_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS REMINDER (
        reminder_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        subtask_id INT NULL,
        label VARCHAR(255) NULL,
        reminder_time TIME NOT NULL,
        once_date DATE NULL,
        weekly_day TINYINT UNSIGNED NULL,
        reminder_type ENUM('once', 'daily', 'weekly') NOT NULL DEFAULT 'daily',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        FOREIGN KEY (user_id) REFERENCES USER(user_id) ON DELETE CASCADE,
        FOREIGN KEY (subtask_id) REFERENCES SUBTASK(subtask_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS CALENDAR_EVENT (
        event_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        subtask_id INT NULL,
        habit_id INT NULL,
        label VARCHAR(255) NOT NULL,
        event_date DATE NOT NULL,
        description VARCHAR(255) NULL,
        event_type VARCHAR(50) NOT NULL,
        ref_id INT NULL,
        FOREIGN KEY (user_id) REFERENCES USER(user_id) ON DELETE CASCADE,
        FOREIGN KEY (subtask_id) REFERENCES SUBTASK(subtask_id) ON DELETE CASCADE,
        FOREIGN KEY (ref_id) REFERENCES HABIT_LOG(log_id) ON DELETE CASCADE
    )",
];

foreach ($ddlStatements as $sql) {
    $result = mysqli_query($conn, $sql);
    if ($result === false) {
        error_log('DB schema creation failed: ' . mysqli_error($conn) . ' :: ' . $sql);
        die('A system error occurred while initializing the database.');
    }
}

$targetUnitColumn = mysqli_query($conn, "SHOW COLUMNS FROM HABIT LIKE 'target_unit'");
if ($targetUnitColumn && mysqli_num_rows($targetUnitColumn) === 0) {
    $alterResult = mysqli_query($conn, 'ALTER TABLE HABIT ADD COLUMN target_unit VARCHAR(30) NULL AFTER target_value');
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$targetDirectionColumn = mysqli_query($conn, "SHOW COLUMNS FROM HABIT LIKE 'target_direction'");
if ($targetDirectionColumn === false) {
    error_log('DB schema check failed: ' . mysqli_error($conn));
    die('A system error occurred while checking the database schema.');
}
if (mysqli_num_rows($targetDirectionColumn) === 0) {
    $alterResult = mysqli_query(
        $conn,
        "ALTER TABLE HABIT ADD COLUMN target_direction ENUM('at_least', 'at_most') NOT NULL DEFAULT 'at_least' AFTER target_unit"
    );
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$targetMinValueColumn = mysqli_query($conn, "SHOW COLUMNS FROM HABIT LIKE 'target_min_value'");
if ($targetMinValueColumn === false) {
    error_log('DB schema check failed: ' . mysqli_error($conn));
    die('A system error occurred while checking the database schema.');
}
if (mysqli_num_rows($targetMinValueColumn) === 0) {
    $alterResult = mysqli_query($conn, 'ALTER TABLE HABIT ADD COLUMN target_min_value DECIMAL(12,3) NULL AFTER target_value');
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$targetMaxValueColumn = mysqli_query($conn, "SHOW COLUMNS FROM HABIT LIKE 'target_max_value'");
if ($targetMaxValueColumn === false) {
    error_log('DB schema check failed: ' . mysqli_error($conn));
    die('A system error occurred while checking the database schema.');
}
if (mysqli_num_rows($targetMaxValueColumn) === 0) {
    $alterResult = mysqli_query($conn, 'ALTER TABLE HABIT ADD COLUMN target_max_value DECIMAL(12,3) NULL AFTER target_min_value');
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$targetBoundsBackfill = mysqli_query($conn, "UPDATE HABIT
    SET target_min_value = CASE WHEN target_direction = 'at_least' THEN target_value ELSE target_min_value END,
        target_max_value = CASE WHEN target_direction = 'at_most' THEN target_value ELSE target_max_value END
    WHERE measurement_type <> 'time_of_day'
      AND target_value IS NOT NULL
      AND target_min_value IS NULL
      AND target_max_value IS NULL");
if ($targetBoundsBackfill === false) {
    error_log('DB schema migration failed: ' . mysqli_error($conn));
    die('A system error occurred while updating the database.');
}

$habitTargetValueColumn = mysqli_query($conn, "SHOW COLUMNS FROM HABIT LIKE 'target_value'");
$habitTargetValueDefinition = $habitTargetValueColumn ? mysqli_fetch_assoc($habitTargetValueColumn) : null;
if ($habitTargetValueDefinition && stripos($habitTargetValueDefinition['Type'], 'decimal') !== 0) {
    $alterResult = mysqli_query($conn, 'ALTER TABLE HABIT MODIFY COLUMN target_value DECIMAL(12,3) NULL');
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$habitLogValueColumn = mysqli_query($conn, "SHOW COLUMNS FROM HABIT_LOG LIKE 'value'");
$habitLogValueDefinition = $habitLogValueColumn ? mysqli_fetch_assoc($habitLogValueColumn) : null;
if ($habitLogValueDefinition && stripos($habitLogValueDefinition['Type'], 'decimal') !== 0) {
    $alterResult = mysqli_query($conn, 'ALTER TABLE HABIT_LOG MODIFY COLUMN value DECIMAL(12,3) NULL');
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$subtaskKeyColumn = mysqli_query($conn, "SHOW COLUMNS FROM HABIT_LOG LIKE 'subtask_key'");
if ($subtaskKeyColumn && mysqli_num_rows($subtaskKeyColumn) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE HABIT_LOG ADD COLUMN subtask_key INT GENERATED ALWAYS AS (IFNULL(subtask_id, 0)) VIRTUAL AFTER subtask_id'
    );
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$newHabitLogIndex = mysqli_query($conn, "SHOW INDEX FROM HABIT_LOG WHERE Key_name = 'unique_habit_subtask_per_day'");
if ($newHabitLogIndex && mysqli_num_rows($newHabitLogIndex) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE HABIT_LOG ADD UNIQUE KEY unique_habit_subtask_per_day (habit_id, log_date, subtask_key)'
    );
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$oldHabitLogIndex = mysqli_query($conn, "SHOW INDEX FROM HABIT_LOG WHERE Key_name = 'unique_habit_per_day'");
if ($oldHabitLogIndex && mysqli_num_rows($oldHabitLogIndex) > 0) {
    $alterResult = mysqli_query($conn, 'ALTER TABLE HABIT_LOG DROP INDEX unique_habit_per_day');
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$reminderOnceDateColumn = mysqli_query($conn, "SHOW COLUMNS FROM REMINDER LIKE 'once_date'");
if ($reminderOnceDateColumn && mysqli_num_rows($reminderOnceDateColumn) === 0) {
    $alterResult = mysqli_query($conn, 'ALTER TABLE REMINDER ADD COLUMN once_date DATE NULL AFTER reminder_time');
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$reminderWeeklyDayColumn = mysqli_query($conn, "SHOW COLUMNS FROM REMINDER LIKE 'weekly_day'");
if ($reminderWeeklyDayColumn && mysqli_num_rows($reminderWeeklyDayColumn) === 0) {
    $alterResult = mysqli_query($conn, 'ALTER TABLE REMINDER ADD COLUMN weekly_day TINYINT UNSIGNED NULL AFTER once_date');
    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$reminderBackfill = mysqli_query($conn, "UPDATE REMINDER SET once_date = CURDATE() WHERE reminder_type = 'once' AND once_date IS NULL");
if ($reminderBackfill === false) {
    error_log('DB schema migration failed: ' . mysqli_error($conn));
    die('A system error occurred while updating the database.');
}
$weeklyReminderBackfill = mysqli_query($conn, "UPDATE REMINDER SET weekly_day = 1 WHERE reminder_type = 'weekly' AND weekly_day IS NULL");
if ($weeklyReminderBackfill === false) {
    error_log('DB schema migration failed: ' . mysqli_error($conn));
    die('A system error occurred while updating the database.');
}

$legacyProgressMigration = mysqli_query($conn, "INSERT IGNORE INTO BAD_HABIT_OCCURRENCE
    (habit_id, occurred_at, value, notes, legacy_progress_id)
    SELECT HABIT_LOG.habit_id, CONCAT(Bad_Habit_Progress.log_date, ' 00:00:00'),
           Bad_Habit_Progress.value, Bad_Habit_Progress.notes, Bad_Habit_Progress.progress_id
    FROM Bad_Habit_Progress
    INNER JOIN HABIT_LOG ON Bad_Habit_Progress.log_id = HABIT_LOG.log_id
    INNER JOIN HABIT ON HABIT_LOG.habit_id = HABIT.habit_id
    WHERE HABIT.habit_nature = 'bad'");
if ($legacyProgressMigration === false) {
    error_log('DB schema migration failed: ' . mysqli_error($conn));
    die('A system error occurred while updating the database.');
}

$legacyProgressCleanup = mysqli_query($conn, 'DELETE FROM Bad_Habit_Progress
    WHERE progress_id IN (
        SELECT legacy_progress_id FROM BAD_HABIT_OCCURRENCE
        WHERE legacy_progress_id IS NOT NULL
    )');
if ($legacyProgressCleanup === false) {
    error_log('DB schema migration failed: ' . mysqli_error($conn));
    die('A system error occurred while updating the database.');
}

$calendarDescriptionColumn = mysqli_query($conn, "SHOW COLUMNS FROM CALENDAR_EVENT LIKE 'description'");
if ($calendarDescriptionColumn && mysqli_num_rows($calendarDescriptionColumn) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE CALENDAR_EVENT ADD COLUMN description VARCHAR(255) NULL AFTER event_date'
    );

    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$verificationOtpColumn = mysqli_query($conn, "SHOW COLUMNS FROM EMAIL_VERIFICATION LIKE 'otp_hash'");
if ($verificationOtpColumn && mysqli_num_rows($verificationOtpColumn) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE EMAIL_VERIFICATION ADD COLUMN otp_hash CHAR(64) DEFAULT NULL AFTER token_hash'
    );

    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$calendarUserIdColumn = mysqli_query($conn, "SHOW COLUMNS FROM CALENDAR_EVENT LIKE 'user_id'");
if ($calendarUserIdColumn && mysqli_num_rows($calendarUserIdColumn) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE CALENDAR_EVENT ADD COLUMN user_id INT NOT NULL AFTER event_id'
    );

    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$calendarHabitIdColumn = mysqli_query($conn, "SHOW COLUMNS FROM CALENDAR_EVENT LIKE 'habit_id'");
if ($calendarHabitIdColumn && mysqli_num_rows($calendarHabitIdColumn) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE CALENDAR_EVENT ADD COLUMN habit_id INT NULL AFTER subtask_id'
    );

    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$calendarSubtaskColumn = mysqli_query($conn, "SHOW COLUMNS FROM CALENDAR_EVENT LIKE 'subtask_id'");
if ($calendarSubtaskColumn && mysqli_num_rows($calendarSubtaskColumn) > 0) {
    $calendarSubtaskDefinition = mysqli_fetch_assoc($calendarSubtaskColumn);
    if ($calendarSubtaskDefinition && $calendarSubtaskDefinition['Null'] !== 'YES') {
        $alterResult = mysqli_query(
            $conn,
            'ALTER TABLE CALENDAR_EVENT MODIFY COLUMN subtask_id INT NULL'
        );

        if ($alterResult === false) {
            error_log('DB schema migration failed: ' . mysqli_error($conn));
            die('A system error occurred while updating the database.');
        }
    }
}

$userColumnsResult = mysqli_query($conn, "SHOW COLUMNS FROM USER LIKE 'email_verified_at'");
if ($userColumnsResult && mysqli_num_rows($userColumnsResult) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE USER ADD COLUMN email_verified_at TIMESTAMP NULL DEFAULT NULL AFTER password'
    );

    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }

    mysqli_query($conn, 'UPDATE USER SET email_verified_at = COALESCE(email_verified_at, created_at, NOW())');
}

$secondaryEmailColumn = mysqli_query($conn, "SHOW COLUMNS FROM USER LIKE 'secondary_email'");
if ($secondaryEmailColumn && mysqli_num_rows($secondaryEmailColumn) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE USER ADD COLUMN secondary_email VARCHAR(150) DEFAULT NULL AFTER email'
    );

    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}

$notificationsColumnResult = mysqli_query($conn, "SHOW COLUMNS FROM USER LIKE 'notifications_enabled'");
if ($notificationsColumnResult && mysqli_num_rows($notificationsColumnResult) === 0) {
    $alterResult = mysqli_query(
        $conn,
        'ALTER TABLE USER ADD COLUMN notifications_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER password'
    );

    if ($alterResult === false) {
        error_log('DB schema migration failed: ' . mysqli_error($conn));
        die('A system error occurred while updating the database.');
    }
}
;
