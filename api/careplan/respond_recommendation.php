<?php
declare(strict_types=1);

/**
 * SMA-Move — Patient Response to Professional Care Recommendation Endpoint
 *
 * POST /api/careplan/respond_recommendation.php
 *
 * Patient-only endpoint enforcing strict recommendation lifecycle transitions:
 *   pending_patient_approval -> approved | declined
 *   approved -> paused | cancelled
 *   paused -> approved | cancelled
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/rate_limiter.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/models/CareTask.php';
require_once dirname(dirname(__DIR__)) . '/models/AuditLog.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Middleware\RateLimiter;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Models\CareTask;
use SmaMove\Models\AuditLog;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

// Enforce Patient Role (caregivers and professionals cannot approve/override)
$patientUser = RoleMiddleware::requirePatient();

$input = RequestValidator::validate([
    'task_id' => ['required', 'integer'],
    'action' => ['required', 'enum:approve,decline,pause,resume,cancel,discontinue']
]);

$taskId = (int)$input['task_id'];
$action = strtolower(trim((string)$input['action']));
$note = isset($input['note']) ? trim((string)$input['note']) : null;

try {
    $updatedTask = CareTask::respondToRecommendation($taskId, (int)$patientUser['id'], $action, $note);

    AuditLog::record(
        (int)$patientUser['id'],
        'care_recommendation',
        $taskId,
        "patient_{$action}_recommendation",
        json_encode([
            'recommendation_status' => $updatedTask['recommendation_status'] ?? null,
            'is_active' => $updatedTask['is_active'] ?? false
        ]),
        RateLimiter::getClientIp()
    );

    Response::success([
        'recommendation' => $updatedTask
    ], 'Care recommendation status updated.');
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\InvalidArgumentException $e) {
    Response::badRequest($e->getMessage());
} catch (\Throwable $e) {
    error_log("[Respond Care Recommendation Error] " . $e->getMessage());
    Response::serverError('Unable to update care recommendation.');
}
