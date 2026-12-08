<?php
declare(strict_types=1);

/**
 * SMA-Move — Caregiver Validate Invitation Code Endpoint
 *
 * POST /api/caregiver/validate_invitation.php
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/services/CaregiverService.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';
require_once dirname(dirname(__DIR__)) . '/utils/rate_limiter.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Services\CaregiverService;
use SmaMove\Utils\Response;
use SmaMove\Utils\RateLimiter;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

// Enforce Caregiver Role
$caregiverUser = RoleMiddleware::requireCaregiver();

// Rate limiting for code validation (prevents enumeration)
$ip = RateLimiter::getClientIp();
$windowSeconds = 900; // 15 minutes
$maxAttempts = 15;
$rateKey = 'validate_invitation:' . $caregiverUser['id'];

if (RateLimiter::isExceeded($rateKey, 'validate_invitation', $maxAttempts, $windowSeconds)) {
    Response::tooManyRequests('Too many invitation validation attempts. Please wait 15 minutes before retrying.');
}

RateLimiter::hit($rateKey, 'validate_invitation', $windowSeconds);

$input = RequestValidator::validate([
    'invitation_code' => ['required']
]);

try {
    $preview = CaregiverService::validateInvitation(
        (int)$caregiverUser['id'],
        (string)$input['invitation_code']
    );
    Response::success($preview, 'Invitation code is valid.');
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Validate Invitation Error] " . $e->getMessage());
    Response::serverError('Unable to validate invitation code.');
}
