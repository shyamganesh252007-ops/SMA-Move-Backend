<?php
declare(strict_types=1);

/**
 * SMA-Move — Update Scheduled Care Task Endpoint
 *
 * POST /api/careplan/update_task.php
 *
 * Allows patients or caregivers with `can_schedule_care_tasks = 1` + active consent
 * to update a task's title, description, category, time, recurrence, or reminder
 * without rewriting historical completion records.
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
    'title' => ['required', 'string', 'max:200'],
    'category' => ['required', 'string', 'max:80']
]);

$taskId = (int)$input['task_id'];
$role = (string)$user['role'];
$patientUserId = (int)$user['id'];

if ($role === 'caregiver') {
    $requestedPatientId = isset($input['patient_id']) ? (int)$input['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        Response::badRequest('patient_id is required when updating a task as a caregiver.');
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
    Response::forbidden('Only patients and authorized caregivers can update scheduled tasks.');
}

$scheduleType = isset($input['schedule_type']) ? (string)$input['schedule_type'] : 'daily';
if (!in_array($scheduleType, ['one_time', 'daily', 'weekly'], true)) {
    Response::badRequest('Invalid schedule_type.');
}

$scheduledDate = isset($input['scheduled_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['scheduled_date'])
    ? (string)$input['scheduled_date']
    : date('Y-m-d');

$recurrenceDays = null;
if ($scheduleType === 'weekly') {
    $rawDays = isset($input['recurrence_days']) ? (string)$input['recurrence_days'] : '';
    $parts = array_values(array_unique(array_filter(array_map('trim', explode(',', $rawDays)), fn($d) => preg_match('/^[1-7]$/', $d) === 1)));
    if (empty($parts)) {
        Response::badRequest('recurrence_days is required for weekly tasks.');
    }
    sort($parts);
    $recurrenceDays = implode(',', $parts);
}

$input['description'] = $input['description'] ?? '';
$input['schedule_type'] = $scheduleType;
$input['scheduled_date'] = $scheduledDate;
$input['recurrence_days'] = $recurrenceDays;

try {
    $updated = CareTask::updateTask($taskId, $patientUserId, $input, (int)$user['id'], $role);
    if (!$updated) {
        Response::notFound('Scheduled care task not found or cannot be modified.');
    }

    AuditLog::record(
        (int)$user['id'],
        'patient_care_task',
        $taskId,
        "{$role}_update_care_task",
        json_encode(['patient_user_id' => $patientUserId]),
        RateLimiter::getClientIp()
    );

    $task = CareTask::findById($taskId, $patientUserId, $scheduledDate);
    Response::success(['task' => $task], 'Scheduled care task updated.');
} catch (\RuntimeException $e) {
    $code = (int)$e->getCode();
    if ($code === 403) {
        Response::forbidden($e->getMessage());
    }
    Response::error($e->getMessage(), ($code >= 400 && $code < 500) ? $code : 400);
} catch (\Throwable $e) {
    error_log("[Update Care Task Error] " . $e->getMessage());
    Response::serverError('Unable to update care task.');
}
