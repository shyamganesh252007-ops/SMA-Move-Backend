<?php
declare(strict_types=1);

/**
 * SMA-Move — Care Task Toggle / Completion Endpoint
 *
 * POST /api/careplan/toggle_task.php
 *
 * Toggles or records completion status for a care task on a specific date.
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
    'is_completed' => ['required']
]);

$taskId = (int)$input['task_id'];
$isCompleted = filter_var($input['is_completed'], FILTER_VALIDATE_BOOLEAN);
$date = isset($input['completed_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['completed_date'])
    ? (string)$input['completed_date']
    : date('Y-m-d');
$notes = isset($input['notes']) ? trim((string)$input['notes']) : null;

$patientUserId = (int)$user['id'];

if ($user['role'] === 'caregiver') {
    $requestedPatientId = isset($input['patient_id']) ? (int)$input['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        Response::badRequest('patient_id is required when toggling tasks as a caregiver.');
    }

    $rel = CaregiverRelationship::findByPatientAndCaregiver($requestedPatientId, $user['id']);
    if (!$rel || $rel['access_status'] !== 'approved') {
        Response::forbidden('Access denied. You are not an approved caregiver for this patient.');
    }

    if (empty($rel['can_edit_assistance'])) {
        Response::forbidden('Access denied. Permission can_edit_assistance is not granted.');
    }

    if (!Consent::isGranted($requestedPatientId, Consent::TYPE_CAREGIVER)) {
        Response::forbidden('Access denied. Patient has paused or revoked caregiver sharing consent.');
    }

    $patientUserId = $requestedPatientId;
    $prefix = "[Assisted completion by Caregiver #{$user['id']}]";
    $notes = $notes !== null && $notes !== '' ? ($prefix . ' ' . $notes) : $prefix;
} elseif ($user['role'] !== 'patient') {
    Response::forbidden('Only patients and authorized caregivers with edit permissions can complete tasks.');
}

// Verify task exists and is accessible
$task = CareTask::findById($taskId, $patientUserId, $date);
if (!$task) {
    Response::notFound('Care task not found or inaccessible.');
}

try {
    $actorRole = (string)$user['role'];
    $newStatus = $isCompleted
        ? ($actorRole === 'caregiver' ? 'assistance_provided' : 'completed')
        : 'pending';
    $success = CareTask::updateOccurrenceStatus(
        taskId: $taskId,
        patientUserId: $patientUserId,
        date: $date,
        newStatus: $newStatus,
        actorUserId: (int)$user['id'],
        actorRole: $actorRole,
        note: $notes
    );

    if (!$success) {
        Response::serverError('Unable to update task completion status.');
    }

    if ($user['role'] === 'caregiver') {
        AuditLog::record(
            (int)$user['id'],
            'patient_care_task',
            $taskId,
            $isCompleted ? 'caregiver_complete_task' : 'caregiver_incomplete_task',
            json_encode(['patient_user_id' => $patientUserId, 'date' => $date]),
            RateLimiter::getClientIp()
        );
    }

    $updatedTask = CareTask::findById($taskId, $patientUserId, $date);

    $responsePayload = [
        'task_id' => (int)$taskId,
        'is_completed' => (bool)$isCompleted,
        'completed_date' => (string)$date,
        'completed_at' => $updatedTask['completed_at'] ?? date('Y-m-d H:i:s'),
        'notice' => $user['role'] === 'caregiver' ? 'Assistance task status recorded.' : null
    ];

    if ($user['role'] === 'patient') {
        $responsePayload['task'] = $updatedTask;
        $responsePayload['summary'] = CareTask::getSummaryForDate($patientUserId, $date);
    }

    Response::success($responsePayload, $isCompleted ? 'Care task marked completed.' : 'Care task marked incomplete.');
} catch (\Throwable $e) {
    error_log("[Toggle Care Task Error] " . $e->getMessage());
    Response::serverError('Unable to update task completion.');
}
