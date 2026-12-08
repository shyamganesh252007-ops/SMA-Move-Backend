<?php
declare(strict_types=1);

/**
 * SMA-Move — Patient Authorize Healthcare Professional Endpoint
 *
 * POST /api/professional/authorize_patient.php
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/services/PatientService.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Services\PatientService;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

// Enforce Patient Role
$patientUser = RoleMiddleware::requirePatient();

// Validate input
$input = RequestValidator::validate([
    'professional_user_id' => ['required', 'integer']
]);

$profId = (int)$input['professional_user_id'];
$scope = $input['clinical_scope'] ?? 'Physical Therapy & Respiratory Monitoring';
$action = isset($input['action']) ? strtolower(trim((string)$input['action'])) : 'authorize';

if (!in_array($action, ['authorize', 'request', 'revoke'], true)) {
    Response::badRequest("Invalid action: '{$action}'. Allowed actions are 'authorize', 'request', or 'revoke'.");
}
$clinicalNotes = !empty($input['clinical_notes_access']) && filter_var($input['clinical_notes_access'], FILTER_VALIDATE_BOOLEAN);
$carePlanManage = !empty($input['care_plan_manage_access']) && filter_var($input['care_plan_manage_access'], FILTER_VALIDATE_BOOLEAN);
$reason = isset($input['reason']) ? trim((string)$input['reason']) : null;

try {
    if ($action === 'revoke') {
        PatientService::revokeProfessional($patientUser['id'], $profId, $reason);
        Response::success(null, 'Healthcare professional clinical access revoked.');
    } elseif ($action === 'request') {
        \SmaMove\Models\PatientProfessionalAccess::requestConnection($patientUser['id'], $profId, $scope);
        Response::success(null, 'Connection request sent to healthcare professional.');
    } else {
        PatientService::authorizeProfessional(
            $patientUser['id'],
            $profId,
            $scope,
            $clinicalNotes,
            $carePlanManage
        );
        Response::success(null, 'Healthcare professional authorized for clinical monitoring.');
    }
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Authorize Professional Error] " . $e->getMessage());
    Response::serverError('Unable to authorize healthcare professional.');
}
