<?php
declare(strict_types=1);

/**
 * SMA-Move — Professional Care Recommendation Creation Endpoint
 *
 * POST /api/careplan/recommend_task.php
 *
 * Creates a pending_patient_approval care recommendation (is_active = 0).
 * Never becomes an active care task until the patient explicitly approves it.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/rate_limiter.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/models/CareTask.php';
require_once dirname(dirname(__DIR__)) . '/models/Consent.php';
require_once dirname(dirname(__DIR__)) . '/models/ProfessionalProfile.php';
require_once dirname(dirname(__DIR__)) . '/models/PatientProfessionalAccess.php';
require_once dirname(dirname(__DIR__)) . '/models/AuditLog.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Middleware\RateLimiter;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Models\CareTask;
use SmaMove\Models\Consent;
use SmaMove\Models\ProfessionalProfile;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Models\AuditLog;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

$profUser = RoleMiddleware::requireProfessional(true);
$profId = (int)$profUser['id'];

$profProfile = ProfessionalProfile::findByUserId($profId);
$isDemoProf = strtolower((string)($profUser['email'] ?? '')) === 'professional.demo@smamove.test'
    || stripos((string)($profProfile['verification_notes'] ?? ''), 'DEMO / SANDBOX') !== false
    || stripos((string)($profProfile['professional_title'] ?? ''), 'DEMO / SANDBOX') !== false;
if ($isDemoProf) {
    Response::forbidden('Demo/sandbox professional accounts cannot create real clinical care recommendations.');
}

$allowedCategories = [
    'Daily Routine',
    'Personal Care Assistance',
    'Comfort and Wellbeing',
    'Care Plan Activity',
    'Other',
    'Respiratory care',
    'Positioning',
    'Hydration',
    'Care coordination',
    'Wellbeing',
    'Mobility'
];

$input = RequestValidator::validate([
    'patient_id' => ['required', 'integer'],
    'title' => ['required', 'string', 'max:200'],
    'category' => ['required', 'string', 'max:80']
]);

$patientUserId = (int)$input['patient_id'];
if ($patientUserId <= 0) {
    Response::badRequest('A valid patient_id is required.');
}

if (!in_array($input['category'], $allowedCategories, true)) {
    Response::badRequest('Invalid care recommendation category. Medication categories are not permitted.');
}

$description = trim((string)($input['description'] ?? ''));
$safetyInstructions = isset($input['safety_instructions']) ? trim((string)$input['safety_instructions']) : null;
$combinedText = strtolower((string)$input['title'] . ' ' . $description . ' ' . (string)$safetyInstructions);
if (preg_match('/\b(\d+\s*(mg|mcg|ml|iu)|tablet|capsule|dosage|dose|rx|prescribe)\b/i', $combinedText)) {
    Response::error('Recommendations are educational/supportive only and cannot include medication prescriptions or dosing advice.', 422);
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
        Response::badRequest('recurrence_days (1..7 comma-separated ISO weekdays) is required for weekly recommendations.');
    }
    sort($parts);
    $recurrenceDays = implode(',', $parts);
}

if (!PatientProfessionalAccess::isAuthorized($profId, $patientUserId)) {
    Response::forbidden('Access denied. You have not been authorized by this patient.');
}

if (!Consent::isGranted($patientUserId, Consent::TYPE_CLINICAL)) {
    Response::forbidden('Access denied. Patient clinical sharing consent is not active.');
}

if (!PatientProfessionalAccess::hasCarePlanManageAccess($profId, $patientUserId)) {
    Response::forbidden('Access denied. Patient has not granted care_plan_manage_access permission.');
}

if (CareTask::hasDuplicatePendingRecommendation($patientUserId, $profId, (string)$input['title'])) {
    Response::error('An identical recommendation is already awaiting patient approval.', 409);
}

$taskData = [
    'title' => trim((string)$input['title']),
    'description' => $description,
    'safety_instructions' => $safetyInstructions,
    'category' => $input['category'],
    'duration_text' => $input['duration_text'] ?? '15 mins',
    'scheduled_time' => $input['scheduled_time'] ?? '09:00 AM',
    'schedule_type' => $scheduleType,
    'scheduled_date' => $scheduledDate,
    'recurrence_days' => $recurrenceDays,
    'reminder_enabled' => !empty($input['reminder_enabled']),
    'reminder_minutes_before' => (int)($input['reminder_minutes_before'] ?? 0),
    'created_by_user_id' => $profId,
    'created_by_role' => 'professional',
    'task_source' => 'professional',
    'recommendation_status' => 'pending_patient_approval',
    'is_active' => 0,
    'prescribed_by' => 'Recommended by ' . ($profUser['full_name'] ?? 'Healthcare Professional'),
];

try {
    $taskId = CareTask::createTask($patientUserId, $taskData, []);
    $createdTask = CareTask::findById($taskId, $patientUserId, $scheduledDate);

    AuditLog::record(
        $profId,
        'care_recommendation',
        $taskId,
        'recommend_care_task',
        json_encode(['patient_user_id' => $patientUserId, 'recommendation_status' => 'pending_patient_approval']),
        RateLimiter::getClientIp()
    );

    Response::created([
        'recommendation' => $createdTask
    ], 'Care recommendation sent to patient for approval.');
} catch (\Throwable $e) {
    error_log("[Recommend Care Task Error] " . $e->getMessage());
    Response::serverError('Unable to submit care recommendation.');
}
