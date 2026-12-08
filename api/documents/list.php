<?php
declare(strict_types=1);

/**
 * SMA-Move — List Patient Medical Documents Endpoint
 *
 * GET /api/documents/list.php[?category=X][&patient_id=Y]
 *
 * Returns authoritative list of clinical documents for an authorized patient.
 * Enforces server-side authentication, caregiver consent, and clinician authorization.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/models/PatientMedicalDocument.php';
require_once dirname(dirname(__DIR__)) . '/models/PatientProfessionalAccess.php';
require_once dirname(dirname(__DIR__)) . '/models/CaregiverRelationship.php';
require_once dirname(dirname(__DIR__)) . '/models/Consent.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Models\PatientMedicalDocument;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Models\CaregiverRelationship;
use SmaMove\Models\Consent;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    Response::methodNotAllowed('Only GET requests are allowed.');
}

$user = AuthMiddleware::authenticate();
$category = isset($_GET['category']) ? trim((string)$_GET['category']) : null;
$patientUserId = (int)$user['id'];

// Multi-role access control
if ($user['role'] === 'caregiver') {
    $requestedPatientId = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        $approvedPatients = CaregiverRelationship::getPatientsForCaregiver((int)$user['id'], true);
        if (!empty($approvedPatients)) {
            $requestedPatientId = (int)$approvedPatients[0]['patient_user_id'];
        } else {
            Response::success([
                'documents' => [],
                'total' => 0
            ], 'No linked patients found for caregiver.');
        }
    }

    RoleMiddleware::verifyCaregiverPatientAccess($user['id'], $requestedPatientId, 'can_view_care_plan');
    RoleMiddleware::verifyActiveConsent($requestedPatientId, Consent::TYPE_CAREGIVER);
    $patientUserId = $requestedPatientId;

} elseif ($user['role'] === 'professional') {
    $requestedPatientId = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        $authorizedPatients = PatientProfessionalAccess::getAuthorizedPatientsForProfessional((int)$user['id']);
        if (!empty($authorizedPatients)) {
            $requestedPatientId = (int)$authorizedPatients[0]['patient_user_id'];
        } else {
            Response::success([
                'documents' => [],
                'total' => 0
            ], 'No authorized patients found for healthcare professional.');
        }
    }

    RoleMiddleware::verifyProfessionalPatientAccess($user['id'], $requestedPatientId);
    
    // Professional must have clinical notes access specifically granted by patient
    if (!PatientProfessionalAccess::hasClinicalNotesAccess($user['id'], $requestedPatientId)) {
        Response::forbidden('Access denied. Patient has not authorized clinical notes/records access for your account.');
    }

    RoleMiddleware::verifyActiveConsent($requestedPatientId, Consent::TYPE_CLINICAL);
    $patientUserId = $requestedPatientId;

} else {
    // Patient role: can only access their own documents
    $patientUserId = (int)$user['id'];
}

try {
    $documents = PatientMedicalDocument::listForPatient($patientUserId, $category);
    Response::success([
        'documents' => $documents,
        'total' => count($documents)
    ], 'Medical documents retrieved successfully.');
} catch (\PDOException $e) {
    // If migration 017 has not yet been executed in MariaDB, surface informative 501
    if (str_contains($e->getMessage(), "doesn't exist") || $e->getCode() === '42S02') {
        Response::error('Medical records service is currently pending clinical database migration (HTTP 501). No mock records will be displayed.', 501);
    }
    error_log("[Medical Documents List Error] " . $e->getMessage());
    Response::serverError('Unable to load medical records from care database.');
} catch (\Throwable $e) {
    error_log("[Medical Documents List Error] " . $e->getMessage());
    Response::serverError('An unexpected error occurred while loading medical records.');
}
