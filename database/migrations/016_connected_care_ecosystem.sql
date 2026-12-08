-- Migration 016: Connected Care Ecosystem Enhancement
-- Enhances professional credential verification (India-specific healthcare registries)
-- and caregiver/professional lifecycle states with explicit consent controls.
-- Strictly least-privilege defaults and MariaDB 10.4-compatible syntax.
-- DO NOT EXECUTE AUTOMATICALLY - Designed for safe idempotent manual review.

USE `sma_move`;

-- ==============================================================================
-- 1. Enhance professional_profiles with India-specific healthcare registry fields
-- Supports Modern Medicine Doctor, Physiotherapist, Nurse, Allied Health Professional
-- Captures State Council Registration, HPR ID (ABDM), NMR ID (NMC)
-- ZERO Aadhaar storage.
-- ==============================================================================
ALTER TABLE `professional_profiles`
    ADD COLUMN IF NOT EXISTS `profession_category` ENUM(
        'modern_medicine_doctor',
        'physiotherapist',
        'nurse',
        'allied_health_professional',
        'occupational_therapist',
        'other'
    ) NULL DEFAULT NULL AFTER `specialty`,
    ADD COLUMN IF NOT EXISTS `council_name` VARCHAR(150) NULL AFTER `registration_number`,
    ADD COLUMN IF NOT EXISTS `state_jurisdiction` VARCHAR(100) NULL AFTER `council_name`,
    ADD COLUMN IF NOT EXISTS `hpr_id` VARCHAR(50) NULL COMMENT 'Healthcare Professionals Registry ID via ABDM (e.g. 14-digit or alias)' AFTER `state_jurisdiction`,
    ADD COLUMN IF NOT EXISTS `nmr_id` VARCHAR(50) NULL COMMENT 'National Medical Register ID via NMC for doctors' AFTER `hpr_id`,
    ADD COLUMN IF NOT EXISTS `verification_rejection_reason` TEXT NULL AFTER `verification_status`,
    ADD COLUMN IF NOT EXISTS `verification_submitted_at` TIMESTAMP NULL AFTER `verification_rejection_reason`;

-- Ensure verification_status enum covers the canonical professional workflow
ALTER TABLE `professional_profiles`
    MODIFY COLUMN `verification_status` ENUM(
        'not_submitted',
        'pending_documents',
        'pending',
        'additional_info_required',
        'verified',
        'rejected',
        'suspended'
    ) NOT NULL DEFAULT 'not_submitted';

-- ==============================================================================
-- 2. Enhance caregiver_relationships lifecycle status
-- Preserves existing 'pending', 'approved', 'rejected', 'revoked' values
-- Strictly canonical lifecycle states: approved is the only active state
-- Uses BIGINT UNSIGNED for revoked_by_user_id matching users.id
-- ==============================================================================
ALTER TABLE `caregiver_relationships`
    MODIFY COLUMN `access_status` ENUM(
        'pending',
        'approved',
        'rejected',
        'revoked',
        'suspended',
        'expired'
    ) NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS `revoked_by_user_id` BIGINT UNSIGNED NULL AFTER `revoked_at`,
    ADD COLUMN IF NOT EXISTS `revocation_reason` VARCHAR(255) NULL AFTER `revoked_by_user_id`;

-- ==============================================================================
-- 3. Enhance patient_professional_access lifecycle status & least-privilege defaults
-- Preserves existing 'pending', 'approved', 'revoked' values
-- Strictly canonical lifecycle states: approved is the only active state
-- Defaults clinical_notes_access = 0, care_plan_manage_access = 0 (least privilege)
-- Uses BIGINT UNSIGNED for revoked_by_user_id matching users.id
-- ==============================================================================
ALTER TABLE `patient_professional_access`
    MODIFY COLUMN `access_status` ENUM(
        'pending',
        'approved',
        'revoked',
        'suspended',
        'expired'
    ) NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS `clinical_notes_access` TINYINT(1) NOT NULL DEFAULT 0 AFTER `clinical_scope`,
    ADD COLUMN IF NOT EXISTS `care_plan_manage_access` TINYINT(1) NOT NULL DEFAULT 0 AFTER `clinical_notes_access`,
    ADD COLUMN IF NOT EXISTS `revoked_by_user_id` BIGINT UNSIGNED NULL AFTER `revoked_at`,
    ADD COLUMN IF NOT EXISTS `revocation_reason` VARCHAR(255) NULL AFTER `revoked_by_user_id`;

-- ==============================================================================
-- 4. Idempotent Index Optimizations for MariaDB 10.4+
-- Avoids syntax failure on MariaDB 10.4 which does not support CREATE INDEX IF NOT EXISTS
-- ==============================================================================

-- Index: idx_caregiver_rel_status on caregiver_relationships
SET @exist := (SELECT COUNT(*) FROM information_schema.statistics
               WHERE table_schema = DATABASE() AND table_name = 'caregiver_relationships' AND index_name = 'idx_caregiver_rel_status');
SET @sqlstmt := IF(@exist = 0, 'ALTER TABLE `caregiver_relationships` ADD INDEX `idx_caregiver_rel_status` (`caregiver_user_id`, `access_status`)', 'SELECT 1');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index: idx_patient_rel_status on caregiver_relationships
SET @exist := (SELECT COUNT(*) FROM information_schema.statistics
               WHERE table_schema = DATABASE() AND table_name = 'caregiver_relationships' AND index_name = 'idx_patient_rel_status');
SET @sqlstmt := IF(@exist = 0, 'ALTER TABLE `caregiver_relationships` ADD INDEX `idx_patient_rel_status` (`patient_user_id`, `access_status`)', 'SELECT 1');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index: idx_prof_access_patient on patient_professional_access
SET @exist := (SELECT COUNT(*) FROM information_schema.statistics
               WHERE table_schema = DATABASE() AND table_name = 'patient_professional_access' AND index_name = 'idx_prof_access_patient');
SET @sqlstmt := IF(@exist = 0, 'ALTER TABLE `patient_professional_access` ADD INDEX `idx_prof_access_patient` (`patient_user_id`, `access_status`)', 'SELECT 1');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index: idx_prof_profile_category on professional_profiles
SET @exist := (SELECT COUNT(*) FROM information_schema.statistics
               WHERE table_schema = DATABASE() AND table_name = 'professional_profiles' AND index_name = 'idx_prof_profile_category');
SET @sqlstmt := IF(@exist = 0, 'ALTER TABLE `professional_profiles` ADD INDEX `idx_prof_profile_category` (`profession_category`, `verification_status`)', 'SELECT 1');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
