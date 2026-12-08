-- ==============================================================================
-- Migration: 011_enhance_caregiver_invitations.sql
-- Description: Enhances patient_invitations and caregiver_relationships for
--              cryptographic SHA-256 token hashing, single-use acceptance tracking,
--              declined state, and foreign key linkage.
-- Integrity: Non-destructive migration preserving existing relationships and audit history.
-- ==============================================================================

-- 1. Add invitation_code_hash and expand status enum on patient_invitations
ALTER TABLE `patient_invitations`
    ADD COLUMN IF NOT EXISTS `invitation_code_hash` VARCHAR(64) NULL AFTER `invitation_code`,
    ADD COLUMN IF NOT EXISTS `accepted_by_user_id` BIGINT UNSIGNED NULL AFTER `status`,
    ADD COLUMN IF NOT EXISTS `declined_at` DATETIME NULL AFTER `expires_at`,
    MODIFY COLUMN `status` ENUM('active', 'accepted', 'declined', 'expired', 'cancelled') NOT NULL DEFAULT 'active';

-- 2. Populate hash for any existing plaintext invitation codes
UPDATE `patient_invitations`
SET `invitation_code_hash` = SHA2(`invitation_code`, 256)
WHERE `invitation_code_hash` IS NULL AND `invitation_code` IS NOT NULL;

-- 3. Add index on invitation_code_hash if not exists
SET @exist := (SELECT COUNT(*) FROM information_schema.statistics
               WHERE table_schema = DATABASE() AND table_name = 'patient_invitations' AND index_name = 'idx_invitation_code_hash');
SET @sqlstmt := IF(@exist = 0, 'ALTER TABLE `patient_invitations` ADD UNIQUE INDEX `idx_invitation_code_hash` (`invitation_code_hash`)', 'SELECT 1');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Add foreign key for accepted_by_user_id if not exists
SET @exist := (SELECT COUNT(*) FROM information_schema.table_constraints
               WHERE table_schema = DATABASE() AND table_name = 'patient_invitations' AND constraint_name = 'fk_pi_accepted_by_user');
SET @sqlstmt := IF(@exist = 0, 'ALTER TABLE `patient_invitations` ADD CONSTRAINT `fk_pi_accepted_by_user` FOREIGN KEY (`accepted_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. Add invitation_id to caregiver_relationships
ALTER TABLE `caregiver_relationships`
    ADD COLUMN IF NOT EXISTS `invitation_id` BIGINT UNSIGNED NULL AFTER `invitation_code`;

-- 6. Add foreign key for invitation_id on caregiver_relationships
SET @exist := (SELECT COUNT(*) FROM information_schema.table_constraints
               WHERE table_schema = DATABASE() AND table_name = 'caregiver_relationships' AND constraint_name = 'fk_cr_invitation');
SET @sqlstmt := IF(@exist = 0, 'ALTER TABLE `caregiver_relationships` ADD CONSTRAINT `fk_cr_invitation` FOREIGN KEY (`invitation_id`) REFERENCES `patient_invitations` (`id`) ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
