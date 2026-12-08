<?php
declare(strict_types=1);

/**
 * SMA-Move — Delete Patient Medical Document Endpoint
 *
 * POST /api/documents/delete.php
 *
 * Permanently deletes an authorized patient medical document.
 * Strictly verifies patient ownership before deletion.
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

// Only patients may delete records from their private vault
$user = RoleMiddleware::requirePatient();
$patientUserId = (int)$user['id'];

$rawBody = json_decode((string)file_get_contents('php://input'), true);
$documentId = isset($rawBody['id']) ? (int)$rawBody['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);

if ($documentId <= 0) {
    Response::badRequest('Valid document id is required.');
}

try {
    $existing = PatientMedicalDocument::findById($documentId);
    if (!$existing) {
        Response::notFound('Document not found or already deleted.');
    }

    if ((int)$existing['patient_id'] !== $patientUserId) {
        Response::forbidden('Access denied. You do not own this document.');
    }

    $deleted = PatientMedicalDocument::delete($documentId, $patientUserId);
    if ($deleted) {
        Response::success(null, 'Medical document deleted successfully.');
    } else {
        Response::serverError('Unable to delete document.');
    }
} catch (\PDOException $e) {
    if (str_contains($e->getMessage(), "doesn't exist") || $e->getCode() === '42S02') {
        Response::error('Document deletion service is pending database migration (HTTP 501).', 501);
    }
    error_log("[Medical Document Delete Error] " . $e->getMessage());
    Response::serverError('Unable to delete document record.');
} catch (\Throwable $e) {
    error_log("[Medical Document Delete Error] " . $e->getMessage());
    Response::serverError('An unexpected error occurred during document deletion.');
}
