<?php
declare(strict_types=1);

/**
 * SMA-Move — Caregiver Incoming Invitations Endpoint
 *
 * GET /api/caregiver/incoming_invitations.php
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/services/CaregiverService.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Services\CaregiverService;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    Response::methodNotAllowed('Only GET requests are allowed.');
}

$caregiverUser = RoleMiddleware::requireCaregiver();

try {
    $invitations = CaregiverService::getIncomingInvitationsForCaregiver((int)$caregiverUser['id']);
    Response::success([
        'invitations' => $invitations,
        'total_count' => count($invitations)
    ], 'Incoming caregiver invitations retrieved.');
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Incoming Invitations Error] " . $e->getMessage());
    Response::serverError('Unable to retrieve incoming invitations.');
}
