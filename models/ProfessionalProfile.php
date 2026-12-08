<?php
declare(strict_types=1);

/**
 * SMA-Move — Healthcare Professional Profile Model
 */

namespace SmaMove\Models;

require_once dirname(__DIR__) . '/config/database.php';

use SmaMove\Config\Database;
use PDO;

class ProfessionalProfile
{
    public static function create(int $userId, array $data = []): int
    {
        $pdo = Database::getConnection();
        $sql = "INSERT INTO professional_profiles (
            user_id,
            professional_title,
            qualification,
            profession_category,
            registration_number,
            council_name,
            state_jurisdiction,
            hpr_id,
            nmr_id,
            institution_name,
            specialty,
            verification_status
        ) VALUES (
            :user_id,
            :professional_title,
            :qualification,
            :profession_category,
            :registration_number,
            :council_name,
            :state_jurisdiction,
            :hpr_id,
            :nmr_id,
            :institution_name,
            :specialty,
            'not_submitted'
        )";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':user_id' => $userId,
            ':professional_title' => $data['professional_title'] ?? null,
            ':qualification' => $data['qualification'] ?? null,
            ':profession_category' => $data['profession_category'] ?? null,
            ':registration_number' => $data['registration_number'] ?? null,
            ':council_name' => $data['council_name'] ?? null,
            ':state_jurisdiction' => $data['state_jurisdiction'] ?? null,
            ':hpr_id' => $data['hpr_id'] ?? null,
            ':nmr_id' => $data['nmr_id'] ?? null,
            ':institution_name' => $data['institution_name'] ?? null,
            ':specialty' => $data['specialty'] ?? null,
        ]);

        return (int)$pdo->lastInsertId();
    }

    public static function findByUserId(int $userId): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, user_id, professional_title, qualification, profession_category, registration_number, council_name, state_jurisdiction, hpr_id, nmr_id, institution_name, specialty, verification_status, verification_rejection_reason, verification_submitted_at, verified_by_user_id, verification_notes, verified_at, created_at, updated_at FROM professional_profiles WHERE user_id = :user_id LIMIT 1");
        $stmt->execute([':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row && isset($row['verification_status'])) {
            $row['verification_status'] = self::normalizeVerificationStatus((string)$row['verification_status'], true);
        }

        return $row ?: null;
    }

    /**
     * Normalize legacy aliases and transitional states to canonical persisted states.
     * Rejects unknown/invalid status inputs explicitly rather than silently defaulting.
     * Defaulting to 'not_submitted' is permitted only for documented creation paths where status is optional.
     */
    public static function normalizeVerificationStatus(?string $status, bool $allowDefaultNotSubmitted = false): string
    {
        if ($status === null || trim($status) === '') {
            if ($allowDefaultNotSubmitted) {
                return 'not_submitted';
            }
            throw new \InvalidArgumentException("Missing professional verification status.");
        }

        $cleaned = strtolower(trim($status));
        return match ($cleaned) {
            'not_submitted', 'unverified', 'draft' => 'not_submitted',
            'pending_documents' => 'pending_documents',
            'pending', 'submitted', 'in_review' => 'pending',
            'additional_info_required', 'action_required' => 'additional_info_required',
            'verified', 'approved' => 'verified',
            'rejected', 'declined' => 'rejected',
            'suspended' => 'suspended',
            default => throw new \InvalidArgumentException("Invalid professional verification status: '{$status}'. Expected one of: not_submitted, pending_documents, pending, additional_info_required, verified, rejected, suspended.")
        };
    }

    /**
     * Submit professional credentials for verification review.
     */
    public static function submitVerification(int $userId, array $data): bool
    {
        $pdo = Database::getConnection();

        $sql = "UPDATE professional_profiles SET
                    professional_title = COALESCE(:title, professional_title),
                    qualification = COALESCE(:qual, qualification),
                    profession_category = COALESCE(:prof_cat, profession_category),
                    registration_number = :reg_num,
                    council_name = COALESCE(:council_name, council_name),
                    state_jurisdiction = COALESCE(:state_jurisdiction, state_jurisdiction),
                    hpr_id = COALESCE(:hpr_id, hpr_id),
                    nmr_id = COALESCE(:nmr_id, nmr_id),
                    institution_name = :inst_name,
                    specialty = COALESCE(:specialty, specialty),
                    verification_status = 'pending',
                    verification_submitted_at = NOW()
                WHERE user_id = :uid";

        $stmt = $pdo->prepare($sql);
        return $stmt->execute([
            ':title' => $data['professional_title'] ?? null,
            ':qual' => $data['qualification'] ?? null,
            ':prof_cat' => $data['profession_category'] ?? null,
            ':reg_num' => trim($data['registration_number']),
            ':council_name' => isset($data['council_name']) ? trim($data['council_name']) : null,
            ':state_jurisdiction' => isset($data['state_jurisdiction']) ? trim($data['state_jurisdiction']) : null,
            ':hpr_id' => isset($data['hpr_id']) && trim($data['hpr_id']) !== '' ? trim($data['hpr_id']) : null,
            ':nmr_id' => isset($data['nmr_id']) && trim($data['nmr_id']) !== '' ? trim($data['nmr_id']) : null,
            ':inst_name' => trim($data['institution_name']),
            ':specialty' => isset($data['specialty']) ? trim($data['specialty']) : null,
            ':uid' => $userId
        ]);
    }

    /**
     * Directly update verification status. Normalizes aliases before persistence.
     */
    public static function setVerificationStatus(int $userId, string $status): bool
    {
        $normalized = self::normalizeVerificationStatus($status);
        $allowed = [
            'not_submitted',
            'pending_documents',
            'pending',
            'additional_info_required',
            'verified',
            'rejected',
            'suspended'
        ];
        if (!in_array($normalized, $allowed, true)) {
            return false;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE professional_profiles SET verification_status = :status, verified_at = CASE WHEN :status_v = 'verified' THEN NOW() ELSE NULL END WHERE user_id = :uid");
        return $stmt->execute([
            ':status' => $normalized,
            ':status_v' => $normalized,
            ':uid' => $userId
        ]);
    }

    /**
     * Administrative verification of professional credentials with audit logging.
     */
    public static function adminVerify(
        int $professionalUserId,
        int $adminUserId,
        string $status,
        ?string $notes = null
    ): bool {
        $normalized = self::normalizeVerificationStatus($status);
        $allowed = [
            'not_submitted',
            'pending_documents',
            'pending',
            'additional_info_required',
            'verified',
            'rejected',
            'suspended'
        ];
        if (!in_array($normalized, $allowed, true)) {
            return false;
        }

        $pdo = Database::getConnection();
        $sql = "UPDATE professional_profiles SET
                    verification_status = :status,
                    verified_by_user_id = :admin_id,
                    verification_notes = :notes,
                    verified_at = CASE WHEN :status_check = 'verified' THEN NOW() ELSE NULL END
                WHERE user_id = :uid";

        $stmt = $pdo->prepare($sql);
        return $stmt->execute([
            ':status' => $status,
            ':status_check' => $status,
            ':admin_id' => $adminUserId,
            ':notes' => $notes,
            ':uid' => $professionalUserId
        ]);
    }

    /**
     * Check if a professional is verified.
     */
    public static function isVerified(int $professionalUserId): bool
    {
        $profile = self::findByUserId($professionalUserId);
        return $profile !== null && $profile['verification_status'] === 'verified';
    }

    /**
     * Record an uploaded verification document.
     */
    public static function addVerificationDocument(
        int $userId,
        string $documentType,
        string $fileName,
        string $filePath,
        int $fileSize,
        string $mimeType
    ): int {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("INSERT INTO professional_verification_documents (
            professional_user_id,
            document_type,
            file_name,
            file_path,
            file_size,
            mime_type,
            status
        ) VALUES (
            :uid,
            :doc_type,
            :file_name,
            :file_path,
            :file_size,
            :mime_type,
            'submitted'
        )");

        $stmt->execute([
            ':uid' => $userId,
            ':doc_type' => $documentType,
            ':file_name' => $fileName,
            ':file_path' => $filePath,
            ':file_size' => $fileSize,
            ':mime_type' => $mimeType
        ]);

        return (int)$pdo->lastInsertId();
    }

    /**
     * Get verification documents for a professional.
     */
    public static function getVerificationDocuments(int $userId): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, document_type, file_name, file_size, mime_type, status, uploaded_at FROM professional_verification_documents WHERE professional_user_id = :uid ORDER BY uploaded_at ASC");
        $stmt->execute([':uid' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
