<?php
declare(strict_types=1);

/**
 * SMA-Move — Patient Invitation Data Model
 */

namespace SmaMove\Models;

require_once dirname(__DIR__) . '/config/database.php';

use SmaMove\Config\Database;
use PDO;

class PatientInvitation
{
    /**
     * Check whether a column exists on a table (supports pre/post migration 018 gracefully).
     */
    private static function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        try {
            $stmt = $pdo->prepare(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col LIMIT 1"
            );
            $stmt->execute([':tbl' => $table, ':col' => $column]);
            return (bool)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Silently resolve a caregiver user ID by email or contact number without exposing existence.
     */
    private static function resolveCaregiverRecipientId(PDO $pdo, ?string $contact): ?int
    {
        $clean = trim((string)$contact);
        if ($clean === '') {
            return null;
        }
        try {
            $stmt = $pdo->prepare("
                SELECT u.id
                FROM users u
                LEFT JOIN caregiver_profiles cp ON u.id = cp.user_id
                WHERE u.role = 'caregiver'
                  AND u.account_status = 'active'
                  AND (LOWER(u.email) = LOWER(:c) OR cp.contact_number = :c)
                LIMIT 1
            ");
            $stmt->execute([':c' => $clean]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? (int)$row['id'] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Create a persistent patient caregiver invitation with cryptographic hash protection
     * and duplicate-prevention for identical active contacts.
     */
    public static function create(int $patientUserId, array $data): array
    {
        $pdo = Database::getConnection();
        $contact = isset($data['caregiver_contact']) ? trim((string)$data['caregiver_contact']) : null;

        // Prevent duplicate active invitations for the same contact
        if (!empty($contact)) {
            $dupStmt = $pdo->prepare("SELECT * FROM patient_invitations WHERE patient_user_id = :puid AND LOWER(caregiver_contact) = LOWER(:contact) AND status = 'active' AND expires_at > NOW() ORDER BY created_at DESC LIMIT 1");
            $dupStmt->execute([':puid' => $patientUserId, ':contact' => $contact]);
            $existing = $dupStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                return [
                    'id' => (int)$existing['id'],
                    'patient_user_id' => $patientUserId,
                    'invitation_code' => (string)$existing['invitation_code'],
                    'caregiver_name' => $existing['caregiver_name'] ?? null,
                    'caregiver_contact' => $existing['caregiver_contact'] ?? null,
                    'relationship_type' => (string)($existing['relationship_type'] ?? 'Primary Family Member / Caregiver'),
                    'can_view_care_plan' => (bool)$existing['can_view_care_plan'],
                    'can_receive_summaries' => (bool)$existing['can_receive_summaries'],
                    'can_edit_assistance' => (bool)$existing['can_edit_assistance'],
                    'can_view_health_observations' => (bool)($existing['can_view_health_observations'] ?? false),
                    'can_assist_appointments' => (bool)($existing['can_assist_appointments'] ?? false),
                    'status' => 'active',
                    'expires_at' => $existing['expires_at']
                ];
            }
        }

        // 64-128 bit entropy cryptographically secure random token (formatted for readability)
        $randomHex = strtoupper(bin2hex(random_bytes(8)));
        $code = 'SMA-' . substr($randomHex, 0, 4) . '-' . substr($randomHex, 4, 4) . '-' . substr($randomHex, 8, 4) . '-' . substr($randomHex, 12, 4);
        $codeHash = hash('sha256', $code);

        $ttlDays = (int)($data['expires_in_days'] ?? 7);
        $expiresAt = date('Y-m-d H:i:s', time() + ($ttlDays * 86400));

        // Least-privilege defaults
        $canViewCarePlan = (int)(!empty($data['can_view_care_plan']));
        $canReceiveSummaries = (int)(!empty($data['can_receive_summaries']));
        $canEditAssistance = (int)(!empty($data['can_edit_assistance']));
        $canViewHealthObs = (int)(!empty($data['can_view_health_observations']));
        $canAssistAppts = (int)(!empty($data['can_assist_appointments']));
        $canScheduleTasks = (int)(!empty($data['can_schedule_care_tasks']));

        $hasV2Cols = self::hasColumn($pdo, 'patient_invitations', 'recipient_user_id');
        $hasScheduleCol = self::hasColumn($pdo, 'patient_invitations', 'can_schedule_care_tasks');
        if ($hasV2Cols) {
            $recipientId = self::resolveCaregiverRecipientId($pdo, $contact);
            $schedCol = $hasScheduleCol ? ', can_schedule_care_tasks' : '';
            $schedVal = $hasScheduleCol ? ', :can_schedule' : '';
            $sql = "INSERT INTO patient_invitations (
                patient_user_id, invitation_code, invitation_code_hash, caregiver_name, caregiver_contact,
                recipient_user_id, relationship_type, can_view_care_plan, can_receive_summaries, can_edit_assistance,
                can_view_health_observations, can_assist_appointments{$schedCol}, status, expires_at
            ) VALUES (
                :patient_user_id, :code, :code_hash, :name, :contact,
                :recipient_id, :relation, :can_view, :can_sum, :can_edit,
                :can_health, :can_appts{$schedVal}, 'active', :expires_at
            )";
            $params = [
                ':patient_user_id' => $patientUserId,
                ':code' => $code,
                ':code_hash' => $codeHash,
                ':name' => $data['caregiver_name'] ?? null,
                ':contact' => $contact,
                ':recipient_id' => $recipientId,
                ':relation' => $data['relationship_type'] ?? 'Primary Family Member / Caregiver',
                ':can_view' => $canViewCarePlan,
                ':can_sum' => $canReceiveSummaries,
                ':can_edit' => $canEditAssistance,
                ':can_health' => $canViewHealthObs,
                ':can_appts' => $canAssistAppts,
                ':expires_at' => $expiresAt
            ];
            if ($hasScheduleCol) {
                $params[':can_schedule'] = $canScheduleTasks;
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        } else {
            $sql = "INSERT INTO patient_invitations (
                patient_user_id, invitation_code, invitation_code_hash, caregiver_name, caregiver_contact,
                relationship_type, can_view_care_plan, can_receive_summaries, can_edit_assistance, status, expires_at
            ) VALUES (
                :patient_user_id, :code, :code_hash, :name, :contact,
                :relation, :can_view, :can_sum, :can_edit, 'active', :expires_at
            )";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':patient_user_id' => $patientUserId,
                ':code' => $code,
                ':code_hash' => $codeHash,
                ':name' => $data['caregiver_name'] ?? null,
                ':contact' => $contact,
                ':relation' => $data['relationship_type'] ?? 'Primary Family Member / Caregiver',
                ':can_view' => $canViewCarePlan,
                ':can_sum' => $canReceiveSummaries,
                ':can_edit' => $canEditAssistance,
                ':expires_at' => $expiresAt
            ]);
        }

        $id = (int)$pdo->lastInsertId();

        return [
            'id' => $id,
            'patient_user_id' => $patientUserId,
            'invitation_code' => $code,
            'caregiver_name' => $data['caregiver_name'] ?? null,
            'caregiver_contact' => $contact,
            'relationship_type' => $data['relationship_type'] ?? 'Primary Family Member / Caregiver',
            'can_view_care_plan' => (bool)$canViewCarePlan,
            'can_receive_summaries' => (bool)$canReceiveSummaries,
            'can_edit_assistance' => (bool)$canEditAssistance,
            'can_view_health_observations' => (bool)$canViewHealthObs,
            'can_assist_appointments' => (bool)$canAssistAppts,
            'status' => 'active',
            'expires_at' => $expiresAt
        ];
    }

    /**
     * Find an active, unexpired invitation by plaintext code or SHA-256 hash.
     */
    public static function findByCode(string $code): ?array
    {
        $pdo = Database::getConnection();
        $cleanCode = strtoupper(trim($code));
        $codeHash = hash('sha256', $cleanCode);

        $sql = "SELECT pi.*, u.full_name AS patient_name, u.email AS patient_email
                FROM patient_invitations pi
                JOIN users u ON pi.patient_user_id = u.id
                WHERE (pi.invitation_code_hash = :code_hash OR pi.invitation_code = :clean_code)
                  AND pi.status = 'active'
                  AND pi.expires_at > NOW()
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':code_hash' => $codeHash,
            ':clean_code' => $cleanCode
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Inspect any invitation by code (returns status even if expired, used, or cancelled).
     */
    public static function inspectByCode(string $code): ?array
    {
        $pdo = Database::getConnection();
        $cleanCode = strtoupper(trim($code));
        $codeHash = hash('sha256', $cleanCode);

        $sql = "SELECT pi.*, u.full_name AS patient_name, u.email AS patient_email
                FROM patient_invitations pi
                JOIN users u ON pi.patient_user_id = u.id
                WHERE (pi.invitation_code_hash = :code_hash OR pi.invitation_code = :clean_code)
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':code_hash' => $codeHash,
            ':clean_code' => $cleanCode
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Mark an invitation as accepted.
     */
    public static function markAccepted(int $id, int $caregiverUserId): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "UPDATE patient_invitations
             SET status = 'accepted', accepted_by_user_id = :cuid, accepted_at = NOW()
             WHERE id = :id AND status = 'active'"
        );
        $stmt->execute([
            ':id' => $id,
            ':cuid' => $caregiverUserId
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Mark an invitation as declined by recipient.
     */
    public static function markDeclined(int $id): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE patient_invitations SET status = 'declined', declined_at = NOW() WHERE id = :id");
        return $stmt->execute([':id' => $id]);
    }

    /**
     * Mark an invitation as cancelled by patient.
     */
    public static function markCancelled(int $id, int $patientUserId): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE patient_invitations SET status = 'cancelled' WHERE id = :id AND patient_user_id = :puid");
        return $stmt->execute([':id' => $id, ':puid' => $patientUserId]);
    }

    /**
     * Find invitation by ID.
     */
    public static function findById(int $id): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM patient_invitations WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Get active invitations generated by a patient.
     */
    public static function getActiveInvitations(int $patientUserId): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM patient_invitations WHERE patient_user_id = :puid AND status = 'active' AND expires_at > NOW() ORDER BY created_at DESC");
        $stmt->execute([':puid' => $patientUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get full persistent invitation lifecycle history for a patient
     * (active, accepted, declined, cancelled, or expired).
     */
    public static function getHistoryForPatient(int $patientUserId): array
    {
        $pdo = Database::getConnection();
        $sql = "SELECT *,
                    CASE
                        WHEN status = 'active' AND expires_at <= NOW() THEN 'expired'
                        ELSE status
                    END AS effective_status
                FROM patient_invitations
                WHERE patient_user_id = :puid
                ORDER BY created_at DESC
                LIMIT 50";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':puid' => $patientUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get incoming active invitations addressed to a registered caregiver by user ID, email, or phone.
     * Enforces strict recipient isolation so invitations linked to another caregiver are never exposed.
     */
    public static function getIncomingForCaregiver(int $caregiverUserId, ?string $email, ?string $phone): array
    {
        $pdo = Database::getConnection();
        $hasRecipientCol = self::hasColumn($pdo, 'patient_invitations', 'recipient_user_id');

        $contactConditions = [];
        $params = [
            ':self_puid' => $caregiverUserId
        ];

        $cleanEmail = trim((string)$email);
        if ($cleanEmail !== '') {
            $contactConditions[] = "LOWER(pi.caregiver_contact) = LOWER(:email)";
            $params[':email'] = $cleanEmail;
        }

        $cleanPhone = trim((string)$phone);
        if ($cleanPhone !== '') {
            $contactConditions[] = "pi.caregiver_contact = :phone";
            $params[':phone'] = $cleanPhone;
        }

        if ($hasRecipientCol) {
            $params[':cuid'] = $caregiverUserId;
            if (!empty($contactConditions)) {
                $contactClause = implode(' OR ', $contactConditions);
                $whereClause = "(pi.recipient_user_id = :cuid OR (pi.recipient_user_id IS NULL AND ({$contactClause})))";
            } else {
                $whereClause = "pi.recipient_user_id = :cuid";
            }
        } else {
            if (empty($contactConditions)) {
                return [];
            }
            $whereClause = '(' . implode(' OR ', $contactConditions) . ')';
        }

        $sql = "SELECT DISTINCT pi.*, u.full_name AS patient_name
                FROM patient_invitations pi
                JOIN users u ON pi.patient_user_id = u.id
                WHERE {$whereClause}
                  AND pi.patient_user_id <> :self_puid
                  AND pi.status = 'active'
                  AND pi.expires_at > NOW()
                ORDER BY pi.created_at DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
