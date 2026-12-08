-- ==============================================================================
-- Migration: 020_professional_recommendations.sql
-- Description: Adds professional care recommendation lifecycle columns to care_tasks.
--              Uses existing `is_active` column to control whether an approved task
--              is currently active in the patient's Care Plan.
-- ==============================================================================

ALTER TABLE `care_tasks`
    ADD COLUMN IF NOT EXISTS `recommendation_status`
        ENUM('none','pending_patient_approval','approved','declined','paused','cancelled')
        NOT NULL DEFAULT 'none'
        AFTER `task_source`,
    ADD COLUMN IF NOT EXISTS `safety_instructions`
        TEXT NULL
        AFTER `description`,
    ADD COLUMN IF NOT EXISTS `responded_at`
        DATETIME NULL
        AFTER `updated_at`;
