<?php
declare(strict_types=1);

/**
 * SMA-Move — Caregiver Access Request Endpoint
 *
 * POST /api/caregiver/request_access.php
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

// SEC-04: Dual-Tier Rate Limiting for Caregiver Invitation Submission
$ip = RateLimiter::getClientIp();
$windowSeconds = (int)env('RATE_LIMIT_INVITE_WINDOW', 900); // 15 minutes
$maxAccountAttempts = (int)env('RATE_LIMIT_INVITE_ACCOUNT_ATTEMPTS', 5);
$maxIpAttempts = (int)env('RATE_LIMIT_INVITE_IP_ATTEMPTS', 15);

$accountRateKey = 'caregiver_invite_user:' . $caregiverUser['id'];
$ipRateKey = $ip . ':caregiver_invite_ip';

if (RateLimiter::isExceeded($accountRateKey, 'caregiver_invite_user', $maxAccountAttempts, $windowSeconds)) {
    Response::tooManyRequests('Too many invitation code attempts for this account. Please wait 15 minutes before retrying.');
}

if (RateLimiter::isExceeded($ipRateKey, 'caregiver_invite_ip', $maxIpAttempts, $windowSeconds)) {
    Response::tooManyRequests('Too many invitation code attempts from this network. Please wait 15 minutes before retrying.');
}

RateLimiter::hit($accountRateKey, 'caregiver_invite_user', $windowSeconds);
RateLimiter::hit($ipRateKey, 'caregiver_invite_ip', $windowSeconds);

// Validate input rules
$input = RequestValidator::validate([
    'invitation_code' => ['required']
]);

try {
    $relationType = $input['relationship_type'] ?? 'Primary Family Caregiver';
    $result = CaregiverService::requestAccessByCode(
        $caregiverUser['id'],
        $input['invitation_code'],
        $relationType
    );
    Response::success($result, $result['notice']);
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Caregiver Request Access Error] " . $e->getMessage());
    Response::serverError('Unable to process access request.');
}
