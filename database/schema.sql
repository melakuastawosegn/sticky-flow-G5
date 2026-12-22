
-- 1. Users Entity (FR-001, FR-002, FR-003)
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `email` VARCHAR(150) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `avatar_color` VARCHAR(20) DEFAULT '#235c47',
  `email_verified_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. Projects Entity (FR-004, FR-006, FR-007)
CREATE TABLE IF NOT EXISTS `projects` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(150) NOT NULL,
  `description` TEXT,
  `manager_id` INT NOT NULL,
  `manager_name` VARCHAR(100) NOT NULL,
  `due_date` DATE DEFAULT NULL,
  `duration` VARCHAR(50) DEFAULT '3 Months',
  `sprints` VARCHAR(50) DEFAULT '6 Bi-weekly Sprints',
  `is_sample` TINYINT(1) DEFAULT 0,
  `pm_note` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`manager_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 3. Sub-Teams / Custom Track Structure Entity (PM-Created Sub-Teams & Track Leaders)
CREATE TABLE IF NOT EXISTS `sub_teams` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `color` VARCHAR(20) DEFAULT '#235c47',
  `leader_user_id` INT DEFAULT NULL,
  `leader_name` VARCHAR(100) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_project_subteam` (`project_id`, `name`),
  INDEX (`project_id`),
  INDEX (`leader_user_id`),
  FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`leader_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 4. Project Members Entity (FR-012, FR-013, FR-014 + Role-Based Sub-Team Access)
CREATE TABLE IF NOT EXISTS `project_members` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT NOT NULL,
  `user_id` INT DEFAULT NULL,
  `sub_team_id` INT DEFAULT NULL,
  `name` VARCHAR(100) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `role` VARCHAR(100) DEFAULT 'Frontend Engineer',
  `access_role` ENUM('pm', 'leader', 'member') DEFAULT 'member',
  `status` ENUM('active', 'pending') DEFAULT 'pending',
  `avatar_color` VARCHAR(20) DEFAULT '#5795d6',
  `invited_at` DATE DEFAULT (CURRENT_DATE),
  FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL,
  INDEX (`project_id`),
  INDEX (`sub_team_id`),
  INDEX (`email`)
) ENGINE=InnoDB;

-- 5. Project Invitations Entity (FR-015, FR-016 + Sub-Team Invitation Routing)
CREATE TABLE IF NOT EXISTS `project_invitations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT NOT NULL,
  `sub_team_id` INT DEFAULT NULL,
  `sender_id` INT NOT NULL,
  `sender_name` VARCHAR(100) NOT NULL,
  `recipient_email` VARCHAR(150) NOT NULL,
  `role` VARCHAR(100) NOT NULL,
  `invited_access_role` ENUM('leader', 'member') DEFAULT 'member',
  `duration` VARCHAR(50) DEFAULT '3 Months',
  `sprints` VARCHAR(50) DEFAULT '6 Bi-weekly Sprints',
  `start_date` DATE DEFAULT NULL,
  `due_date` DATE DEFAULT NULL,
  `note` TEXT,
  `status` ENUM('pending', 'accepted', 'rejected') DEFAULT 'pending',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 6. Board Columns Entity (FR-008)
CREATE TABLE IF NOT EXISTS `board_columns` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT NOT NULL,
  `title` VARCHAR(100) NOT NULL,
  `sort_order` INT DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 7. Task Cards Entity (FR-009, FR-010, FR-011, WIP Locking & Sub-Team Scoped Visibility)
CREATE TABLE IF NOT EXISTS `task_cards` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT NOT NULL,
  `column_id` INT NOT NULL,
  `sub_team_id` INT DEFAULT NULL,
  `title` VARCHAR(200) NOT NULL,
  `description` TEXT,
  `priority` ENUM('low', 'medium', 'high') DEFAULT 'medium',
  `color` ENUM('yellow', 'pink', 'green', 'blue', 'purple', 'orange') DEFAULT 'yellow',
  `due_date` DATE DEFAULT NULL,
  `tags` VARCHAR(255) DEFAULT '',
  `estimated_hours` DECIMAL(6,2) DEFAULT NULL,
  `locked_by_user_id` INT DEFAULT NULL,
  `locked_by_name` VARCHAR(100) DEFAULT NULL,
  `in_progress_started_at` TIMESTAMP NULL DEFAULT NULL,
  `force_terminated_count` INT DEFAULT 0,
  `last_force_returned_at` TIMESTAMP NULL DEFAULT NULL,
  `sort_order` INT DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`column_id`) REFERENCES `board_columns`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`sub_team_id`) REFERENCES `sub_teams`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`locked_by_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX (`column_id`),
  INDEX (`sub_team_id`),
  INDEX (`priority`),
  INDEX (`locked_by_user_id`),
  INDEX (`in_progress_started_at`)
) ENGINE=InnoDB;

-- 7. Subtasks Entity (FR-009)
CREATE TABLE IF NOT EXISTS `subtasks` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `task_id` INT NOT NULL,
  `text` VARCHAR(255) NOT NULL,
  `is_done` TINYINT(1) DEFAULT 0,
  `sort_order` INT DEFAULT 0,
  FOREIGN KEY (`task_id`) REFERENCES `task_cards`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 8. Notifications Entity (FR-015)
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `sender_name` VARCHAR(100) NOT NULL,
  `project_id` INT DEFAULT NULL,
  `title` VARCHAR(150) NOT NULL,
  `message` TEXT NOT NULL,
  `offered_role` VARCHAR(100) DEFAULT NULL,
  `is_read` TINYINT(1) DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 9. Activity Logs Entity (SRS Appendix B)
CREATE TABLE IF NOT EXISTS `activity_logs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT NOT NULL,
  `user_name` VARCHAR(100) NOT NULL,
  `action` VARCHAR(100) NOT NULL,
  `details` TEXT,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 10. Password Resets Entity (FR-003)
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `token_hash` VARCHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (`token_hash`),
  INDEX (`email`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 11. Pending Email Verifications (6-Digit OTP Signup Auth)
CREATE TABLE IF NOT EXISTS `email_verifications` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `email` VARCHAR(150) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `avatar_color` VARCHAR(20) DEFAULT '#235c47',
  `otp_hash` VARCHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (`email`)
) ENGINE=InnoDB;
