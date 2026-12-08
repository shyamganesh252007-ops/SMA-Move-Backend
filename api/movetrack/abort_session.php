<?php
declare(strict_types=1);

/**
 * SMA-Move — Abort MoveTrack Session Endpoint
 *
 * POST /api/movetrack/abort_session.php
 *
 * Reconciles an in-progress session to aborted status.
 * Prevents orphan sessions and preserves data integrity without fabricating metrics.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/models/MoveTrackSession.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Models\MoveTrackSession;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

$user = AuthMiddleware::authenticate();

if ($user['role'] !== 'patient') {
    Response::forbidden('Only patients can reconcile their MoveTrack sessions.');
}

$rules = [
    'session_uuid' => ['required', 'string']
];

$input = RequestValidator::validate($rules);
$sessionUuid = (string)$input['session_uuid'];
$rawBody = RequestValidator::getJsonBody(false);
$reason = isset($rawBody['reason']) ? (string)$rawBody['reason'] : 'cancelled';

try {
    $aborted = MoveTrackSession::abortSession($sessionUuid, (int)$user['id'], $reason);
    Response::success($aborted, 'MoveTrack session reconciled as aborted.');
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Abort MoveTrack Session Error] " . $e->getMessage());
    Response::serverError('Unable to reconcile MoveTrack session.');
}
