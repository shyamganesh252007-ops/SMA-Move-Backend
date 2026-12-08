-- Migration 019: Caregiver Daily Task Scheduling & Patient Care Plan Integration
-- Adds patient-controlled `can_schedule_care_tasks` permission (DEFAULT 0 / DENIED),
-- recurring schedule & attribution columns on `care_tasks`, two-way assistance &
-- occurrence status tracking on `patient_task_completions`, and `care_task_activity_history`.
-- MariaDB 10.4+ compatible. DO NOT EXECUTE AUTOMATICALLY.

USE `sma_move`;

-- 1. Dedicated patient-controlled scheduling permission (Default = 0 / DENIED)
ALTER TABLE `patient_invitations`
    ADD COLUMN IF NOT EXISTS `can_schedule_care_tasks` TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_assist_appointments`;

ALTER TABLE `caregiver_relationships`
    ADD COLUMN IF NOT EXISTS `can_schedule_care_tasks` TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_assist_appointments`;

-- 2. Extend care_tasks for caregiver scheduling, recurrence, reminders, and cancellation
ALTER TABLE `care_tasks`
    MODIFY COLUMN `category` VARCHAR(80) NOT NULL DEFAULT 'Daily Routine',
    ADD COLUMN IF NOT EXISTS `created_by_user_id` BIGINT UNSIGNED NULL AFTER `patient_user_id`,
    ADD COLUMN IF NOT EXISTS `created_by_role` VARCHAR(30) NOT NULL DEFAULT 'patient' AFTER `created_by_user_id`,
    ADD COLUMN IF NOT EXISTS `task_source` VARCHAR(30) NOT NULL DEFAULT 'patient' AFTER `created_by_role`,
    ADD COLUMN IF NOT EXISTS `schedule_type` ENUM('one_time', 'daily', 'weekly') NOT NULL DEFAULT 'daily' AFTER `scheduled_time`,
    ADD COLUMN IF NOT EXISTS `scheduled_date` DATE NULL AFTER `schedule_type`,
    ADD COLUMN IF NOT EXISTS `recurrence_days` VARCHAR(32) NULL AFTER `scheduled_date`,
    ADD COLUMN IF NOT EXISTS `reminder_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `recurrence_days`,
    ADD COLUMN IF NOT EXISTS `reminder_minutes_before` INT NOT NULL DEFAULT 0 AFTER `reminder_enabled`,
    ADD COLUMN IF NOT EXISTS `cancelled_at` DATETIME NULL AFTER `is_active`,
    ADD COLUMN IF NOT EXISTS `cancelled_by_user_id` BIGINT UNSIGNED NULL AFTER `cancelled_at`;

SET @idx_ct := (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'care_tasks'
      AND index_name = 'idx_care_tasks_patient_schedule'
);
SET @sql_ct := IF(
    @idx_ct = 0,
    'ALTER TABLE `care_tasks` ADD INDEX `idx_care_tasks_patient_schedule` (`patient_user_id`, `is_active`, `schedule_type`, `scheduled_date`)',
    'SELECT 1'
);
PREPARE stmt_ct FROM @sql_ct;
EXECUTE stmt_ct;
DEALLOCATE PREPARE stmt_ct;

-- 3. Extend patient_task_completions for two-way assistance, postpone, and skip
-- Preserves existing UNIQUE KEY `unique_task_patient_date` (`patient_user_id`, `task_id`, `completed_date`)
-- so duplicate occurrences can never be created for the same patient, task, and date.
ALTER TABLE `patient_task_completions`
    ADD COLUMN IF NOT EXISTS `occurrence_status` VARCHAR(30) NOT NULL DEFAULT 'pending' AFTER `is_completed`,
    ADD COLUMN IF NOT EXISTS `updated_by_user_id` BIGINT UNSIGNED NULL AFTER `notes`,
    ADD COLUMN IF NOT EXISTS `updated_by_role` VARCHAR(30) NULL AFTER `updated_by_user_id`,
    ADD COLUMN IF NOT EXISTS `assistance_requested_at` DATETIME NULL AFTER `updated_by_role`,
    ADD COLUMN IF NOT EXISTS `assistance_note` TEXT NULL AFTER `assistance_requested_at`,
    ADD COLUMN IF NOT EXISTS `assistance_provided_at` DATETIME NULL AFTER `assistance_note`,
    ADD COLUMN IF NOT EXISTS `assistance_provided_by_user_id` BIGINT UNSIGNED NULL AFTER `assistance_provided_at`,
    ADD COLUMN IF NOT EXISTS `assistance_provider_note` TEXT NULL AFTER `assistance_provided_by_user_id`,
    ADD COLUMN IF NOT EXISTS `skip_reason` TEXT NULL AFTER `assistance_provider_note`,
    ADD COLUMN IF NOT EXISTS `postponed_to_date` DATE NULL AFTER `skip_reason`;

UPDATE `patient_task_completions`
SET `occurrence_status` = 'completed'
WHERE `is_completed` = 1 AND `occurrence_status` = 'pending';

-- 4. Care task status & assistance audit history
CREATE TABLE IF NOT EXISTS `care_task_activity_history` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `task_id` BIGINT UNSIGNED NOT NULL,
    `patient_user_id` BIGINT UNSIGNED NOT NULL,
    `occurrence_date` DATE NOT NULL,
    `actor_user_id` BIGINT UNSIGNED NOT NULL,
    `actor_role` VARCHAR(30) NOT NULL,
    `action` VARCHAR(60) NOT NULL,
    `status_from` VARCHAR(30) NULL,
    `status_to` VARCHAR(30) NOT NULL,
    `note` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_ctah_patient_date` (`patient_user_id`, `occurrence_date`, `created_at`),
    INDEX `idx_ctah_task` (`task_id`, `occurrence_date`),
    CONSTRAINT `fk_ctah_task` FOREIGN KEY (`task_id`)
        REFERENCES `care_tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ctah_patient` FOREIGN KEY (`patient_user_id`)
        REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

