-- Migration 018: Connected Care 2.0 (Persistent Lifecycle & Granular Consent)
-- Enhances patient_invitations, caregiver_relationships, and patient_professional_access
-- with identity-based recipient linking, granular least-privilege scopes, and lifecycle timestamps.
-- MariaDB 10.4+ compatible. DO NOT EXECUTE AUTOMATICALLY.

USE `sma_move`;

-- 1. Persistent Invitation Lifecycle Enhancements
ALTER TABLE `patient_invitations`
    ADD COLUMN IF NOT EXISTS `recipient_user_id` BIGINT UNSIGNED NULL AFTER `caregiver_contact`,
    ADD COLUMN IF NOT EXISTS `can_view_health_observations` TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_edit_assistance`,
    ADD COLUMN IF NOT EXISTS `can_assist_appointments` TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_view_health_observations`,
    ADD COLUMN IF NOT EXISTS `accepted_at` TIMESTAMP NULL AFTER `accepted_by_user_id`,
    ADD COLUMN IF NOT EXISTS `declined_at` TIMESTAMP NULL AFTER `accepted_at`,
    ADD COLUMN IF NOT EXISTS `cancelled_at` TIMESTAMP NULL AFTER `declined_at`;

-- 2. Granular Caregiver Relationship Permissions (Least-Privilege Defaults = 0)
ALTER TABLE `caregiver_relationships`
    ADD COLUMN IF NOT EXISTS `can_view_health_observations` TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_edit_assistance`,
    ADD COLUMN IF NOT EXISTS `can_assist_appointments` TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_view_health_observations`;

-- 3. Two-Sided Healthcare Professional Request & Granular Scope Enhancements
ALTER TABLE `patient_professional_access`
    ADD COLUMN IF NOT EXISTS `requested_by_user_id` BIGINT UNSIGNED NULL AFTER `professional_user_id`,
    ADD COLUMN IF NOT EXISTS `health_observations_access` TINYINT(1) NOT NULL DEFAULT 0 AFTER `care_plan_manage_access`,
    ADD COLUMN IF NOT EXISTS `records_access` TINYINT(1) NOT NULL DEFAULT 0 AFTER `health_observations_access`,
    ADD COLUMN IF NOT EXISTS `movetrack_access` TINYINT(1) NOT NULL DEFAULT 0 AFTER `records_access`,
    ADD COLUMN IF NOT EXISTS `requested_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP AFTER `authorized_at`;
