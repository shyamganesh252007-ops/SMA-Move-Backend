-- ==============================================================================
-- Migration: 017_patient_medical_documents.sql
-- Description: Creates patient_medical_documents table for encrypted medical vault.
-- Privacy & Security:
--   - Enforces patient ownership and strict foreign key integrity.
--   - Indexing on (patient_user_id, category) for fast clinical filtering.
--   - Stores file metadata without exposing raw files through public web paths.
-- ==============================================================================

USE `sma_move`;

CREATE TABLE IF NOT EXISTS `patient_medical_documents` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `patient_user_id` BIGINT UNSIGNED NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `category` ENUM(
        'prescriptions',
        'lab_reports',
        'clinical_reports',
        'discharge_summaries',
        'imaging_reports',
        'other'
    ) NOT NULL DEFAULT 'other',
    `file_name` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `file_size_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `file_path` VARCHAR(500) NULL,
    `document_date` DATE NULL,
    `notes` TEXT NULL,
    `ocr_status` VARCHAR(50) NOT NULL DEFAULT 'none',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_pmd_patient` (`patient_user_id`),
    INDEX `idx_pmd_category` (`patient_user_id`, `category`),
    CONSTRAINT `fk_pmd_patient_user` FOREIGN KEY (`patient_user_id`)
        REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
