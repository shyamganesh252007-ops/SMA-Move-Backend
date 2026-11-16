<?php
declare(strict_types=1);

/**
 * SMA-Move — Appointment Details Endpoint
 *
 * GET /api/appointments/details.php?id=X
 *
 * Supplies detailed consultation info for the Android AppointmentDetailsScreen.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/models/Appointment.php';
require_once dirname(dirname(__DIR__)) . '/models/CaregiverRelationship.php';
require_once dirname(dirname(__DIR__)) . '/models/Consent.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Models\Appointment;
use SmaMove\Models\CaregiverRelationship;
use SmaMove\Models\Consent;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    Response::methodNotAllowed('Only GET requests are allowed.');
}

$user = AuthMiddleware::authenticate();
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    Response::badRequest('Valid appointment id is required.');
}

try {
    $appointment = Appointment::findById($id);

    if (!$appointment) {
        Response::notFound('Appointment not found.');
    }

    // Ownership & Access Control Check (IDOR prevention)
    if ($user['role'] === 'patient') {
        if ((int)$appointment['patient_user_id'] !== (int)$user['id']) {
            Response::forbidden('Access denied. You are not authorized to view this appointment.');
        }
    } elseif ($user['role'] === 'professional') {
        if ((int)$appointment['professional_user_id'] !== (int)$user['id']) {
            Response::forbidden('Access denied. You are not authorized to view this appointment.');
        }
    } elseif ($user['role'] === 'caregiver') {
        $patientId = (int)$appointment['patient_user_id'];
        $rel = CaregiverRelationship::findByPatientAndCaregiver($patientId, (int)$user['id']);
        if (!$rel || $rel['access_status'] !== 'approved' || empty($rel['can_receive_summaries'])) {
            Response::forbidden('Access denied. You are not authorized to view this patient\'s appointments.');
        }

        if (!Consent::isGranted($patientId, Consent::TYPE_CAREGIVER)) {
            Response::forbidden('Access denied. Patient caregiver sharing consent is not active.');
        }

        if (empty($rel['can_view_care_plan'])) {
            $appointment['preparation_notes'] = null;
        }
    } else {
        Response::forbidden('Access denied. Unauthorized role.');
    }

    // Force meeting_link = null for patients and caregivers (Phase 5.4 telehealth policy)
    if ($user['role'] !== 'professional') {
        $appointment['meeting_link'] = null;
    }

    Response::success($appointment, 'Appointment details retrieved successfully.');
} catch (\Throwable $e) {
    error_log("[Appointment Details Error] " . $e->getMessage());
    Response::serverError('Unable to retrieve appointment details.');
}
