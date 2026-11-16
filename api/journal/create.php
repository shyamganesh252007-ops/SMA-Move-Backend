<?php
declare(strict_types=1);

/**
 * SMA-Move — Create Wellbeing Check-in Endpoint
 *
 * POST /api/journal/create.php
 *
 * Saves daily wellbeing metrics: mood, comfort, fatigue, and assistance requests.
 * Supplies data from the Android WellbeingJournalScreen and WellbeingJournalSymptomScreen.
 */

require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/middleware/cors.php';
require_once dirname(dirname(__DIR__)) . '/middleware/auth_middleware.php';
require_once dirname(dirname(__DIR__)) . '/middleware/request_validation.php';
require_once dirname(dirname(__DIR__)) . '/models/WellbeingJournal.php';
require_once dirname(dirname(__DIR__)) . '/models/CaregiverRelationship.php';
require_once dirname(dirname(__DIR__)) . '/utils/response.php';

use SmaMove\Middleware\CorsMiddleware;
use SmaMove\Middleware\AuthMiddleware;
use SmaMove\Middleware\RequestValidator;
use SmaMove\Models\WellbeingJournal;
use SmaMove\Models\CaregiverRelationship;
use SmaMove\Utils\Response;

CorsMiddleware::handle();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::methodNotAllowed('Only POST requests are allowed.');
}

$user = AuthMiddleware::authenticate();

$input = RequestValidator::validate([
    'mood' => ['required', 'string', 'max:50'],
    'comfort_level' => ['required', 'string', 'max:50']
]);

// Caregiver assistance check-ins deferred pending Phase 8.2 schema update
if ($user['role'] !== 'patient') {
    Response::forbidden('Wellbeing check-ins must be self-reported by the patient. Caregiver assistance logging is deferred pending dedicated data model update.');
}

$patientUserId = (int)$user['id'];

try {
    $entryId = WellbeingJournal::create($patientUserId, $input);
    $latest = WellbeingJournal::getLatest($patientUserId);

    Response::created([
        'entry' => $latest,
        'confirmation' => 'Wellbeing check-in saved successfully.'
    ], 'Wellbeing check-in logged successfully.');
} catch (\Throwable $e) {
    error_log("[Create Wellbeing Error] " . $e->getMessage());
    Response::serverError('Unable to save wellbeing check-in.');
}
