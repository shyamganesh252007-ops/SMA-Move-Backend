<?php
declare(strict_types=1);

/**
 * SMA-Move — Upload Patient Medical Document Metadata Endpoint
 *
 * POST /api/documents/upload.php
 *
 * Stores medical record metadata submitted through Android Storage Access Framework.
 * Strictly enforces patient role and session-derived patient identity.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/role_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/models/PatientMedicalDocument.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Models\PatientMedicalDocument;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

// Only patients may upload to their private medical vault
$user = RoleMiddleware::requirePatient();
$patientUserId = (int)$user['id'];

$input = RequestValidator::validate([
    'title' => ['required', 'string', 'max:255'],
    'category' => ['required', 'string', 'max:50'],
    'file_name' => ['required', 'string', 'max:255'],
    'mime_type' => ['required', 'string', 'max:100'],
    'file_size_bytes' => ['required', 'integer']
]);

// Optional fields
$rawBody = RequestValidator::getJsonBody(false);
$input['document_date'] = $_POST['document_date'] ?? ($input['document_date'] ?? ($rawBody['document_date'] ?? null));
$input['notes'] = $_POST['notes'] ?? ($input['notes'] ?? ($rawBody['notes'] ?? null));

try {
    $document = PatientMedicalDocument::create($patientUserId, $input);
    Response::created([
        'document' => $document,
        'message' => 'Medical document saved to encrypted vault successfully.'
    ], 'Medical document uploaded successfully.');
} catch (\InvalidArgumentException $e) {
    Response::badRequest($e->getMessage());
} catch (\PDOException $e) {
    if (str_contains($e->getMessage(), "doesn't exist") || $e->getCode() === '42S02') {
        Response::error('Medical document upload is pending clinical database migration (HTTP 501). Your document was not uploaded.', 501);
    }
    error_log("[Medical Document Upload Error] " . $e->getMessage());
    Response::serverError('Unable to save document record to care server.');
} catch (\Throwable $e) {
    error_log("[Medical Document Upload Error] " . $e->getMessage());
    Response::serverError('An unexpected error occurred during document upload.');
}
