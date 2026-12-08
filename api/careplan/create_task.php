<?php
declare(strict_types=1);

/**
 * SMA-Move — Create Care Task Endpoint
 *
 * POST /api/careplan/create_task.php
 *
 * Supports:
 * - Patients creating personal care tasks
 * - Authorized caregivers with `can_schedule_care_tasks = 1` + active consent
 * - Verified, authorized healthcare professionals with `care_plan_manage_access = 1`
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/rate_limiter.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/models/CareTask.php';
require_once dirname(dirname(__DIR__)) . '/models/CaregiverRelationship.php';
require_once dirname(dirname(__DIR__)) . '/models/Consent.php';
require_once dirname(dirname(__DIR__)) . '/models/ProfessionalProfile.php';
require_once dirname(dirname(__DIR__)) . '/models/PatientProfessionalAccess.php';
require_once dirname(dirname(__DIR__)) . '/models/AuditLog.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Middleware\RateLimiter;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Models\CareTask;
use SmaMove\Models\CaregiverRelationship;
use SmaMove\Models\Consent;
use SmaMove\Models\ProfessionalProfile;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Models\AuditLog;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

$user = AuthMiddleware::authenticate();

$allowedCategories = [
    'Daily Routine',
    'Personal Care Assistance',
    'Comfort and Wellbeing',
    'Appointment',
    'Medication Reminder',
    'Care Plan Activity',
    'Other',
    // Legacy categories
    'Respiratory care',
    'Positioning',
    'Hydration',
    'Care coordination',
    'Wellbeing',
    'Mobility'
];

$input = RequestValidator::validate([
    'title' => ['required', 'string', 'max:200'],
    'category' => ['required', 'string', 'max:80']
]);

if (!in_array($input['category'], $allowedCategories, true)) {
    Response::badRequest('Invalid care task category.');
}

$scheduleType = isset($input['schedule_type']) ? (string)$input['schedule_type'] : 'daily';
if (!in_array($scheduleType, ['one_time', 'daily', 'weekly'], true)) {
    Response::badRequest('Invalid schedule_type. Expected one_time, daily, or weekly.');
}

$scheduledDate = isset($input['scheduled_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['scheduled_date'])
    ? (string)$input['scheduled_date']
    : date('Y-m-d');

$recurrenceDays = null;
if ($scheduleType === 'weekly') {
    $rawDays = isset($input['recurrence_days']) ? (string)$input['recurrence_days'] : '';
    $parts = array_values(array_unique(array_filter(array_map('trim', explode(',', $rawDays)), function ($d) {
        return preg_match('/^[1-7]$/', $d) === 1;
    })));
    if (empty($parts)) {
        Response::badRequest('recurrence_days (1..7 comma-separated ISO weekdays) is required for weekly tasks.');
    }
    sort($parts);
    $recurrenceDays = implode(',', $parts);
}

$patientUserId = (int)$user['id'];
$role = (string)$user['role'];

if ($role === 'caregiver') {
    $requestedPatientId = isset($input['patient_id']) ? (int)$input['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        Response::badRequest('patient_id is required when scheduling a task as a caregiver.');
    }

    $rel = CaregiverRelationship::findByPatientAndCaregiver($requestedPatientId, (int)$user['id']);
    if (!$rel || ($rel['access_status'] ?? '') !== 'approved') {
        Response::forbidden('Access denied. You are not an approved caregiver for this patient.');
    }

    if (empty($rel['can_schedule_care_tasks'])) {
        Response::forbidden('Access denied. Patient has not granted can_schedule_care_tasks permission.');
    }

    if (!Consent::isGranted($requestedPatientId, Consent::TYPE_CAREGIVER)) {
        Response::forbidden('Access denied. Patient has paused or revoked caregiver sharing consent.');
    }

    $patientUserId = $requestedPatientId;
    $input['prescribed_by'] = $input['prescribed_by'] ?? ('Scheduled by ' . ($user['full_name'] ?? 'Caregiver'));
} elseif ($role === 'professional') {
    $requestedPatientId = isset($input['patient_id']) ? (int)$input['patient_id'] : 0;
    if ($requestedPatientId <= 0) {
        Response::badRequest('patient_id is required when creating a task as a healthcare professional.');
    }

    if (!ProfessionalProfile::isVerified($user['id'])) {
        Response::forbidden('Access denied. Professional profile is not verified.');
    }

    $profProfile = ProfessionalProfile::findByUserId((int)$user['id']);
    $isDemoProf = strtolower((string)($user['email'] ?? '')) === 'professional.demo@smamove.test'
        || stripos((string)($profProfile['verification_notes'] ?? ''), 'DEMO / SANDBOX') !== false
        || stripos((string)($profProfile['professional_title'] ?? ''), 'DEMO / SANDBOX') !== false;
    if ($isDemoProf) {
        Response::forbidden('Demo/sandbox professional accounts cannot create real clinical care recommendations.');
    }

    if (!PatientProfessionalAccess::isAuthorized($user['id'], $requestedPatientId)) {
        Response::forbidden('Access denied. You have not been authorized by this patient.');
    }

    if (!Consent::isGranted($requestedPatientId, Consent::TYPE_CLINICAL)) {
        Response::forbidden('Access denied. Patient clinical sharing consent is not active.');
    }

    if (!PatientProfessionalAccess::hasCarePlanManageAccess($user['id'], $requestedPatientId)) {
        Response::forbidden('Access denied. Patient has not granted care plan management authorization to your account.');
    }

    $combinedText = strtolower((string)$input['title'] . ' ' . (string)($input['description'] ?? ''));
    if ($input['category'] === 'Medication Reminder' || preg_match('/\b(\d+\s*(mg|mcg|ml|iu)|tablet|capsule|dosage|dose|rx|prescribe)\b/i', $combinedText)) {
        Response::error('Recommendations are educational/supportive only and cannot include medication prescriptions or dosing advice.', 422);
    }

    if (CareTask::hasDuplicatePendingRecommendation($requestedPatientId, (int)$user['id'], (string)$input['title'])) {
        Response::error('An identical recommendation is already awaiting patient approval.', 409);
    }

    $patientUserId = $requestedPatientId;
    $input['recommendation_status'] = 'pending_patient_approval';
    $input['is_active'] = 0;
    $input['prescribed_by'] = $input['prescribed_by'] ?? ('Recommended by ' . ($user['full_name'] ?? 'Healthcare Professional'));
} elseif ($role !== 'patient') {
    Response::forbidden('Only patients, authorized caregivers, and authorized healthcare professionals can create care tasks.');
}

$input['description'] = $input['description'] ?? '';
$input['schedule_type'] = $scheduleType;
$input['scheduled_date'] = $scheduledDate;
$input['recurrence_days'] = $recurrenceDays;
$input['created_by_user_id'] = (int)$user['id'];
$input['created_by_role'] = $role;
$input['task_source'] = $role;
$steps = isset($input['steps']) && is_array($input['steps']) ? $input['steps'] : [];

try {
    $taskId = CareTask::createTask($patientUserId, $input, $steps);
    $createdTask = CareTask::findById($taskId, $patientUserId, $scheduledDate);

    if ($role !== 'patient') {
        AuditLog::record(
            (int)$user['id'],
            'patient_care_task',
            $taskId,
            "{$role}_create_care_task",
            json_encode(['patient_user_id' => $patientUserId, 'schedule_type' => $scheduleType]),
            RateLimiter::getClientIp()
        );
    }

    Response::created([
        'task' => $createdTask
    ], 'Care task scheduled successfully.');
} catch (\Throwable $e) {
    error_log("[Create Care Task Error] " . $e->getMessage());
    Response::serverError('Unable to create care task.');
}
