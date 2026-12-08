<?php
declare(strict_types=1);

/**
 * SMA-Move — Professional Document Verification Upload Endpoint
 *
 * POST /api/professional/upload_document.php
 * Multipart form-data:
 *   - document_type: council_registration | government_id | institutional_id | other
 *   - document: uploaded file (PDF, PNG, JPG, up to 5MB)
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/services/ProfessionalService.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Services\ProfessionalService;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

// Enforce Professional Role
$profUser = RoleMiddleware::requireProfessional();

$documentType = trim($_POST['document_type'] ?? '');
if ($documentType === '') {
    Response::error('document_type parameter is required.', 422);
}

if (!isset($_FILES['document'])) {
    Response::error('document file parameter is required.', 422);
}

try {
    $result = ProfessionalService::uploadVerificationDocument($profUser['id'], $_FILES['document'], $documentType);
    Response::created($result, $result['message']);
} catch (\RuntimeException $e) {
    Response::error($e->getMessage(), $e->getCode() ?: 400);
} catch (\Throwable $e) {
    error_log("[Professional Document Upload Error] " . $e->getMessage());
    Response::serverError('Unable to process document upload.');
}
