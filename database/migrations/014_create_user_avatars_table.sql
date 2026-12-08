-- ==============================================================================
-- Migration: 014_create_user_avatars_table.sql
-- Description: Adds user_avatars table for secure, authenticated cloud avatar synchronization.
-- Integrity: Non-destructive addition. Foreign key constraint to users(id) with ON DELETE CASCADE.
--            Strict unique constraint on user_id ensures 1:1 account-avatar mapping and role isolation.
-- ==============================================================================

CREATE TABLE IF NOT EXISTS `user_avatars` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `role` ENUM('patient', 'caregiver', 'professional') NOT NULL,
    `storage_name` VARCHAR(255) NOT NULL,
    `file_path` VARCHAR(500) NOT NULL,
    `mime_type` VARCHAR(50) NOT NULL DEFAULT 'image/png',
    `file_size` BIGINT UNSIGNED NOT NULL,
    `width` INT UNSIGNED DEFAULT NULL,
    `height` INT UNSIGNED DEFAULT NULL,
    `sha256_hash` VARCHAR(64) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_user_avatar` (`user_id`),
    INDEX `idx_user_avatar_role` (`user_id`, `role`),
    CONSTRAINT `fk_user_avatars_user` FOREIGN KEY (`user_id`)
        REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
