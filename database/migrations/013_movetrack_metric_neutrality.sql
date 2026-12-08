-- ==============================================================================
-- Migration: 013_movetrack_metric_neutrality.sql
-- Description: Sets default for tracking_quality_summary to neutral 'Not assessed'.
--              Preserves all historical patient records without modification.
-- ==============================================================================

ALTER TABLE `movetrack_sessions`
    MODIFY COLUMN `tracking_quality_summary` VARCHAR(100) NOT NULL DEFAULT 'Not assessed';
