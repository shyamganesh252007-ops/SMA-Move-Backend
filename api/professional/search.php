<?php
declare(strict_types=1);

/**
 * SMA-Move — Patient Identity-Aware Healthcare Professional Search
 *
 * GET /api/professional/search.php?q=...
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/models/PatientProfessionalAccess.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    Response::methodNotAllowed('Only GET requests are allowed.');
}

$patientUser = RoleMiddleware::requirePatient();
$query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

try {
    $results = PatientProfessionalAccess::searchProfessionals($query);
    Response::success([
        'professionals' => $results,
        'total_count' => count($results)
    ], 'Healthcare professional directory results retrieved.');
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Professional Search Error] " . $e->getMessage());
    Response::serverError('Unable to search healthcare professionals.');
}
