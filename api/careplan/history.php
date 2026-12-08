<?php
declare(strict_types=1);

/**
 * SMA-Move — Care Task Activity History Endpoint
 *
 * GET /api/careplan/history.php[?patient_id=X&task_id=Y]
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/models/CareTask.php';
require_once dirname(dirname(__DIR__)) . '/models/CaregiverRelationship.php';
require_once dirname(dirname(__DIR__)) . '/models/Consent.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Models\CareTask;
use SmaMove\Models\CaregiverRelationship;
use SmaMove\Models\Consent;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    Response::methodNotAllowed('Only GET requests are allowed.');
}

$user = AuthMiddleware::authenticate();
$patientUserId = (int)$user['id'];
$taskId = isset($_GET['task_id']) && (int)$_GET['task_id'] > 0 ? (int)$_GET['task_id'] : null;

if (($user['role'] ?? '') === 'caregiver') {
    $requestedPatientId = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        Response::badRequest('patient_id is required for caregiver history access.');
    }

    $rel = CaregiverRelationship::findByPatientAndCaregiver($requestedPatientId, (int)$user['id']);
    if (!$rel || ($rel['access_status'] ?? '') !== 'approved') {
        Response::forbidden('Access denied. You are not an approved caregiver for this patient.');
    }

    if (empty($rel['can_view_care_plan'])) {
        Response::forbidden('Access denied. Permission can_view_care_plan is not granted.');
    }

    if (!Consent::isGranted($requestedPatientId, Consent::TYPE_CAREGIVER)) {
        Response::forbidden('Access denied. Patient caregiver consent is paused or revoked.');
    }

    $patientUserId = $requestedPatientId;
} elseif (($user['role'] ?? '') !== 'patient') {
    Response::forbidden('Only patients and authorized caregivers can view care task history.');
}

try {
    $history = CareTask::getActivityHistory($patientUserId, $taskId, 40);
    Response::success(['history' => $history], 'Task activity history retrieved.');
} catch (\Throwable $e) {
    error_log("[Care Task History Error] " . $e->getMessage());
    Response::serverError('Unable to retrieve task activity history.');
}
