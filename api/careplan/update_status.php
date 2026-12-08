<?php
declare(strict_types=1);

/**
 * SMA-Move — Update Care Task Occurrence Status Endpoint
 *
 * POST /api/careplan/update_status.php
 *
 * Supports two-way patient/caregiver occurrence status updates:
 * - Patient: completed, pending, needs_assistance, postponed, skipped
 * - Caregiver (with can_edit_assistance = 1 + consent): assistance_provided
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
    'task_id' => ['required', 'integer'],
    'status' => ['required', 'enum:completed,pending,needs_assistance,postponed,skipped,assistance_provided']
]);

$taskId = (int)$input['task_id'];
$status = (string)$input['status'];
$date = isset($input['occurrence_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['occurrence_date'])
    ? (string)$input['occurrence_date']
    : date('Y-m-d');
$note = isset($input['note']) ? trim((string)$input['note']) : null;
$postponedToDate = isset($input['postponed_to_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['postponed_to_date'])
    ? (string)$input['postponed_to_date']
    : null;

$role = (string)$user['role'];
$patientUserId = (int)$user['id'];

if ($role === 'caregiver') {
    $requestedPatientId = isset($input['patient_id']) ? (int)$input['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        Response::badRequest('patient_id is required when updating task status as a caregiver.');
    }

    $rel = CaregiverRelationship::findByPatientAndCaregiver($requestedPatientId, (int)$user['id']);
    if (!$rel || ($rel['access_status'] ?? '') !== 'approved') {
        Response::forbidden('Access denied. You are not an approved caregiver for this patient.');
    }

    if (empty($rel['can_edit_assistance'])) {
        Response::forbidden('Access denied. Permission can_edit_assistance is not granted.');
    }

    if (!Consent::isGranted($requestedPatientId, Consent::TYPE_CAREGIVER)) {
        Response::forbidden('Access denied. Patient caregiver consent is paused or revoked.');
    }

    if (!in_array($status, ['assistance_provided', 'completed'], true)) {
        Response::forbidden('Caregivers can only mark assistance provided for authorized patient tasks.');
    }

    $patientUserId = $requestedPatientId;
} elseif ($role !== 'patient') {
    Response::forbidden('Only patients and authorized caregivers can update task occurrence status.');
}

$task = CareTask::findById($taskId, $patientUserId, $date);
if (!$task) {
    Response::notFound('Care task not found or inaccessible.');
}

try {
    $ok = CareTask::updateOccurrenceStatus(
        taskId: $taskId,
        patientUserId: $patientUserId,
        date: $date,
        newStatus: $status,
        actorUserId: (int)$user['id'],
        actorRole: $role,
        note: $note,
        postponedToDate: $postponedToDate
    );

    if (!$ok) {
        Response::serverError('Unable to update care task status.');
    }

    if ($role !== 'patient') {
        AuditLog::record(
            (int)$user['id'],
            'patient_care_task',
            $taskId,
            "caregiver_status_{$status}",
            json_encode(['patient_user_id' => $patientUserId, 'date' => $date]),
            RateLimiter::getClientIp()
        );
    }

    $updatedTask = CareTask::findById($taskId, $patientUserId, $date);
    $summary = CareTask::getSummaryForDate($patientUserId, $date);

    Response::success([
        'task' => $updatedTask,
        'summary' => $summary
    ], 'Care task status updated.');
} catch (\Throwable $e) {
    error_log("[Update Task Status Error] " . $e->getMessage());
    Response::serverError('Unable to update care task status.');
}
