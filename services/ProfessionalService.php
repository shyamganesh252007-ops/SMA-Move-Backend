<?php
declare(strict_types=1);

/**
 * SMA-Move — Healthcare Professional Verification Service
 *
 * Manages clinical licensing submission, verification status query,
 * document uploads, and clinical record access safeguards.
 */

namespace SmaMove\Services;

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/ProfessionalProfile.php';
require_once dirname(__DIR__) . '/models/PatientProfile.php';
require_once dirname(__DIR__) . '/models/PatientProfessionalAccess.php';
require_once dirname(__DIR__) . '/models/Consent.php';
require_once dirname(__DIR__) . '/models/AuditLog.php';
require_once dirname(__DIR__) . '/models/User.php';
require_once dirname(__DIR__) . '/models/CareTask.php';
require_once dirname(__DIR__) . '/models/WellbeingJournal.php';
require_once dirname(__DIR__) . '/models/MoveTrackSession.php';

use SmaMove\Models\ProfessionalProfile;
use SmaMove\Models\PatientProfile;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Models\Consent;
use SmaMove\Models\AuditLog;
use SmaMove\Models\User;
use SmaMove\Models\CareTask;
use SmaMove\Models\WellbeingJournal;
use SmaMove\Models\MoveTrackSession;
use RuntimeException;

class ProfessionalService
{
    /**
     * Submit professional credentials for verification review.
     */
    public static function submitVerification(int $userId, array $data): array
    {
        $user = User::findById($userId);
        if (!$user || $user['role'] !== 'professional') {
            throw new RuntimeException("Only healthcare professional accounts can submit clinical credentials.", 403);
        }

        // Strict Safeguard: Explicitly block any Aadhaar data submission
        foreach ($data as $key => $val) {
            if (stripos((string)$key, 'aadhaar') !== false || (is_string($val) && preg_match('/^\d{4}\s?\d{4}\s?\d{4}$/', trim($val)))) {
                throw new RuntimeException("Aadhaar numbers must not be submitted or stored in SMA-Move. Use official Medical/PT Council Registration, NMR ID, or ABDM HPR ID.", 422);
            }
        }

        $regNumber = trim($data['registration_number'] ?? '');
        $institution = trim($data['institution_name'] ?? '');

        if ($regNumber === '' || $institution === '') {
            throw new RuntimeException("Council registration number and clinical institution name are required.", 422);
        }

        $allowedCategories = [
            'modern_medicine_doctor',
            'physiotherapist',
            'nurse',
            'allied_health_professional',
            'occupational_therapist',
            'other'
        ];
        if (isset($data['profession_category']) && !in_array($data['profession_category'], $allowedCategories, true)) {
            $data['profession_category'] = null;
        }

        $success = ProfessionalProfile::submitVerification($userId, $data);

        if (!$success) {
            throw new RuntimeException("Failed to submit professional credentials.", 500);
        }

        $updatedProfile = ProfessionalProfile::findByUserId($userId);

        AuditLog::record(
            $userId,
            'professional_verification',
            $userId,
            'submit_credentials',
            "Submitted credentials for review. Reg: {$regNumber}, Inst: {$institution}, Cat: " . ($data['profession_category'] ?? 'unspecified')
        );

        return [
            'verification_status' => 'pending',
            'submitted_at' => date('Y-m-d H:i:s'),
            'profile' => $updatedProfile,
            'message' => 'Credentials submitted for review. Clinical access will be unlocked once verified by board administrators.'
        ];
    }

    /**
     * Get verification status and profile for professional.
     */
    public static function getVerificationStatus(int $userId): array
    {
        $profile = ProfessionalProfile::findByUserId($userId);

        if (!$profile) {
            throw new RuntimeException("Professional profile not found.", 404);
        }

        $documents = ProfessionalProfile::getVerificationDocuments($userId);

        return [
            'verification_status' => $profile['verification_status'],
            'profession_category' => $profile['profession_category'] ?? null,
            'registration_number' => $profile['registration_number'],
            'council_name' => $profile['council_name'] ?? null,
            'state_jurisdiction' => $profile['state_jurisdiction'] ?? null,
            'hpr_id' => $profile['hpr_id'],
            'nmr_id' => $profile['nmr_id'] ?? null,
            'institution_name' => $profile['institution_name'],
            'specialty' => $profile['specialty'],
            'professional_title' => $profile['professional_title'],
            'qualification' => $profile['qualification'],
            'can_access_clinical_records' => $profile['verification_status'] === 'verified',
            'verified_at' => $profile['verified_at'],
            'verification_notes' => $profile['verification_notes'],
            'verification_rejection_reason' => $profile['verification_rejection_reason'] ?? null,
            'submitted_at' => $profile['verification_submitted_at'] ?? null,
            'documents' => $documents
        ];
    }

    /**
     * Upload a genuine verification document (PDF, PNG, JPG up to 5MB).
     */
    public static function uploadVerificationDocument(int $userId, array $file, string $documentType): array
    {
        $allowedTypes = ['council_registration', 'government_id', 'institutional_id', 'other'];
        if (!in_array($documentType, $allowedTypes, true)) {
            throw new RuntimeException("Invalid document type: {$documentType}", 422);
        }

        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            $errCode = $file['error'] ?? 'missing';
            throw new RuntimeException("File upload failed with error code: {$errCode}", 400);
        }

        // Limit file size to 10MB (10 * 1024 * 1024 bytes)
        $maxBytes = 10 * 1024 * 1024;
        if ($file['size'] > $maxBytes) {
            throw new RuntimeException("File exceeds maximum allowed size of 10 MB.", 422);
        }

        // Validate MIME type
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
        if (!in_array($mimeType, $allowedMimes, true)) {
            throw new RuntimeException("Invalid file format ({$mimeType}). Only PDF, JPEG, and PNG documents are accepted.", 422);
        }

        $uploadDir = dirname(__DIR__) . '/uploads/verification_docs';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $originalName = basename($file['name']);
        $extension = pathinfo($originalName, PATHINFO_EXTENSION);
        $safeFileName = 'doc_' . $userId . '_' . $documentType . '_' . bin2hex(random_bytes(8)) . '.' . ($extension ?: 'bin');
        $destPath = $uploadDir . '/' . $safeFileName;

        $saved = is_uploaded_file($file['tmp_name'])
            ? move_uploaded_file($file['tmp_name'], $destPath)
            : copy($file['tmp_name'], $destPath);

        if (!$saved) {
            throw new RuntimeException("Failed to save uploaded verification document.", 500);
        }

        $docId = ProfessionalProfile::addVerificationDocument(
            $userId,
            $documentType,
            $originalName,
            'uploads/verification_docs/' . $safeFileName,
            (int)$file['size'],
            $mimeType
        );

        // If status was not_submitted, transition to pending_documents
        $profile = ProfessionalProfile::findByUserId($userId);
        if ($profile && $profile['verification_status'] === 'not_submitted') {
            ProfessionalProfile::setVerificationStatus($userId, 'pending_documents');
        }

        AuditLog::record(
            $userId,
            'professional_verification_doc',
            $docId,
            'upload_document',
            "Uploaded {$documentType} document: {$originalName} ({$file['size']} bytes)"
        );

        return [
            'id' => $docId,
            'document_type' => $documentType,
            'file_name' => $originalName,
            'file_size' => (int)$file['size'],
            'mime_type' => $mimeType,
            'status' => 'submitted',
            'uploaded_at' => date('Y-m-d H:i:s'),
            'message' => 'Document uploaded successfully.'
        ];
    }

    /**
     * Administrative verification of healthcare professional credentials.
     * Prevents self-verification.
     */
    public static function adminVerifyCredentials(
        int $professionalUserId,
        int $adminUserId,
        string $status,
        ?string $notes = null
    ): array {
        if ($professionalUserId === $adminUserId) {
            throw new RuntimeException("Healthcare professionals cannot review or verify their own credentials.", 403);
        }

        try {
            $normalizedStatus = ProfessionalProfile::normalizeVerificationStatus($status);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException("Invalid verification status: {$status}", 422);
        }
        $allowedStatuses = [
            'not_submitted',
            'pending_documents',
            'pending',
            'additional_info_required',
            'verified',
            'rejected',
            'suspended'
        ];

        if (!in_array($normalizedStatus, $allowedStatuses, true)) {
            throw new RuntimeException("Invalid verification status: {$status}", 422);
        }

        $prof = User::findById($professionalUserId);
        if (!$prof || $prof['role'] !== 'professional') {
            throw new RuntimeException("Target user is not a healthcare professional.", 404);
        }

        $success = ProfessionalProfile::adminVerify($professionalUserId, $adminUserId, $normalizedStatus, $notes);

        if (!$success) {
            throw new RuntimeException("Failed to update credential verification status.", 500);
        }

        AuditLog::record(
            $adminUserId,
            'professional_verification',
            $professionalUserId,
            "status_{$status}",
            "Status changed to {$status}. Notes: {$notes}"
        );

        return self::getVerificationStatus($professionalUserId);
    }

    /**
     * Professional retrieves list of assigned/authorized patients.
     * Returns empty array if not verified or if no patients are authorized.
     */
    public static function getAuthorizedPatients(int $userId): array
    {
        $profile = ProfessionalProfile::findByUserId($userId);
        if (!$profile) {
            throw new RuntimeException("Professional profile not found.", 404);
        }

        $isVerified = ($profile['verification_status'] === 'verified');

        if (!$isVerified) {
            return [
                'verification_status' => $profile['verification_status'],
                'is_verified' => false,
                'patients' => [],
                'notice' => 'Credential verification pending. Authorized patient assignments will be accessible once credentials are verified by clinical administrators.'
            ];
        }

        $patients = PatientProfessionalAccess::getAuthorizedPatientsForProfessional($userId);
        $pendingRequests = PatientProfessionalAccess::getPendingRequestsForProfessional($userId);
        $connectionHistory = PatientProfessionalAccess::getConnectionHistoryForProfessional($userId);

        return [
            'verification_status' => 'verified',
            'is_verified' => true,
            'patients' => $patients,
            'pending_requests' => $pendingRequests,
            'connection_history' => $connectionHistory,
            'total_count' => count($patients)
        ];
    }

    /**
     * Professional retrieves authorized patient clinical data.
     * Enforces: verified credentials + explicit patient authorization + patient clinical consent.
     */
    public static function getAuthorizedPatientData(int $professionalUserId, int $patientUserId): array
    {
        // 1. Verify credentials
        if (!ProfessionalProfile::isVerified($professionalUserId)) {
            throw new RuntimeException(
                "Access restricted. You must have verified credentials to access patient clinical information.",
                403
            );
        }

        // 2. Verify explicit patient-specific authorization
        if (!PatientProfessionalAccess::isAuthorized($professionalUserId, $patientUserId)) {
            throw new RuntimeException(
                "Access denied. You have not been authorized by this patient for clinical monitoring.",
                403
            );
        }

        // 3. Verify patient clinical consent (distinguish missing vs explicitly paused/revoked)
        $clinicalConsent = Consent::getConsent($patientUserId, Consent::TYPE_CLINICAL);
        if ($clinicalConsent === null) {
            throw new RuntimeException(
                "Access denied. Patient has not yet enabled clinical information sharing consent.",
                403
            );
        }
        if ((int)$clinicalConsent['is_granted'] !== 1 || !empty($clinicalConsent['revoked_at'])) {
            throw new RuntimeException(
                "Access denied. Patient has paused or revoked clinical information sharing consent.",
                403
            );
        }

        $patient = PatientProfile::getProfileWithUser($patientUserId);
        $today = date('Y-m-d');
        $carePlanSummary = CareTask::getSummaryForDate($patientUserId, $today);
        $hasNotesAccess = PatientProfessionalAccess::hasClinicalNotesAccess($professionalUserId, $patientUserId);
        $hasCarePlanAccess = PatientProfessionalAccess::hasCarePlanManageAccess($professionalUserId, $patientUserId);
        $recentWellbeing = $hasNotesAccess ? WellbeingJournal::listByPatient($patientUserId, 5) : [];
        $recentMoveTrack = MoveTrackSession::listByPatient($patientUserId, 5);

        AuditLog::record(
            $professionalUserId,
            'clinical_records',
            $patientUserId,
            'view_records',
            "Verified professional viewed authorized clinical monitoring records (notes_access: " . ($hasNotesAccess ? '1' : '0') . ")"
        );

        return [
            'patient_id' => $patientUserId,
            'patient_name' => $patient['full_name'] ?? 'Patient',
            'date_of_birth' => $patient['date_of_birth'] ?? null,
            'preferred_language' => $patient['preferred_language'] ?? 'English',
            'emergency_contact' => [
                'name' => $patient['emergency_contact_name'] ?? null,
                'phone' => $patient['emergency_contact_phone'] ?? null
            ],
            'clinical_monitoring_status' => 'authorized',
            'clinical_notes_access' => $hasNotesAccess,
            'care_plan_manage_access' => $hasCarePlanAccess,
            'care_plan_today' => $carePlanSummary,
            'recent_wellbeing_checkins' => $recentWellbeing,
            'recent_movetrack_sessions' => $recentMoveTrack,
            'data_scope_notice' => 'Authorized clinical monitoring view. All telemetry was captured under informed patient consent.'
        ];
    }

    /**
     * Set verified status (e.g. for testing or clinical review verification).
     */
    public static function setVerificationStatus(int $userId, string $status): bool
    {
        return ProfessionalProfile::setVerificationStatus($userId, $status);
    }
}
