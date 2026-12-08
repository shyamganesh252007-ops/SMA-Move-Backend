<?php
declare(strict_types=1);

/**
 * SMA-Move — Cancel / Deactivate Scheduled Care Task Endpoint
 *
 * POST /api/careplan/cancel_task.php
 *
 * Soft-cancels a scheduled task while preserving historical completion records.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/rate_limiter.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/models/CareTask.php';
require_once dirname(dirname(__DIR__)) . '/models/CaregiverRelationship.php';
require_once dirname(dirname(__DIR__)) . '/models/Consent.php';
require_once dirname(dirname(__DIR__)) . '/models/AuditLog.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Middleware\RateLimiter;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Models\CareTask;
use SmaMove\Models\CaregiverRelationship;
use SmaMove\Models\Consent;
use SmaMove\Models\AuditLog;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

$user = AuthMiddleware::authenticate();

$input = RequestValidator::validate([
    'task_id' => ['required', 'integer']
]);

$taskId = (int)$input['task_id'];
$role = (string)$user['role'];
$patientUserId = (int)$user['id'];

if ($role === 'caregiver') {
    $requestedPatientId = isset($input['patient_id']) ? (int)$input['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        Response::badRequest('patient_id is required when cancelling a task as a caregiver.');
    }

    $rel = CaregiverRelationship::findByPatientAndCaregiver($requestedPatientId, (int)$user['id']);
    if (!$rel || ($rel['access_status'] ?? '') !== 'approved') {
        Response::forbidden('Access denied. You are not an approved caregiver for this patient.');
    }

    if (empty($rel['can_schedule_care_tasks'])) {
        Response::forbidden('Access denied. Permission can_schedule_care_tasks is not granted.');
    }

    if (!Consent::isGranted($requestedPatientId, Consent::TYPE_CAREGIVER)) {
        Response::forbidden('Access denied. Patient caregiver consent is paused or revoked.');
    }

    $patientUserId = $requestedPatientId;
} elseif ($role !== 'patient') {
    Response::forbidden('Only patients and authorized caregivers can cancel scheduled tasks.');
}

$reason = isset($input['reason']) ? trim((string)$input['reason']) : null;

try {
    $cancelled = CareTask::cancelTask($taskId, $patientUserId, (int)$user['id'], $role, $reason);
    if (!$cancelled) {
        Response::notFound('Scheduled care task not found or already cancelled.');
    }

    AuditLog::record(
        (int)$user['id'],
        'patient_care_task',
        $taskId,
        "{$role}_cancel_care_task",
        json_encode(['patient_user_id' => $patientUserId]),
        RateLimiter::getClientIp()
    );

    Response::success(['task_id' => $taskId], 'Scheduled care task cancelled.');
} catch (\RuntimeException $e) {
    $code = (int)$e->getCode();
    if ($code === 403) {
        Response::forbidden($e->getMessage());
    }
    Response::error($e->getMessage(), ($code >= 400 && $code < 500) ? $code : 400);
} catch (\Throwable $e) {
    error_log("[Cancel Care Task Error] " . $e->getMessage());
    Response::serverError('Unable to cancel care task.');
}
