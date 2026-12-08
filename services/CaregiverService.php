<?php
declare(strict_types=1);

/**
 * SMA-Move — Caregiver Access & CareCircle Service
 *
 * Implements patient invitation, caregiver access requests, explicit patient approvals,
 * permission management, and revocation workflows.
 */

namespace SmaMove\Services;

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/middleware/rate_limiter.php';
require_once dirname(__DIR__) . '/models/CaregiverRelationship.php';
require_once dirname(__DIR__) . '/models/PatientInvitation.php';
require_once dirname(__DIR__) . '/models/CaregiverProfile.php';
require_once dirname(__DIR__) . '/models/PatientProfile.php';
require_once dirname(__DIR__) . '/models/Consent.php';
require_once dirname(__DIR__) . '/models/User.php';
require_once dirname(__DIR__) . '/models/AuditLog.php';
require_once dirname(__DIR__) . '/models/PatientProfessionalAccess.php';

use SmaMove\Config\Database;
use SmaMove\Middleware\RateLimiter;
use SmaMove\Models\CaregiverRelationship;
use SmaMove\Models\PatientInvitation;
use SmaMove\Models\CaregiverProfile;
use SmaMove\Models\PatientProfile;
use SmaMove\Models\Consent;
use SmaMove\Models\User;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Models\AuditLog;
use RuntimeException;
use Exception;

class CaregiverService
{
    /**
     * Patient creates a caregiver invitation with code (rate-limited per patient).
     */
    public static function createInvitation(int $patientUserId, array $data): array
    {
        $rateKey = 'patient_' . $patientUserId . '_' . RateLimiter::getClientIp();
        if (RateLimiter::isExceeded($rateKey, 'create_invitation', 10, 3600)) {
            throw new RuntimeException("Too many invitation requests. Please wait before sending another invitation.", 429);
        }
        RateLimiter::hit($rateKey, 'create_invitation', 3600);

        return PatientInvitation::create($patientUserId, $data);
    }

    /**
     * Caregiver validates an invitation code and previews patient identity & permissions.
     */
    public static function validateInvitation(int $caregiverUserId, string $invitationCode): array
    {
        $code = strtoupper(trim($invitationCode));
        if ($code === '') {
            throw new RuntimeException("Invitation code is required.", 422);
        }

        $invitation = PatientInvitation::findByCode($code);

        if ($invitation === null) {
            $existing = PatientInvitation::inspectByCode($code);
            if ($existing !== null) {
                $status = $existing['status'];
                if ($status === 'accepted') {
                    throw new RuntimeException("This invitation code has already been used.", 409);
                } elseif ($status === 'expired' || strtotime($existing['expires_at']) <= time()) {
                    throw new RuntimeException("This invitation code has expired. Please ask the patient to send a new invitation.", 410);
                } elseif ($status === 'cancelled' || $status === 'declined') {
                    throw new RuntimeException("This invitation has been cancelled or declined.", 410);
                }
            }
            throw new RuntimeException("Invalid invitation code. Please check and try again.", 404);
        }

        $patientUserId = (int)$invitation['patient_user_id'];
        if ($caregiverUserId === $patientUserId) {
            throw new RuntimeException("You cannot link to your own patient account as a caregiver.", 422);
        }

        // Check if an existing relationship already exists
        $existingRel = CaregiverRelationship::findByPatientAndCaregiver($patientUserId, $caregiverUserId);
        if ($existingRel) {
            $relStatus = $existingRel['access_status'] ?? 'pending';
            if ($relStatus === 'approved') {
                return [
                    'invitation_id' => (int)$invitation['id'],
                    'invitation_code' => $invitation['invitation_code'],
                    'patient_user_id' => $patientUserId,
                    'patient_name' => $invitation['patient_name'],
                    'relationship_type' => $existingRel['relationship_type'],
                    'can_view_care_plan' => (bool)$existingRel['can_view_care_plan'],
                    'can_receive_summaries' => (bool)$existingRel['can_receive_summaries'],
                    'can_edit_assistance' => (bool)$existingRel['can_edit_assistance'],
                    'expires_at' => $invitation['expires_at'],
                    'status' => 'already_linked',
                    'access_status' => 'approved',
                    'notice' => 'You are already an authorized caregiver for this patient.'
                ];
            } elseif ($relStatus === 'pending') {
                return [
                    'invitation_id' => (int)$invitation['id'],
                    'invitation_code' => $invitation['invitation_code'],
                    'patient_user_id' => $patientUserId,
                    'patient_name' => $invitation['patient_name'],
                    'relationship_type' => $existingRel['relationship_type'],
                    'can_view_care_plan' => (bool)$existingRel['can_view_care_plan'],
                    'can_receive_summaries' => (bool)$existingRel['can_receive_summaries'],
                    'can_edit_assistance' => (bool)$existingRel['can_edit_assistance'],
                    'expires_at' => $invitation['expires_at'],
                    'status' => 'already_pending',
                    'access_status' => 'pending',
                    'notice' => 'Your access request has already been submitted and is awaiting patient authorization.'
                ];
            }
        }

        return [
            'invitation_id' => (int)$invitation['id'],
            'invitation_code' => $invitation['invitation_code'],
            'patient_user_id' => $patientUserId,
            'patient_name' => $invitation['patient_name'],
            'relationship_type' => $invitation['relationship_type'],
            'can_view_care_plan' => (bool)$invitation['can_view_care_plan'],
            'can_receive_summaries' => (bool)$invitation['can_receive_summaries'],
            'can_edit_assistance' => (bool)$invitation['can_edit_assistance'],
            'can_view_health_observations' => (bool)($invitation['can_view_health_observations'] ?? false),
            'can_assist_appointments' => (bool)($invitation['can_assist_appointments'] ?? false),
            'can_schedule_care_tasks' => (bool)($invitation['can_schedule_care_tasks'] ?? false),
            'expires_at' => $invitation['expires_at'],
            'status' => 'valid'
        ];
    }

    /**
     * Caregiver accepts a patient-generated invitation code (Workflow B).
     * Connects and immediately approves the relationship because patient granted permissions when inviting.
     */
    public static function acceptInvitation(int $caregiverUserId, string $invitationCode): array
    {
        $validation = self::validateInvitation($caregiverUserId, $invitationCode);
        $patientUserId = (int)$validation['patient_user_id'];
        $invitationId = (int)$validation['invitation_id'];

        $pdo = Database::getConnection();
        try {
            $pdo->beginTransaction();

            $relationshipId = CaregiverRelationship::createOrUpdate([
                'patient_user_id' => $patientUserId,
                'caregiver_user_id' => $caregiverUserId,
                'requested_by_user_id' => $patientUserId,
                'relationship_type' => $validation['relationship_type'],
                'access_status' => 'approved',
                'can_view_care_plan' => $validation['can_view_care_plan'],
                'can_receive_summaries' => $validation['can_receive_summaries'],
                'can_edit_assistance' => $validation['can_edit_assistance'],
                'can_view_health_observations' => $validation['can_view_health_observations'],
                'can_assist_appointments' => $validation['can_assist_appointments'],
                'can_schedule_care_tasks' => $validation['can_schedule_care_tasks'],
                'invitation_code' => $validation['invitation_code'],
                'invitation_id' => $invitationId,
            ]);

            PatientInvitation::markAccepted($invitationId, $caregiverUserId);

            AuditLog::recordMandatory(
                $caregiverUserId,
                'caregiver_relationship',
                $relationshipId,
                'accept_caregiver_invitation',
                json_encode([
                    'patient_user_id' => $patientUserId,
                    'invitation_id' => $invitationId,
                    'permissions' => [
                        'can_view_care_plan' => $validation['can_view_care_plan'],
                        'can_receive_summaries' => $validation['can_receive_summaries'],
                        'can_edit_assistance' => $validation['can_edit_assistance'],
                    ]
                ]),
                RateLimiter::getClientIp(),
                $pdo
            );

            $pdo->commit();

            return [
                'id' => $relationshipId,
                'relationship_id' => $relationshipId,
                'patient_user_id' => $patientUserId,
                'patient_id' => $patientUserId,
                'caregiver_user_id' => $caregiverUserId,
                'patient_name' => $validation['patient_name'],
                'relationship_type' => $validation['relationship_type'],
                'access_status' => 'approved',
                'can_view_care_plan' => $validation['can_view_care_plan'],
                'can_receive_summaries' => $validation['can_receive_summaries'],
                'can_edit_assistance' => $validation['can_edit_assistance'],
                'can_view_health_observations' => (bool)($validation['can_view_health_observations'] ?? false),
                'can_assist_appointments' => (bool)($validation['can_assist_appointments'] ?? false),
                'notice' => 'Caregiver connection established successfully.'
            ];
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Caregiver declines a patient invitation.
     */
    public static function declineInvitation(int $caregiverUserId, string $invitationCode): array
    {
        $code = strtoupper(trim($invitationCode));
        $invitation = PatientInvitation::findByCode($code);
        if ($invitation === null) {
            throw new RuntimeException("Invalid, expired, or already used invitation code.", 404);
        }

        $invitationId = (int)$invitation['id'];
        PatientInvitation::markDeclined($invitationId);

        AuditLog::recordMandatory(
            $caregiverUserId,
            'patient_invitations',
            $invitationId,
            'decline_caregiver_invitation',
            json_encode([
                'patient_user_id' => (int)$invitation['patient_user_id'],
                'caregiver_user_id' => $caregiverUserId
            ]),
            RateLimiter::getClientIp()
        );

        return [
            'invitation_id' => $invitationId,
            'status' => 'declined',
            'notice' => 'Invitation declined.'
        ];
    }

    /**
     * Patient cancels an active invitation.
     */
    public static function cancelInvitation(int $patientUserId, int $invitationId): bool
    {
        $invitation = PatientInvitation::findById($invitationId);
        if (!$invitation || (int)$invitation['patient_user_id'] !== $patientUserId) {
            throw new RuntimeException("Invitation record not found.", 404);
        }

        $success = PatientInvitation::markCancelled($invitationId, $patientUserId);
        if ($success) {
            AuditLog::recordMandatory(
                $patientUserId,
                'patient_invitations',
                $invitationId,
                'cancel_caregiver_invitation',
                null,
                RateLimiter::getClientIp()
            );
        }
        return $success;
    }

    /**
     * Caregiver requests access to a patient using an invitation code (Workflow C).
     */
    public static function requestAccessByCode(
        int $caregiverUserId,
        string $invitationCode,
        string $relationshipType = 'Primary Family Caregiver'
    ): array {
        $invitation = PatientInvitation::findByCode($invitationCode);

        if ($invitation === null) {
            throw new RuntimeException("Invalid, expired, or already used invitation code.", 404);
        }

        $patientUserId = (int)$invitation['patient_user_id'];

        if (!empty($invitation['recipient_user_id']) && (int)$invitation['recipient_user_id'] !== $caregiverUserId) {
            throw new RuntimeException("This invitation is assigned to a different caregiver account.", 403);
        }

        if ($caregiverUserId === $patientUserId) {
            throw new RuntimeException("You cannot link to your own patient account as a caregiver.", 422);
        }

        // Check if an existing approved or pending relationship already exists
        $existing = CaregiverRelationship::findByPatientAndCaregiver($patientUserId, $caregiverUserId);
        if ($existing && $existing['access_status'] === 'approved') {
            throw new RuntimeException("You are already an authorized caregiver for this patient.", 409);
        }
        if ($existing && $existing['access_status'] === 'pending') {
            throw new RuntimeException("An access request is already pending patient approval.", 409);
        }

        $pdo = Database::getConnection();

        try {
            $pdo->beginTransaction();

            $relationshipId = CaregiverRelationship::createOrUpdate([
                'patient_user_id' => $patientUserId,
                'caregiver_user_id' => $caregiverUserId,
                'requested_by_user_id' => $caregiverUserId,
                'relationship_type' => !empty($relationshipType) ? $relationshipType : $invitation['relationship_type'],
                'access_status' => 'pending',
                'can_view_care_plan' => $invitation['can_view_care_plan'],
                'can_receive_summaries' => $invitation['can_receive_summaries'],
                'can_edit_assistance' => $invitation['can_edit_assistance'],
                'can_view_health_observations' => $invitation['can_view_health_observations'] ?? 0,
                'can_assist_appointments' => $invitation['can_assist_appointments'] ?? 0,
                'can_schedule_care_tasks' => $invitation['can_schedule_care_tasks'] ?? 0,
                'invitation_code' => $invitationCode,
                'invitation_id' => (int)$invitation['id'],
            ]);

            // Mark invitation as accepted atomically
            $accepted = PatientInvitation::markAccepted((int)$invitation['id'], $caregiverUserId);
            if (!$accepted) {
                throw new RuntimeException("Invitation is no longer active or was already accepted.", 409);
            }

            $pdo->commit();

            return [
                'relationship_id' => $relationshipId,
                'patient_name' => $invitation['patient_name'],
                'relationship_type' => $relationshipType,
                'access_status' => 'pending',
                'notice' => 'Access request submitted. Awaiting patient authorization.'
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Get list of authorized patients for caregiver with strict privacy masking.
     * Protected patient data (emergency contacts, email, permissions) is returned ONLY
     * when access_status is 'approved' and active consent is in place.
     */
    public static function getCaregiverPatients(int $caregiverUserId, bool $approvedOnly = false): array
    {
        $rows = CaregiverRelationship::getPatientsForCaregiver($caregiverUserId, $approvedOnly);
        $sanitized = [];

        foreach ($rows as $row) {
            $status = $row['access_status'] ?? 'pending';
            $isActive = ($status === 'approved');

            if ($isActive) {
                // Active relationship: verify patient caregiver consent
                $canShare = Consent::isGranted((int)$row['patient_user_id'], Consent::TYPE_CAREGIVER);

                $sanitized[] = [
                    'relationship_id' => (int)$row['relationship_id'],
                    'access_status' => 'approved',
                    'relationship_type' => $row['relationship_type'],
                    'can_view_care_plan' => $canShare && !empty($row['can_view_care_plan']),
                    'can_receive_summaries' => $canShare && !empty($row['can_receive_summaries']),
                    'can_edit_assistance' => $canShare && !empty($row['can_edit_assistance']),
                    'can_view_health_observations' => $canShare && !empty($row['can_view_health_observations']),
                    'can_assist_appointments' => $canShare && !empty($row['can_assist_appointments']),
                    'can_schedule_care_tasks' => $canShare && !empty($row['can_schedule_care_tasks']),
                    'patient_user_id' => (int)$row['patient_user_id'],
                    'patient_name' => $row['patient_name'],
                    'patient_email' => $canShare ? $row['patient_email'] : null,
                    'preferred_language' => $canShare ? $row['preferred_language'] : null,
                    'emergency_contact_name' => $canShare ? $row['emergency_contact_name'] : null,
                    'emergency_contact_phone' => $canShare ? $row['emergency_contact_phone'] : null,
                    'approved_at' => $row['approved_at'],
                    'requested_at' => $row['requested_at']
                ];
            } else {
                // Pending, Revoked, Expired, Suspended:
                // STRICT MINIMIZATION: Return ONLY minimum relationship metadata necessary for UI lifecycle display.
                // Absolutely NO emergency contacts, email, clinical permissions, or phone numbers.
                $sanitized[] = [
                    'relationship_id' => (int)$row['relationship_id'],
                    'access_status' => $status,
                    'relationship_type' => $row['relationship_type'],
                    'can_view_care_plan' => false,
                    'can_receive_summaries' => false,
                    'can_edit_assistance' => false,
                    'can_view_health_observations' => false,
                    'can_assist_appointments' => false,
                    'can_schedule_care_tasks' => false,
                    'patient_user_id' => (int)$row['patient_user_id'],
                    'patient_name' => $row['patient_name'],
                    'patient_email' => null,
                    'preferred_language' => null,
                    'emergency_contact_name' => null,
                    'emergency_contact_phone' => null,
                    'approved_at' => $row['approved_at'],
                    'requested_at' => $row['requested_at'],
                    'revoked_at' => $row['revoked_at'] ?? null
                ];
            }
        }

        return $sanitized;
    }

    /**
     * Get list of connected caregivers for patient, categorizing active connections,
     * pending approval requests, and active unaccepted invitations.
     */
    public static function getPatientCaregivers(int $patientUserId): array
    {
        try {
            $allCaregivers = CaregiverRelationship::getCaregiversForPatient($patientUserId);
        } catch (\Throwable $e) {
            error_log("[CaregiverService getPatientCaregivers] Caregivers query error: " . $e->getMessage());
            $allCaregivers = [];
        }

        try {
            $rawInvitations = PatientInvitation::getActiveInvitations($patientUserId);
        } catch (\Throwable $e) {
            error_log("[CaregiverService getPatientCaregivers] Invitations query error: " . $e->getMessage());
            $rawInvitations = [];
        }

        $normalizeRelationship = function(array $c) use ($patientUserId): array {
            $id = (int)($c['relationship_id'] ?? $c['id'] ?? 0);
            return [
                'id' => $id,
                'relationship_id' => $id,
                'patient_user_id' => (int)($c['patient_user_id'] ?? $patientUserId),
                'caregiver_user_id' => (int)($c['caregiver_user_id'] ?? 0),
                'access_status' => (string)($c['access_status'] ?? 'pending'),
                'relationship_type' => (string)($c['relationship_type'] ?? 'Primary Family Member / Caregiver'),
                'can_view_care_plan' => (bool)($c['can_view_care_plan'] ?? 1),
                'can_receive_summaries' => (bool)($c['can_receive_summaries'] ?? 1),
                'can_edit_assistance' => (bool)($c['can_edit_assistance'] ?? 0),
                'can_view_health_observations' => (bool)($c['can_view_health_observations'] ?? 0),
                'can_assist_appointments' => (bool)($c['can_assist_appointments'] ?? 0),
                'can_schedule_care_tasks' => (bool)($c['can_schedule_care_tasks'] ?? 0),
                'caregiver_name' => $c['caregiver_name'] ?? null,
                'caregiver_email' => $c['caregiver_email'] ?? null,
                'contact_number' => $c['contact_number'] ?? null,
                'patient_name' => $c['patient_name'] ?? null,
                'patient_email' => $c['patient_email'] ?? null,
                'requested_at' => $c['requested_at'] ?? null,
                'approved_at' => $c['approved_at'] ?? null,
                'revoked_at' => $c['revoked_at'] ?? null,
                'created_at' => $c['created_at'] ?? null,
                'notice' => $c['notice'] ?? null
            ];
        };

        $connectedCaregivers = array_values(array_map(
            $normalizeRelationship,
            array_filter($allCaregivers, fn($c) => $c['access_status'] === 'approved')
        ));

        $pendingRequests = array_values(array_map(
            $normalizeRelationship,
            array_filter($allCaregivers, fn($c) => $c['access_status'] === 'pending')
        ));

        $activeInvitations = array_values(array_map(function(array $inv) use ($patientUserId): array {
            return [
                'id' => (int)($inv['id'] ?? 0),
                'patient_user_id' => (int)($inv['patient_user_id'] ?? $patientUserId),
                'invitation_code' => (string)($inv['invitation_code'] ?? ''),
                'caregiver_name' => $inv['caregiver_name'] ?? null,
                'caregiver_contact' => $inv['caregiver_contact'] ?? null,
                'relationship_type' => (string)($inv['relationship_type'] ?? 'Primary Family Member / Caregiver'),
                'can_view_care_plan' => (bool)($inv['can_view_care_plan'] ?? 1),
                'can_receive_summaries' => (bool)($inv['can_receive_summaries'] ?? 1),
                'can_edit_assistance' => (bool)($inv['can_edit_assistance'] ?? 0),
                'status' => (string)($inv['status'] ?? 'active'),
                'expires_at' => $inv['expires_at'] ?? null
            ];
        }, $rawInvitations));

        try {
            $rawHistory = PatientInvitation::getHistoryForPatient($patientUserId);
        } catch (\Throwable $e) {
            error_log("[CaregiverService getPatientCaregivers] History query error: " . $e->getMessage());
            $rawHistory = [];
        }

        $invitationHistory = array_values(array_map(function(array $inv) use ($patientUserId): array {
            return [
                'id' => (int)($inv['id'] ?? 0),
                'patient_user_id' => (int)($inv['patient_user_id'] ?? $patientUserId),
                'invitation_code' => (string)($inv['invitation_code'] ?? ''),
                'caregiver_name' => $inv['caregiver_name'] ?? null,
                'caregiver_contact' => $inv['caregiver_contact'] ?? null,
                'relationship_type' => (string)($inv['relationship_type'] ?? 'Primary Family Member / Caregiver'),
                'can_view_care_plan' => (bool)($inv['can_view_care_plan'] ?? 0),
                'can_receive_summaries' => (bool)($inv['can_receive_summaries'] ?? 0),
                'can_edit_assistance' => (bool)($inv['can_edit_assistance'] ?? 0),
                'status' => (string)($inv['effective_status'] ?? $inv['status'] ?? 'active'),
                'expires_at' => $inv['expires_at'] ?? null
            ];
        }, $rawHistory));

        try {
            $connectedProfessionals = PatientProfessionalAccess::getAuthorizedProfessionalsForPatient($patientUserId);
        } catch (\Throwable $e) {
            error_log("[CaregiverService getPatientCaregivers] Professionals lookup: " . $e->getMessage());
            $connectedProfessionals = [];
        }

        try {
            $pendingProfessionals = PatientProfessionalAccess::getPendingProfessionalsForPatient($patientUserId);
        } catch (\Throwable $e) {
            error_log("[CaregiverService getPatientCaregivers] Pending professionals lookup: " . $e->getMessage());
            $pendingProfessionals = [];
        }

        return [
            'connected_caregivers' => $connectedCaregivers,
            'pending_requests' => $pendingRequests,
            'active_invitations' => $activeInvitations,
            'invitation_history' => $invitationHistory,
            'connected_professionals' => $connectedProfessionals,
            'pending_professionals' => $pendingProfessionals
        ];
    }

    /**
     * Get incoming active invitations addressed to the authenticated caregiver.
     */
    public static function getIncomingInvitationsForCaregiver(int $caregiverUserId): array
    {
        $user = User::findById($caregiverUserId);
        $caregiverProfile = CaregiverProfile::findByUserId($caregiverUserId);
        $email = isset($user['email']) ? trim((string)$user['email']) : null;
        $phone = isset($caregiverProfile['contact_number']) ? trim((string)$caregiverProfile['contact_number']) : null;
        $rows = PatientInvitation::getIncomingForCaregiver($caregiverUserId, $email, $phone);

        $seenIds = [];
        $result = [];
        foreach ($rows as $inv) {
            $invId = (int)($inv['id'] ?? 0);
            if ($invId <= 0 || isset($seenIds[$invId])) {
                continue;
            }
            $seenIds[$invId] = true;
            $result[] = [
                'invitation_id' => $invId,
                'invitation_code' => (string)($inv['invitation_code'] ?? ''),
                'patient_user_id' => (int)($inv['patient_user_id'] ?? 0),
                'patient_name' => (string)($inv['patient_name'] ?? 'Patient'),
                'relationship_type' => (string)($inv['relationship_type'] ?? 'Family Caregiver'),
                'can_view_care_plan' => (bool)($inv['can_view_care_plan'] ?? 0),
                'can_receive_summaries' => (bool)($inv['can_receive_summaries'] ?? 0),
                'can_edit_assistance' => (bool)($inv['can_edit_assistance'] ?? 0),
                'can_view_health_observations' => (bool)($inv['can_view_health_observations'] ?? 0),
                'can_assist_appointments' => (bool)($inv['can_assist_appointments'] ?? 0),
                'expires_at' => (string)($inv['expires_at'] ?? ''),
                'status' => 'active'
            ];
        }

        return $result;
    }

    /**
     * Patient approves a pending caregiver request and sets permissions.
     */
    public static function approveRequest(int $patientUserId, int $relationshipId, array $permissions): array
    {
        $rel = CaregiverRelationship::findById($relationshipId);

        if (!$rel || (int)$rel['patient_user_id'] !== $patientUserId) {
            throw new RuntimeException("Relationship request not found.", 404);
        }

        if ((int)$rel['caregiver_user_id'] === $patientUserId) {
            throw new RuntimeException("Caregivers cannot approve their own requests on behalf of patients.", 403);
        }

        $pdo = Database::getConnection();
        try {
            $pdo->beginTransaction();

            $success = CaregiverRelationship::approve($relationshipId, $patientUserId, $permissions);

            if (!$success) {
                throw new RuntimeException("Unable to approve caregiver request.", 500);
            }

            AuditLog::recordMandatory(
                $patientUserId,
                'caregiver_relationship',
                $relationshipId,
                'approve_caregiver_access',
                json_encode([
                    'caregiver_user_id' => (int)$rel['caregiver_user_id'],
                    'permissions' => $permissions
                ]),
                RateLimiter::getClientIp(),
                $pdo
            );

            $pdo->commit();

            return CaregiverRelationship::findById($relationshipId) ?: [];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Patient rejects a pending caregiver request.
     */
    public static function rejectRequest(int $patientUserId, int $relationshipId): bool
    {
        $rel = CaregiverRelationship::findById($relationshipId);

        if (!$rel || (int)$rel['patient_user_id'] !== $patientUserId) {
            throw new RuntimeException("Relationship request not found.", 404);
        }

        $pdo = Database::getConnection();
        try {
            $pdo->beginTransaction();

            $success = CaregiverRelationship::reject($relationshipId, $patientUserId);

            if (!$success) {
                throw new RuntimeException("Unable to reject caregiver request.", 500);
            }

            AuditLog::recordMandatory(
                $patientUserId,
                'caregiver_relationship',
                $relationshipId,
                'reject_caregiver_access',
                json_encode([
                    'caregiver_user_id' => (int)$rel['caregiver_user_id']
                ]),
                RateLimiter::getClientIp(),
                $pdo
            );

            $pdo->commit();

            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Retrieve caregiver profile by user ID.
     */
    public static function getProfile(int $caregiverUserId): array
    {
        $profile = CaregiverProfile::getProfileWithUser($caregiverUserId);
        if (!$profile) {
            throw new RuntimeException("Caregiver profile not found.", 404);
        }
        return $profile;
    }

    /**
     * Update caregiver profile details.
     */
    public static function updateProfile(int $caregiverUserId, array $data): array
    {
        CaregiverProfile::updateProfile($caregiverUserId, $data);
        return self::getProfile($caregiverUserId);
    }

    /**
     * Caregiver retrieves authorized summary data for a linked patient.
     * Strictly verifies approval status, permissions, and active patient consent.
     */
    public static function getPatientSummary(int $caregiverUserId, int $patientUserId): array
    {
        $rel = CaregiverRelationship::findByPatientAndCaregiver($patientUserId, $caregiverUserId);

        if (!$rel) {
            throw new RuntimeException("Access denied. No relationship exists with this patient.", 403);
        }

        if ($rel['access_status'] !== 'approved') {
            throw new RuntimeException(
                "Access denied. Relationship status is '{$rel['access_status']}'. Only approved caregivers can view patient data.",
                403
            );
        }

        // Verify patient caregiver sharing consent
        if (!Consent::isGranted($patientUserId, Consent::TYPE_CAREGIVER)) {
            throw new RuntimeException(
                "Access denied. Patient has paused or revoked caregiver information sharing consent.",
                403
            );
        }

        $patient = PatientProfile::getProfileWithUser($patientUserId);

        $summary = [
            'patient_id' => $patientUserId,
            'patient_name' => $patient['full_name'],
            'relationship_type' => $rel['relationship_type'],
            'access_status' => $rel['access_status'],
            'permissions' => [
                'can_view_care_plan' => (bool)$rel['can_view_care_plan'],
                'can_receive_summaries' => (bool)$rel['can_receive_summaries'],
                'can_edit_assistance' => (bool)$rel['can_edit_assistance'],
            ]
        ];

        // Include emergency contact details
        if ($rel['can_view_care_plan']) {
            $summary['emergency_contact'] = [
                'name' => $patient['emergency_contact_name'],
                'phone' => $patient['emergency_contact_phone']
            ];
            $summary['preferred_language'] = $patient['preferred_language'];
        }

        return $summary;
    }

    /**
     * Revoke caregiver access (either party can initiate).
     */
    public static function revokeAccess(int $userId, int $relationshipId, ?string $reason = null): bool
    {
        $rel = CaregiverRelationship::findById($relationshipId);

        if (!$rel) {
            throw new RuntimeException("Relationship record not found.", 404);
        }

        if ((int)$rel['patient_user_id'] !== $userId && (int)$rel['caregiver_user_id'] !== $userId) {
            throw new RuntimeException("Unauthorized. You are not a party to this relationship.", 403);
        }

        $pdo = Database::getConnection();
        try {
            $pdo->beginTransaction();

            $success = CaregiverRelationship::revoke($relationshipId, $userId, $reason);

            if (!$success) {
                throw new RuntimeException("Unable to revoke caregiver access.", 500);
            }

            AuditLog::recordMandatory(
                $userId,
                'caregiver_relationship',
                $relationshipId,
                'revoke_caregiver_access',
                json_encode([
                    'revoked_by_user_id' => $userId,
                    'patient_user_id' => (int)$rel['patient_user_id'],
                    'caregiver_user_id' => (int)$rel['caregiver_user_id'],
                    'reason' => $reason
                ]),
                RateLimiter::getClientIp(),
                $pdo
            );

            $pdo->commit();

            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
