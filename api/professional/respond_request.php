<?php
declare(strict_types=1);

/**
 * SMA-Move — Healthcare Professional Respond to Patient Connection Request
 *
 * POST /api/professional/respond_request.php
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/models/PatientProfessionalAccess.php';
require_once dirname(dirname(__DIR__)) . '/models/ProfessionalProfile.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Models\ProfessionalProfile;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

$profUser = RoleMiddleware::requireProfessional();

if (!ProfessionalProfile::isVerified((int)$profUser['id'])) {
    Response::forbidden('Only verified healthcare professionals can accept patient connection requests.');
}

$input = RequestValidator::validate([
    'patient_user_id' => ['required', 'integer'],
    'action' => ['required', 'string']
]);

$patientUserId = (int)$input['patient_user_id'];
$action = strtolower(trim((string)$input['action']));

if (!in_array($action, ['accept', 'decline'], true)) {
    Response::badRequest("Invalid action: '{$action}'. Allowed actions are 'accept' or 'decline'.");
}

try {
    PatientProfessionalAccess::respondToRequest((int)$profUser['id'], $patientUserId, $action);
    Response::success(null, $action === 'accept' ? 'Patient connection request accepted.' : 'Patient connection request declined.');
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Professional Respond Request Error] " . $e->getMessage());
    Response::serverError('Unable to process connection request.');
}
