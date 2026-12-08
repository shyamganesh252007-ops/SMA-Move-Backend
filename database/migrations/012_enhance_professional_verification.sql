-- ==============================================================================
-- Migration: 012_enhance_professional_verification.sql
-- Description: Enhances professional verification workflow:
--              1. Expands verification_status enum to distinct authoritative states.
--              2. Adds hpr_id and specialty columns to professional_profiles.
--              3. Creates professional_verification_documents table for genuine document uploads.
-- ==============================================================================

-- 1. Modify professional_profiles table
ALTER TABLE `professional_profiles`
    MODIFY COLUMN `verification_status` ENUM(
        'not_submitted',
        'pending_documents',
        'pending',
        'additional_info_required',
        'verified',
        'rejected',
        'suspended'
    ) NOT NULL DEFAULT 'not_submitted',
    ADD COLUMN IF NOT EXISTS `hpr_id` VARCHAR(50) DEFAULT NULL AFTER `registration_number`,
    ADD COLUMN IF NOT EXISTS `specialty` VARCHAR(150) DEFAULT NULL AFTER `institution_name`;

-- 2. Professional Verification Documents Table
CREATE TABLE IF NOT EXISTS `professional_verification_documents` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `professional_user_id` BIGINT UNSIGNED NOT NULL,
    `document_type` ENUM('council_registration', 'government_id', 'institutional_id', 'other') NOT NULL,
    `file_name` VARCHAR(255) NOT NULL,
    `file_path` VARCHAR(500) NOT NULL,
    `file_size` BIGINT UNSIGNED NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `status` ENUM('submitted', 'verified', 'rejected') NOT NULL DEFAULT 'submitted',
    `uploaded_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_pvd_prof` (`professional_user_id`),
    INDEX `idx_pvd_type` (`professional_user_id`, `document_type`),
    CONSTRAINT `fk_pvd_prof_user` FOREIGN KEY (`professional_user_id`)
        REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
