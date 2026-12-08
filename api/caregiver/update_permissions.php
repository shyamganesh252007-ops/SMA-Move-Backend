<?php
declare(strict_types=1);

/**
 * SMA-Move — Patient Update Caregiver Permissions Endpoint
 *
 * POST /api/caregiver/update_permissions.php
 *
 * Allows an authenticated patient to grant or revoke caregiver permissions
 * (including `can_schedule_care_tasks`, `can_edit_assistance`, `can_view_care_plan`)
 * on an approved relationship. Changes take effect immediately.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/middleware/rate_limiter.php';
require_once dirname(dirname(__DIR__)) . '/models/CaregiverRelationship.php';
require_once dirname(dirname(__DIR__)) . '/models/AuditLog.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Middleware\RateLimiter;
use SmaMove\Models\CaregiverRelationship;
use SmaMove\Models\AuditLog;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

$patientUser = RoleMiddleware::requirePatient();

$input = RequestValidator::validate([
    'relationship_id' => ['required', 'integer']
]);

$relationshipId = (int)$input['relationship_id'];

$permissions = [];
foreach (['can_view_care_plan', 'can_receive_summaries', 'can_edit_assistance', 'can_view_health_observations', 'can_assist_appointments', 'can_schedule_care_tasks'] as $key) {
    if (array_key_exists($key, $input)) {
        $permissions[$key] = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }
}

if (empty($permissions)) {
    Response::badRequest('At least one permission field must be provided.');
}

try {
    $updated = CaregiverRelationship::updatePermissions($relationshipId, (int)$patientUser['id'], $permissions);
    if (!$updated) {
        Response::notFound('Approved caregiver relationship not found for this patient.');
    }

    AuditLog::record(
        (int)$patientUser['id'],
        'caregiver_relationship',
        $relationshipId,
        'update_caregiver_permissions',
        json_encode($permissions),
        RateLimiter::getClientIp()
    );

    Response::success([
        'relationship_id' => $relationshipId,
        'permissions' => $permissions
    ], 'Caregiver permissions updated.');
} catch (\Throwable $e) {
    error_log("[Update Caregiver Permissions Error] " . $e->getMessage());
    Response::serverError('Unable to update caregiver permissions.');
}
