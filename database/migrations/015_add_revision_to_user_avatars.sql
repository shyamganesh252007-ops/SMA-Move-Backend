-- ==============================================================================
-- Migration: 015_add_revision_to_user_avatars.sql
-- Description: Adds atomic revision counter to user_avatars table for multi-device
--              concurrency, conflict detection, and HTTP 409 stale-upload protection.
-- Integrity: Non-destructive addition with safe DEFAULT 1.
-- ==============================================================================

ALTER TABLE `user_avatars`
    ADD COLUMN IF NOT EXISTS `revision` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `sha256_hash`,
    ADD INDEX `idx_user_avatar_revision` (`user_id`, `revision`);
