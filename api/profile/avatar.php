<?php
declare(strict_types=1);

/**
 * SMA-Move — Authenticated Profile Avatar Endpoint
 *
 * GET  /api/profile/avatar.php          - Retrieve active avatar metadata
 * GET  /api/profile/avatar.php?raw=1    - Authenticated binary image stream
 * POST /api/profile/avatar.php          - Upload / replace profile picture (multipart/form-data: avatar)
 * DELETE /api/profile/avatar.php        - Remove profile picture
 *
 * Supports Patient, Caregiver, and Healthcare Professional roles with strict
 * account isolation, server-side ownership enforcement, and private storage.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/services/AvatarService.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Services\AvatarService;
use SmaMove\Services\AvatarConflictException;
use SmaMove\Utils\Response;

// 1. Handle CORS preflight and headers
CorsMiddleware::handle();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// Allow method spoofing via _method or action parameter
if ($method === 'POST') {
    $spoofedMethod = strtoupper($_POST['_method'] ?? $_GET['_method'] ?? '');
    $action = strtolower($_GET['action'] ?? $_POST['action'] ?? '');
    if ($spoofedMethod === 'DELETE' || $action === 'delete') {
        $method = 'DELETE';
    }
}

if (!in_array($method, ['GET', 'POST', 'DELETE'], true)) {
    Response::methodNotAllowed('Only GET, POST, and DELETE requests are allowed.');
}

// 2. Enforce Bearer token authentication on all avatar operations
$authUser = AuthMiddleware::authenticate();

// Optional target user parameter for authorized caregiver/clinician viewing
$targetUserId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : null;

try {
    switch ($method) {
        case 'GET':
            // Check if requesting raw image binary stream
            $isRaw = isset($_GET['raw']) && (string)$_GET['raw'] === '1';
            $isDownload = isset($_GET['download']) && (string)$_GET['download'] === '1';

            if ($isRaw || $isDownload) {
                AvatarService::streamAvatar($authUser, $targetUserId);
            } else {
                $metadata = AvatarService::getMetadata($authUser, $targetUserId);
                Response::success($metadata, 'Profile avatar metadata retrieved.');
            }
            break;

        case 'POST':
            // Check for expected revision (conflict prevention) and force flag
            $expectedRevision = null;
            if (isset($_POST['expected_revision']) && $_POST['expected_revision'] !== '') {
                $expectedRevision = (int)$_POST['expected_revision'];
            } elseif (isset($_GET['expected_revision']) && $_GET['expected_revision'] !== '') {
                $expectedRevision = (int)$_GET['expected_revision'];
            }

            $force = false;
            if (isset($_POST['force']) && ($_POST['force'] === '1' || $_POST['force'] === 'true')) {
                $force = true;
            } elseif (isset($_GET['force']) && ($_GET['force'] === '1' || $_GET['force'] === 'true')) {
                $force = true;
            }

            // Upload or replace avatar (authenticated owner only)
            $metadata = AvatarService::uploadAvatar($authUser, $_FILES, $expectedRevision, $force);
            Response::success($metadata, 'Profile picture uploaded and synced successfully.');
            break;

        case 'DELETE':
            // Delete avatar (authenticated owner only)
            AvatarService::deleteAvatar($authUser);
            Response::success(null, 'Profile picture removed successfully.');
            break;
    }
} catch (AvatarConflictException $e) {
    Response::json(
        false,
        $e->getMessage(),
        [
            'conflict' => true,
            'server_revision' => $e->getServerRevision(),
            'client_expected_revision' => $e->getClientExpectedRevision(),
            'avatar_url' => 'profile/avatar.php?raw=1',
        ],
        409
    );
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log('[Profile Avatar Endpoint Error] ' . $e->getMessage());
    Response::serverError('Unable to process avatar request: ' . $e->getMessage());
}
