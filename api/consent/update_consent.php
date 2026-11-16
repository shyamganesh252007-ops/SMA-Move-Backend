<?php
declare(strict_types=1);

/**
 * SMA-Move — Update Patient Consent Endpoint
 *
 * POST /api/consent/update_consent.php
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/services/PatientService.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';
require_once dirname(dirname(__DIR__)) . '/utils/rate_limiter.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Services\PatientService;
use SmaMove\Utils\Response;
use SmaMove\Utils\RateLimiter;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

// Enforce Patient Role
$patientUser = RoleMiddleware::requirePatient();

// Validate input
$input = RequestValidator::validate([
    'consent_type' => ['required', 'enum:camera_tracking,caregiver_sharing,clinical_sharing'],
    'is_granted' => ['required', 'boolean']
]);

$version = $input['consent_version'] ?? '1.0.0';
$ip = RateLimiter::getClientIp();

try {
    $consents = PatientService::updateConsent(
        $patientUser['id'],
        $input['consent_type'],
        (bool)$input['is_granted'],
        $version,
        $ip
    );
    Response::success($consents, "Consent preference for '{$input['consent_type']}' updated successfully.");
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Update Consent Error] " . $e->getMessage());
    Response::serverError('Unable to update consent preferences.');
}
