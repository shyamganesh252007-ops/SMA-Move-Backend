<?php
declare(strict_types=1);

/**
 * SMA-Move — Care Recommendations Listing Endpoint
 *
 * GET /api/careplan/recommendations.php[?patient_id=X]
 *
 * - Patients retrieve their own professional care recommendations (pending + historical).
 * - Verified, authorized, consented professionals retrieve recommendations for an assigned patient.
 * - Caregivers are denied (caregivers only view patient-approved active tasks via tasks.php).
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/models/CareTask.php';
require_once dirname(dirname(__DIR__)) . '/models/Consent.php';
require_once dirname(dirname(__DIR__)) . '/models/ProfessionalProfile.php';
require_once dirname(dirname(__DIR__)) . '/models/PatientProfessionalAccess.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Models\CareTask;
use SmaMove\Models\Consent;
use SmaMove\Models\ProfessionalProfile;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    Response::methodNotAllowed('Only GET requests are allowed.');
}

$user = AuthMiddleware::authenticate();
$role = (string)($user['role'] ?? '');

$patientUserId = (int)$user['id'];
$creatorFilter = null;

if ($role === 'professional') {
    $requestedPatientId = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        Response::badRequest('patient_id is required for professional recommendation access.');
    }
    if (!ProfessionalProfile::isVerified((int)$user['id'])) {
        Response::forbidden('Access denied. Professional profile is not verified.');
    }
    if (!PatientProfessionalAccess::isAuthorized((int)$user['id'], $requestedPatientId)) {
        Response::forbidden('Access denied. You have not been authorized by this patient.');
    }
    if (!Consent::isGranted($requestedPatientId, Consent::TYPE_CLINICAL)) {
        Response::forbidden('Access denied. Patient clinical sharing consent is not active.');
    }
    $patientUserId = $requestedPatientId;
    $creatorFilter = (int)$user['id'];
} elseif ($role !== 'patient') {
    Response::forbidden('Only patients and authorized healthcare professionals can view care recommendations.');
}

try {
    $items = CareTask::findRecommendationsForPatient($patientUserId, $creatorFilter);
    $pendingCount = count(array_filter($items, fn($t) => ($t['recommendation_status'] ?? '') === 'pending_patient_approval'));
    Response::success([
        'recommendations' => $items,
        'pending_count' => $pendingCount,
        'total_count' => count($items)
    ], 'Care recommendations retrieved successfully.');
} catch (\Throwable $e) {
    error_log("[List Care Recommendations Error] " . $e->getMessage());
    Response::serverError('Unable to retrieve care recommendations.');
}
