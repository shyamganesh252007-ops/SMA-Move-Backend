<?php
declare(strict_types=1);

/**
 * SMA-Move — Caregiver Relationship Data Model
 */

namespace SmaMove\Models;

require_once dirname(__DIR__) . '/config/database.php';

use SmaMove\Config\Database;
use PDO;

class CaregiverRelationship
{
    /**
     * Create or update a caregiver relationship.
     */
    /**
     * Normalize relationship status aliases to canonical states.
     * 'approved' is the only active state; actor details belong in metadata columns.
     * Rejects unknown/invalid status inputs explicitly rather than silently defaulting.
     * Defaulting to 'pending' is permitted only for documented creation paths where status is optional.
     */
    public static function normalizeStatus(?string $status, bool $allowDefaultPending = false): string
    {
        if ($status === null || trim($status) === '') {
            if ($allowDefaultPending) {
                return 'pending';
            }
            throw new \InvalidArgumentException("Missing caregiver relationship access status.");
        }

        $cleaned = strtolower(trim($status));
        return match ($cleaned) {
            'approved', 'active' => 'approved',
            'pending_patient_approval', 'pending' => 'pending',
            'rejected', 'declined' => 'rejected',
            'revoked_by_patient', 'revoked_by_caregiver', 'revoked' => 'revoked',
            'suspended' => 'suspended',
            'expired' => 'expired',
            default => throw new \InvalidArgumentException("Invalid caregiver relationship access status: '{$status}'. Expected one of: pending, approved, rejected, revoked, suspended, expired.")
        };
    }

    public static function createOrUpdate(array $data): int
    {
        $pdo = Database::getConnection();
        $normalizedStatus = self::normalizeStatus($data['access_status'] ?? null, true);
        $isApproved = ($normalizedStatus === 'approved');
        $approvedAt = $isApproved ? date('Y-m-d H:i:s') : null;
        $hasGranular = self::hasColumn($pdo, 'caregiver_relationships', 'can_view_health_observations');
        $hasSchedulePerm = self::hasColumn($pdo, 'caregiver_relationships', 'can_schedule_care_tasks');

        $extraCols = '';
        $extraVals = '';
        $extraUpd = '';
        $params = [
            ':patient_user_id' => $data['patient_user_id'],
            ':caregiver_user_id' => $data['caregiver_user_id'],
            ':requested_by_user_id' => $data['requested_by_user_id'],
            ':relationship_type' => $data['relationship_type'] ?? 'Primary Family Caregiver',
            ':access_status' => $normalizedStatus,
            ':can_view_care_plan' => (int)($data['can_view_care_plan'] ?? 1),
            ':can_receive_summaries' => (int)($data['can_receive_summaries'] ?? 1),
            ':can_edit_assistance' => (int)($data['can_edit_assistance'] ?? 0),
            ':invitation_code' => $data['invitation_code'] ?? null,
            ':invitation_id' => $data['invitation_id'] ?? null,
            ':approved_at' => $approvedAt,
        ];

        if ($hasGranular) {
            $extraCols .= ", can_view_health_observations, can_assist_appointments";
            $extraVals .= ", :can_view_health_observations, :can_assist_appointments";
            $extraUpd .= ", can_view_health_observations = VALUES(can_view_health_observations), can_assist_appointments = VALUES(can_assist_appointments)";
            $params[':can_view_health_observations'] = !empty($data['can_view_health_observations']) ? 1 : 0;
            $params[':can_assist_appointments'] = !empty($data['can_assist_appointments']) ? 1 : 0;
        }
        if ($hasSchedulePerm) {
            $extraCols .= ", can_schedule_care_tasks";
            $extraVals .= ", :can_schedule_care_tasks";
            $extraUpd .= ", can_schedule_care_tasks = VALUES(can_schedule_care_tasks)";
            $params[':can_schedule_care_tasks'] = !empty($data['can_schedule_care_tasks']) ? 1 : 0;
        }

        $sql = "INSERT INTO caregiver_relationships (
            patient_user_id,
            caregiver_user_id,
            requested_by_user_id,
            relationship_type,
            access_status,
            can_view_care_plan,
            can_receive_summaries,
            can_edit_assistance,
            invitation_code,
            invitation_id,
            approved_at,
            requested_at{$extraCols}
        ) VALUES (
            :patient_user_id,
            :caregiver_user_id,
            :requested_by_user_id,
            :relationship_type,
            :access_status,
            :can_view_care_plan,
            :can_receive_summaries,
            :can_edit_assistance,
            :invitation_code,
            :invitation_id,
            :approved_at,
            NOW(){$extraVals}
        ) ON DUPLICATE KEY UPDATE
            requested_by_user_id = VALUES(requested_by_user_id),
            relationship_type = VALUES(relationship_type),
            access_status = VALUES(access_status),
            can_view_care_plan = VALUES(can_view_care_plan),
            can_receive_summaries = VALUES(can_receive_summaries),
            can_edit_assistance = VALUES(can_edit_assistance),
            invitation_id = VALUES(invitation_id),
            approved_at = VALUES(approved_at),
            requested_at = NOW(),
            revoked_at = NULL{$extraUpd}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $lastId = (int)$pdo->lastInsertId();
        if ($lastId > 0) {
            return $lastId;
        }

        // Fetch existing ID if updated
        $existing = self::findByPatientAndCaregiver((int)$data['patient_user_id'], (int)$data['caregiver_user_id']);
        return $existing ? (int)$existing['id'] : 0;
    }

    /**
     * Find relationship by patient and caregiver IDs.
     */
    public static function findByPatientAndCaregiver(int $patientUserId, int $caregiverUserId): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM caregiver_relationships WHERE patient_user_id = :puid AND caregiver_user_id = :cuid LIMIT 1");
        $stmt->execute([':puid' => $patientUserId, ':cuid' => $caregiverUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Find relationship by ID.
     */
    public static function findById(int $id): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM caregiver_relationships WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Get all authorized patients for a specific caregiver.
     */
    public static function getPatientsForCaregiver(int $caregiverUserId, bool $approvedOnly = true): array
    {
        $pdo = Database::getConnection();
        $hasGranular = self::hasColumn($pdo, 'caregiver_relationships', 'can_view_health_observations');
        $hasSchedulePerm = self::hasColumn($pdo, 'caregiver_relationships', 'can_schedule_care_tasks');

        $extraSelect = '';
        if ($hasGranular) {
            $extraSelect .= ', cr.can_view_health_observations, cr.can_assist_appointments';
        }
        if ($hasSchedulePerm) {
            $extraSelect .= ', cr.can_schedule_care_tasks';
        }

        $sql = "SELECT cr.id AS relationship_id, cr.access_status, cr.relationship_type,
                       cr.can_view_care_plan, cr.can_receive_summaries, cr.can_edit_assistance{$extraSelect},
                       cr.approved_at, cr.requested_at, cr.revoked_at,
                       u.id AS patient_user_id, u.full_name AS patient_name, u.email AS patient_email,
                       pp.preferred_language, pp.emergency_contact_name, pp.emergency_contact_phone
                FROM caregiver_relationships cr
                JOIN users u ON cr.patient_user_id = u.id
                LEFT JOIN patient_profiles pp ON u.id = pp.user_id
                WHERE cr.caregiver_user_id = :cuid";

        if ($approvedOnly) {
            $sql .= " AND cr.access_status = 'approved'";
        }
 
        $sql .= " ORDER BY cr.updated_at DESC";
 
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':cuid' => $caregiverUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get all connected caregivers for a specific patient.
     */
    public static function getCaregiversForPatient(int $patientUserId): array
    {
        $pdo = Database::getConnection();
        $hasGranular = self::hasColumn($pdo, 'caregiver_relationships', 'can_view_health_observations');
        $hasSchedulePerm = self::hasColumn($pdo, 'caregiver_relationships', 'can_schedule_care_tasks');

        $extraSelect = '';
        if ($hasGranular) {
            $extraSelect .= ', cr.can_view_health_observations, cr.can_assist_appointments';
        }
        if ($hasSchedulePerm) {
            $extraSelect .= ', cr.can_schedule_care_tasks';
        }

        $sql = "SELECT cr.id, cr.id AS relationship_id, cr.patient_user_id, cr.access_status, cr.relationship_type,
                       cr.can_view_care_plan, cr.can_receive_summaries, cr.can_edit_assistance{$extraSelect},
                       cr.requested_at, cr.approved_at, cr.revoked_at,
                       u.id AS caregiver_user_id, u.full_name AS caregiver_name, u.email AS caregiver_email,
                       cp.contact_number, cp.relationship_description
                FROM caregiver_relationships cr
                JOIN users u ON cr.caregiver_user_id = u.id
                LEFT JOIN caregiver_profiles cp ON u.id = cp.user_id
                WHERE cr.patient_user_id = :puid
                ORDER BY cr.updated_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':puid' => $patientUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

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
     * Approve caregiver access request.
     */
    public static function approve(int $relationshipId, int $patientUserId, array $permissions = []): bool
    {
        $pdo = Database::getConnection();
        $hasGranular = self::hasColumn($pdo, 'caregiver_relationships', 'can_view_health_observations');
        $hasSchedulePerm = self::hasColumn($pdo, 'caregiver_relationships', 'can_schedule_care_tasks');

        if ($hasGranular) {
            $scheduleClause = $hasSchedulePerm ? ",\n                        can_schedule_care_tasks = :can_schedule" : "";
            $sql = "UPDATE caregiver_relationships SET
                        access_status = 'approved',
                        approved_at = NOW(),
                        revoked_at = NULL,
                        revoked_by_user_id = NULL,
                        revocation_reason = NULL,
                        can_view_care_plan = :can_view,
                        can_receive_summaries = :can_sum,
                        can_edit_assistance = :can_edit,
                        can_view_health_observations = :can_health,
                        can_assist_appointments = :can_appts{$scheduleClause}
                    WHERE id = :id AND patient_user_id = :puid";

            $params = [
                ':can_view' => isset($permissions['can_view_care_plan']) ? (int)$permissions['can_view_care_plan'] : 1,
                ':can_sum' => isset($permissions['can_receive_summaries']) ? (int)$permissions['can_receive_summaries'] : 1,
                ':can_edit' => isset($permissions['can_edit_assistance']) ? (int)$permissions['can_edit_assistance'] : 0,
                ':can_health' => !empty($permissions['can_view_health_observations']) ? 1 : 0,
                ':can_appts' => !empty($permissions['can_assist_appointments']) ? 1 : 0,
                ':id' => $relationshipId,
                ':puid' => $patientUserId
            ];
            if ($hasSchedulePerm) {
                $params[':can_schedule'] = !empty($permissions['can_schedule_care_tasks']) ? 1 : 0;
            }
            $stmt = $pdo->prepare($sql);
            return $stmt->execute($params);
        }

        $sql = "UPDATE caregiver_relationships SET
                    access_status = 'approved',
                    approved_at = NOW(),
                    revoked_at = NULL,
                    revoked_by_user_id = NULL,
                    revocation_reason = NULL,
                    can_view_care_plan = :can_view,
                    can_receive_summaries = :can_sum,
                    can_edit_assistance = :can_edit
                WHERE id = :id AND patient_user_id = :puid";

        $stmt = $pdo->prepare($sql);
        return $stmt->execute([
            ':can_view' => isset($permissions['can_view_care_plan']) ? (int)$permissions['can_view_care_plan'] : 1,
            ':can_sum' => isset($permissions['can_receive_summaries']) ? (int)$permissions['can_receive_summaries'] : 1,
            ':can_edit' => isset($permissions['can_edit_assistance']) ? (int)$permissions['can_edit_assistance'] : 0,
            ':id' => $relationshipId,
            ':puid' => $patientUserId
        ]);
    }

    /**
     * Patient updates granular permissions on an approved caregiver relationship.
     */
    public static function updatePermissions(int $relationshipId, int $patientUserId, array $permissions): bool
    {
        $pdo = Database::getConnection();
        $hasGranular = self::hasColumn($pdo, 'caregiver_relationships', 'can_view_health_observations');
        $hasSchedulePerm = self::hasColumn($pdo, 'caregiver_relationships', 'can_schedule_care_tasks');
        $sets = [];
        $params = [':id' => $relationshipId, ':puid' => $patientUserId];

        if (array_key_exists('can_view_care_plan', $permissions)) {
            $sets[] = 'can_view_care_plan = :can_view';
            $params[':can_view'] = !empty($permissions['can_view_care_plan']) ? 1 : 0;
        }
        if (array_key_exists('can_receive_summaries', $permissions)) {
            $sets[] = 'can_receive_summaries = :can_sum';
            $params[':can_sum'] = !empty($permissions['can_receive_summaries']) ? 1 : 0;
        }
        if (array_key_exists('can_edit_assistance', $permissions)) {
            $sets[] = 'can_edit_assistance = :can_edit';
            $params[':can_edit'] = !empty($permissions['can_edit_assistance']) ? 1 : 0;
        }
        if ($hasGranular && array_key_exists('can_view_health_observations', $permissions)) {
            $sets[] = 'can_view_health_observations = :can_health';
            $params[':can_health'] = !empty($permissions['can_view_health_observations']) ? 1 : 0;
        }
        if ($hasGranular && array_key_exists('can_assist_appointments', $permissions)) {
            $sets[] = 'can_assist_appointments = :can_appts';
            $params[':can_appts'] = !empty($permissions['can_assist_appointments']) ? 1 : 0;
        }
        if ($hasSchedulePerm && array_key_exists('can_schedule_care_tasks', $permissions)) {
            $sets[] = 'can_schedule_care_tasks = :can_schedule';
            $params[':can_schedule'] = !empty($permissions['can_schedule_care_tasks']) ? 1 : 0;
        }
        if (empty($sets)) {
            return false;
        }

        $sql = "UPDATE caregiver_relationships SET " . implode(', ', $sets) .
               " WHERE id = :id AND patient_user_id = :puid AND access_status = 'approved'";
        $stmt = $pdo->prepare($sql);
        return $stmt->execute($params) && $stmt->rowCount() > 0;
    }

    /**
     * Reject caregiver access request.
     */
    public static function reject(int $relationshipId, int $patientUserId): bool
    {
        $pdo = Database::getConnection();
        $sql = "UPDATE caregiver_relationships SET access_status = 'rejected', approved_at = NULL WHERE id = :id AND patient_user_id = :puid";
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([':id' => $relationshipId, ':puid' => $patientUserId]);
    }

    /**
     * Revoke caregiver access (either party can initiate).
     * Records revoking actor and optional reason.
     */
    public static function revoke(int $relationshipId, int $userId, ?string $reason = null): bool
    {
        $pdo = Database::getConnection();
        $sql = "UPDATE caregiver_relationships 
                SET access_status = 'revoked', 
                    revoked_at = NOW(),
                    revoked_by_user_id = :revoked_by,
                    revocation_reason = :reason
                WHERE id = :id AND (patient_user_id = :puid OR caregiver_user_id = :cuid)";
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([
            ':id' => $relationshipId,
            ':revoked_by' => $userId,
            ':reason' => $reason,
            ':puid' => $userId,
            ':cuid' => $userId
        ]);
    }
}
