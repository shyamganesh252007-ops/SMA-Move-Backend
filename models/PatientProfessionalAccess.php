<?php
declare(strict_types=1);

/**
 * SMA-Move — Patient-Specific Healthcare Professional Access Model
 *
 * Implements explicit patient authorization for clinical specialists,
 * preventing arbitrary browsing of patient records by verified practitioners.
 */

namespace SmaMove\Models;

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/AuditLog.php';

use SmaMove\Config\Database;
use SmaMove\Models\AuditLog;
use PDO;

class PatientProfessionalAccess
{
    /**
     * Patient authorizes a healthcare professional for clinical access.
     * Permissions default to least privilege (0) unless explicitly granted.
     */
    public static function authorize(
        int $patientUserId,
        int $professionalUserId,
        string $scope = 'Physical Therapy & Respiratory Monitoring',
        bool $clinicalNotesAccess = false,
        bool $carePlanManageAccess = false
    ): bool {
        $pdo = Database::getConnection();

        $sql = "INSERT INTO patient_professional_access (
            patient_user_id,
            professional_user_id,
            access_status,
            clinical_scope,
            clinical_notes_access,
            care_plan_manage_access,
            authorized_at,
            revoked_at
        ) VALUES (
            :puid,
            :profid,
            'approved',
            :scope,
            :clinical_notes,
            :care_plan_manage,
            NOW(),
            NULL
        ) ON DUPLICATE KEY UPDATE
            access_status = 'approved',
            clinical_scope = VALUES(clinical_scope),
            clinical_notes_access = VALUES(clinical_notes_access),
            care_plan_manage_access = VALUES(care_plan_manage_access),
            authorized_at = NOW(),
            revoked_at = NULL,
            revoked_by_user_id = NULL,
            revocation_reason = NULL";

        $stmt = $pdo->prepare($sql);
        $res = $stmt->execute([
            ':puid' => $patientUserId,
            ':profid' => $professionalUserId,
            ':scope' => $scope,
            ':clinical_notes' => (int)$clinicalNotesAccess,
            ':care_plan_manage' => (int)$carePlanManageAccess
        ]);

        if ($res) {
            AuditLog::record(
                $patientUserId,
                'clinical_access',
                $professionalUserId,
                'authorize_professional',
                "Authorized professional {$professionalUserId} with scope: {$scope}, notes_access: " . ($clinicalNotesAccess ? '1' : '0') . ", care_plan_manage: " . ($carePlanManageAccess ? '1' : '0')
            );
        }

        return $res;
    }

    /**
     * Patient revokes access for a healthcare professional.
     * Immediately clears all active access and permission bits.
     */
    public static function revoke(int $patientUserId, int $professionalUserId, ?string $reason = null): bool
    {
        $pdo = Database::getConnection();

        $sql = "UPDATE patient_professional_access
                SET access_status = 'revoked',
                    revoked_at = NOW(),
                    revoked_by_user_id = :revoked_by,
                    revocation_reason = :reason,
                    clinical_notes_access = 0,
                    care_plan_manage_access = 0
                WHERE patient_user_id = :puid AND professional_user_id = :profid";

        $stmt = $pdo->prepare($sql);
        $res = $stmt->execute([
            ':revoked_by' => $patientUserId,
            ':reason' => $reason,
            ':puid' => $patientUserId,
            ':profid' => $professionalUserId
        ]);

        if ($res) {
            AuditLog::record(
                $patientUserId,
                'clinical_access',
                $professionalUserId,
                'revoke_professional',
                "Revoked clinical access for professional {$professionalUserId}"
            );
        }

        return $res;
    }

    /**
     * Normalize relationship status aliases to canonical states.
     * 'approved' is the only active state; actor details are kept in metadata columns.
     * Rejects unknown/invalid status inputs explicitly rather than silently defaulting.
     * Defaulting to 'pending' is permitted only for documented creation paths where status is optional.
     */
    public static function normalizeStatus(?string $status, bool $allowDefaultPending = false): string
    {
        if ($status === null || trim($status) === '') {
            if ($allowDefaultPending) {
                return 'pending';
            }
            throw new \InvalidArgumentException("Missing relationship access status.");
        }

        $cleaned = strtolower(trim($status));
        return match ($cleaned) {
            'approved', 'active' => 'approved',
            'pending_patient_approval', 'pending' => 'pending',
            'rejected', 'declined' => 'rejected',
            'revoked_by_patient', 'revoked_by_professional', 'revoked' => 'revoked',
            'suspended' => 'suspended',
            'expired' => 'expired',
            default => throw new \InvalidArgumentException("Invalid relationship access status: '{$status}'. Expected one of: pending, approved, rejected, revoked, suspended, expired.")
        };
    }

    /**
     * Verify whether a professional is explicitly authorized for a patient.
     */
    public static function isAuthorized(int $professionalUserId, int $patientUserId): bool
    {
        $pdo = Database::getConnection();

        $sql = "SELECT access_status FROM patient_professional_access
                WHERE professional_user_id = :profid
                  AND patient_user_id = :puid
                  AND access_status = 'approved'
                  AND revoked_at IS NULL
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':profid' => $professionalUserId, ':puid' => $patientUserId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Verify whether a professional is authorized to view sensitive clinical notes/journals.
     */
    public static function hasClinicalNotesAccess(int $professionalUserId, int $patientUserId): bool
    {
        $pdo = Database::getConnection();

        $sql = "SELECT clinical_notes_access FROM patient_professional_access
                WHERE professional_user_id = :profid
                  AND patient_user_id = :puid
                  AND access_status = 'approved'
                  AND revoked_at IS NULL
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':profid' => $professionalUserId, ':puid' => $patientUserId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Verify whether a professional is authorized to manage/prescribe care plan tasks.
     */
    public static function hasCarePlanManageAccess(int $professionalUserId, int $patientUserId): bool
    {
        $pdo = Database::getConnection();

        $sql = "SELECT care_plan_manage_access FROM patient_professional_access
                WHERE professional_user_id = :profid
                  AND patient_user_id = :puid
                  AND access_status = 'approved'
                  AND revoked_at IS NULL
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':profid' => $professionalUserId, ':puid' => $patientUserId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Get authorized patients for a professional.
     */
    public static function getAuthorizedPatientsForProfessional(int $professionalUserId): array
    {
        $pdo = Database::getConnection();

        $sql = "SELECT ppa.id AS access_id, ppa.clinical_scope, ppa.authorized_at,
                       ppa.clinical_notes_access, ppa.care_plan_manage_access,
                       u.id AS patient_user_id, u.full_name AS patient_name, u.email AS patient_email,
                       pp.preferred_language, pp.date_of_birth, pp.emergency_contact_name, pp.emergency_contact_phone
                FROM patient_professional_access ppa
                JOIN users u ON ppa.patient_user_id = u.id
                LEFT JOIN patient_profiles pp ON u.id = pp.user_id
                WHERE ppa.professional_user_id = :profid
                  AND ppa.access_status = 'approved'
                  AND ppa.revoked_at IS NULL
                ORDER BY ppa.authorized_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':profid' => $professionalUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get authorized healthcare professionals for a patient.
     */
    public static function getAuthorizedProfessionalsForPatient(int $patientUserId): array
    {
        $pdo = Database::getConnection();

        $sql = "SELECT ppa.id AS access_id, ppa.clinical_scope, ppa.authorized_at,
                       ppa.clinical_notes_access, ppa.care_plan_manage_access,
                       ppa.movetrack_access, ppa.access_status,
                       (SELECT COALESCE(MAX(c.is_granted), 0)
                        FROM consents c
                        WHERE c.patient_user_id = ppa.patient_user_id
                          AND c.consent_type = 'clinical_sharing'
                          AND c.revoked_at IS NULL) AS clinical_consent_granted,
                       u.id AS professional_user_id, u.full_name AS professional_name, u.email AS professional_email,
                       pr.state_jurisdiction AS council_jurisdiction, pr.registration_number, pr.verification_status,
                       pr.professional_title AS current_designation, pr.institution_name AS hospital_affiliation,
                       pr.specialty AS clinical_specialization
                FROM patient_professional_access ppa
                JOIN users u ON ppa.professional_user_id = u.id
                LEFT JOIN professional_profiles pr ON u.id = pr.user_id
                WHERE ppa.patient_user_id = :puid
                  AND ppa.access_status = 'approved'
                  AND ppa.revoked_at IS NULL
                ORDER BY ppa.authorized_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':puid' => $patientUserId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return array_map(function(array $r): array {
            return [
                'access_id' => (int)($r['access_id'] ?? 0),
                'professional_user_id' => (int)($r['professional_user_id'] ?? 0),
                'professional_name' => $r['professional_name'] ?? 'Healthcare Professional',
                'professional_email' => $r['professional_email'] ?? '',
                'clinical_scope' => (string)($r['clinical_scope'] ?? 'Physical Therapy & Respiratory Monitoring'),
                'council_jurisdiction' => $r['council_jurisdiction'] ?? null,
                'registration_number' => $r['registration_number'] ?? null,
                'verification_status' => (string)($r['verification_status'] ?? 'not_submitted'),
                'current_designation' => $r['current_designation'] ?? null,
                'hospital_affiliation' => $r['hospital_affiliation'] ?? null,
                'clinical_specialization' => $r['clinical_specialization'] ?? null,
                'clinical_notes_access' => (bool)($r['clinical_notes_access'] ?? 0),
                'care_plan_manage_access' => (bool)($r['care_plan_manage_access'] ?? 0),
                'movetrack_access' => (bool)($r['movetrack_access'] ?? 0),
                'clinical_consent_granted' => (bool)($r['clinical_consent_granted'] ?? 0),
                'access_status' => (string)($r['access_status'] ?? 'approved'),
                'authorized_at' => $r['authorized_at'] ?? null
            ];
        }, $rows);
    }

    /**
     * Identity-aware directory search for registered healthcare professionals.
     * Never fabricates verified status, hospital affiliations, or credentials.
     */
    public static function searchProfessionals(string $query): array
    {
        $pdo = Database::getConnection();
        $clean = trim($query);
        $like = '%' . $clean . '%';

        $sql = "SELECT u.id AS professional_user_id, u.full_name,
                       pr.profession_category, pr.specialty, pr.institution_name,
                       pr.registration_number, pr.council_name, pr.state_jurisdiction,
                       pr.verification_status
                FROM users u
                LEFT JOIN professional_profiles pr ON u.id = pr.user_id
                WHERE u.role = 'professional'
                  AND u.account_status = 'active'
                  AND (
                      :q = ''
                      OR u.full_name LIKE :like1
                      OR pr.registration_number LIKE :like2
                      OR pr.hpr_id LIKE :like3
                      OR pr.nmr_id LIKE :like4
                      OR pr.specialty LIKE :like5
                      OR pr.institution_name LIKE :like6
                  )
                ORDER BY (pr.verification_status = 'verified') DESC, u.full_name ASC
                LIMIT 20";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':q' => $clean,
            ':like1' => $like,
            ':like2' => $like,
            ':like3' => $like,
            ':like4' => $like,
            ':like5' => $like,
            ':like6' => $like
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function (array $r): array {
            $status = (string)($r['verification_status'] ?? 'not_submitted');
            return [
                'professional_user_id' => (int)$r['professional_user_id'],
                'full_name' => (string)$r['full_name'],
                'profession_category' => $r['profession_category'] ?? null,
                'specialty' => $r['specialty'] ?? null,
                'institution_name' => $r['institution_name'] ?? null,
                'registration_number' => $r['registration_number'] ?? null,
                'council_name' => $r['council_name'] ?? null,
                'state_jurisdiction' => $r['state_jurisdiction'] ?? null,
                'verification_status' => $status,
                'is_verified' => ($status === 'verified')
            ];
        }, $rows);
    }

    /**
     * Patient sends a connection request to a selected healthcare professional (pending approval).
     * Grants zero clinical access until accepted and explicitly authorized.
     */
    public static function requestConnection(
        int $patientUserId,
        int $professionalUserId,
        string $scope = 'Physical Therapy & Respiratory Monitoring'
    ): bool {
        $pdo = Database::getConnection();

        // Confirm target is an active healthcare professional
        $check = $pdo->prepare("SELECT id FROM users WHERE id = :profid AND role = 'professional' AND account_status = 'active' LIMIT 1");
        $check->execute([':profid' => $professionalUserId]);
        if (!$check->fetchColumn()) {
            throw new \RuntimeException("Selected healthcare professional account was not found.", 404);
        }

        $sql = "INSERT INTO patient_professional_access (
            patient_user_id, professional_user_id, access_status, clinical_scope,
            clinical_notes_access, care_plan_manage_access, authorized_at, revoked_at
        ) VALUES (
            :puid, :profid, 'pending', :scope,
            0, 0, NULL, NULL
        ) ON DUPLICATE KEY UPDATE
            access_status = IF(access_status = 'approved', 'approved', 'pending'),
            clinical_scope = VALUES(clinical_scope),
            revoked_at = NULL,
            revoked_by_user_id = NULL,
            revocation_reason = NULL";

        $stmt = $pdo->prepare($sql);
        $res = $stmt->execute([
            ':puid' => $patientUserId,
            ':profid' => $professionalUserId,
            ':scope' => $scope
        ]);

        if ($res) {
            AuditLog::record(
                $patientUserId,
                'clinical_access',
                $professionalUserId,
                'request_professional_connection',
                "Patient requested connection with professional {$professionalUserId} (scope: {$scope})"
            );
        }

        return $res;
    }

    /**
     * Professional accepts or declines a pending patient connection request.
     */
    public static function respondToRequest(int $professionalUserId, int $patientUserId, string $action): bool
    {
        $pdo = Database::getConnection();
        $cleanAction = strtolower(trim($action));
        if (!in_array($cleanAction, ['accept', 'decline'], true)) {
            throw new \InvalidArgumentException("Invalid action: '{$action}'.");
        }

        if ($cleanAction === 'accept') {
            $sql = "UPDATE patient_professional_access
                    SET access_status = 'approved',
                        authorized_at = NOW(),
                        clinical_notes_access = 0,
                        care_plan_manage_access = 0,
                        revoked_at = NULL,
                        revoked_by_user_id = NULL,
                        revocation_reason = NULL
                    WHERE professional_user_id = :profid
                      AND patient_user_id = :puid
                      AND access_status = 'pending'
                      AND revoked_at IS NULL";
            $stmt = $pdo->prepare($sql);
            $res = $stmt->execute([':profid' => $professionalUserId, ':puid' => $patientUserId]);
        } else {
            $sql = "UPDATE patient_professional_access
                    SET access_status = 'revoked',
                        revoked_at = NOW(),
                        revoked_by_user_id = :profid,
                        revocation_reason = 'Declined by healthcare professional',
                        clinical_notes_access = 0,
                        care_plan_manage_access = 0
                    WHERE professional_user_id = :profid
                      AND patient_user_id = :puid
                      AND access_status = 'pending'
                      AND revoked_at IS NULL";
            $stmt = $pdo->prepare($sql);
            $res = $stmt->execute([':profid' => $professionalUserId, ':puid' => $patientUserId]);
        }

        if (!$res || $stmt->rowCount() === 0) {
            throw new \RuntimeException("Pending patient connection request not found.", 404);
        }

        if ($res) {
            AuditLog::record(
                $professionalUserId,
                'clinical_access',
                $patientUserId,
                $cleanAction === 'accept' ? 'professional_accept_request' : 'professional_decline_request',
                "Professional {$cleanAction}ed connection request from patient {$patientUserId}"
            );
        }

        return $res;
    }

    /**
     * Get pending incoming connection requests for a healthcare professional.
     * Strict minimization: returns ONLY patient name and requested scope; zero clinical data.
     */
    public static function getPendingRequestsForProfessional(int $professionalUserId): array
    {
        $pdo = Database::getConnection();
        $sql = "SELECT ppa.id AS access_id, ppa.patient_user_id, ppa.clinical_scope,
                       ppa.requested_at,
                       u.full_name AS patient_name,
                       (SELECT COALESCE(MAX(c.is_granted), 0)
                        FROM consents c
                        WHERE c.patient_user_id = ppa.patient_user_id
                          AND c.consent_type = 'clinical_sharing') AS clinical_consent_granted
                FROM patient_professional_access ppa
                JOIN users u ON ppa.patient_user_id = u.id
                WHERE ppa.professional_user_id = :profid
                  AND ppa.access_status = 'pending'
                  AND ppa.revoked_at IS NULL
                ORDER BY ppa.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':profid' => $professionalUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get non-clinical connection lifecycle history (pending, approved, declined/revoked)
     * for a healthcare professional.
     */
    public static function getConnectionHistoryForProfessional(int $professionalUserId): array
    {
        $pdo = Database::getConnection();
        $sql = "SELECT ppa.id AS access_id, ppa.patient_user_id, ppa.access_status,
                       ppa.clinical_scope, ppa.requested_at, ppa.authorized_at,
                       ppa.revoked_at, ppa.revocation_reason,
                       u.full_name AS patient_name
                FROM patient_professional_access ppa
                JOIN users u ON ppa.patient_user_id = u.id
                WHERE ppa.professional_user_id = :profid
                ORDER BY ppa.id DESC
                LIMIT 20";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':profid' => $professionalUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get pending outgoing professional requests for a patient.
     */
    public static function getPendingProfessionalsForPatient(int $patientUserId): array
    {
        $pdo = Database::getConnection();
        $sql = "SELECT ppa.id AS access_id, ppa.clinical_scope, ppa.access_status,
                       u.id AS professional_user_id, u.full_name AS professional_name,
                       pr.specialty, pr.institution_name, pr.verification_status
                FROM patient_professional_access ppa
                JOIN users u ON ppa.professional_user_id = u.id
                LEFT JOIN professional_profiles pr ON u.id = pr.user_id
                WHERE ppa.patient_user_id = :puid
                  AND ppa.access_status = 'pending'
                  AND ppa.revoked_at IS NULL
                ORDER BY ppa.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':puid' => $patientUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
