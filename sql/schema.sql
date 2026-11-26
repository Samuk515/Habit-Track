-- USER table
CREATE TABLE USER (
  user_id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  secondary_email VARCHAR(150) DEFAULT NULL,
  password VARCHAR(255) NOT NULL,
  notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
  email_verified_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- EMAIL_VERIFICATION table
CREATE TABLE EMAIL_VERIFICATION (
  verification_id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  otp_hash CHAR(64) DEFAULT NULL,
  expires_at TIMESTAMP NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES USER(user_id) ON DELETE CASCADE
);

-- CATEGORY table
CREATE TABLE CATEGORY (
  category_id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  category_name VARCHAR(100) NOT NULL,
  description VARCHAR(255),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES USER(user_id) ON DELETE CASCADE
);

-- HABIT table
CREATE TABLE HABIT (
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
);

-- SUBTASK table (references HABIT table)
CREATE TABLE SUBTASK (
  subtask_id INT AUTO_INCREMENT PRIMARY KEY,
  habit_id INT NOT NULL,
  subtask_name VARCHAR(150) NOT NULL,
  description VARCHAR(255),
  is_optional TINYINT(1) NOT NULL DEFAULT 0,
  order_no INT NOT NULL DEFAULT 0,
  FOREIGN KEY (habit_id) REFERENCES HABIT(habit_id) ON DELETE CASCADE
);

-- HABIT_LOG table (note: references HABIT and SUBTASK tables)
CREATE TABLE HABIT_LOG (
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
);

-- STREAK table (references HABIT table)
CREATE TABLE STREAK (
  streak_id INT AUTO_INCREMENT PRIMARY KEY,
  habit_id INT NOT NULL UNIQUE,
  current_streak INT NOT NULL DEFAULT 0,
  longest_streak INT NOT NULL DEFAULT 0,
  FOREIGN KEY (habit_id) REFERENCES HABIT(habit_id) ON DELETE CASCADE
);

-- Bad_Habit_Progress table (references HABIT_LOG table)
CREATE TABLE Bad_Habit_Progress (
  progress_id INT AUTO_INCREMENT PRIMARY KEY,
  log_id INT NOT NULL,
  log_date DATE NOT NULL,
  value INT NULL,
  notes VARCHAR(255),
  FOREIGN KEY (log_id) REFERENCES HABIT_LOG(log_id) ON DELETE CASCADE
);

-- Bad-habit occurrences are events, not successful habit check-ins.
CREATE TABLE BAD_HABIT_OCCURRENCE (
  occurrence_id INT AUTO_INCREMENT PRIMARY KEY,
  habit_id INT NOT NULL,
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  value DECIMAL(12,3) NULL,
  unit VARCHAR(30) NULL,
  notes VARCHAR(255) NULL,
  legacy_progress_id INT NULL UNIQUE,
  FOREIGN KEY (habit_id) REFERENCES HABIT(habit_id) ON DELETE CASCADE
);

-- REMINDER table (references USER and optional SUBTASK)
CREATE TABLE IF NOT EXISTS REMINDER (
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
);

-- CALENDAR_EVENT table (references USER, SUBTASK, and HABIT_LOG tables)
CREATE TABLE IF NOT EXISTS CALENDAR_EVENT (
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
);
