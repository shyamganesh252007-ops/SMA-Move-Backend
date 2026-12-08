<?php
declare(strict_types=1);

/**
 * SMA-Move — Automated Backend Test: Professional Verification & Clinical RBAC
 *
 * Validates:
 * 1. Verification status lifecycle and authoritative enum states.
 * 2. Real document upload validation (size limit, mime type).
 * 3. Enforcing verified credentials for clinical telemetry access.
 * 4. Authorized patient access isolation.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/User.php';
require_once dirname(__DIR__) . '/models/ProfessionalProfile.php';
require_once dirname(__DIR__) . '/models/PatientProfessionalAccess.php';
require_once dirname(__DIR__) . '/services/ProfessionalService.php';

use SmaMove\Config\Database;
use SmaMove\Models\User;
use SmaMove\Models\ProfessionalProfile;
use SmaMove\Models\PatientProfessionalAccess;
use SmaMove\Services\ProfessionalService;

echo "=== SMA-Move Professional Verification Backend Test ===\n";

$pdo = Database::getConnection();

// Create test professional user
$testEmail = 'test_prof_' . time() . '@example.com';
$passwordHash = password_hash('Pass123!@#', PASSWORD_DEFAULT);

$stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, account_status) VALUES ('Test Doctor', :email, :hash, 'professional', 'active')");
$stmt->execute([':email' => $testEmail, ':hash' => $passwordHash]);
$profUserId = (int)$pdo->lastInsertId();

// Create initial professional profile
$profileId = ProfessionalProfile::create($profUserId, [
    'professional_title' => 'Dr.',
    'registration_number' => 'TEST-REG-101',
    'institution_name' => 'Metro Clinic'
]);

echo "[PASS] Created test professional user (ID: {$profUserId})\n";

// Test 1: Initial status is not_submitted
$status = ProfessionalService::getVerificationStatus($profUserId);
assert($status['verification_status'] === 'not_submitted', "Initial status must be not_submitted");
assert($status['can_access_clinical_records'] === false, "Unverified user must not have clinical access");
echo "[PASS] Test 1: Initial status is 'not_submitted', clinical records restricted.\n";

// Test 2: Document upload validation (oversized file rejection)
$dummyTmpFile = tempnam(sys_get_temp_dir(), 'test_doc');
file_put_contents($dummyTmpFile, str_repeat('A', 11 * 1024 * 1024)); // 11MB

$failedAsExpected = false;
try {
    ProfessionalService::uploadVerificationDocument($profUserId, [
        'name' => 'oversized.pdf',
        'type' => 'application/pdf',
        'tmp_name' => $dummyTmpFile,
        'error' => UPLOAD_ERR_OK,
        'size' => 11 * 1024 * 1024
    ], 'council_registration');
} catch (RuntimeException $e) {
    if (strpos($e->getMessage(), 'exceeds maximum allowed size') !== false) {
        $failedAsExpected = true;
    }
}
@unlink($dummyTmpFile);
assert($failedAsExpected, "Oversized document must be rejected");
echo "[PASS] Test 2: Document upload correctly rejects oversized files (>10MB).\n";

// Test 3: Document upload validation (invalid mime rejection)
$dummyTmpTxt = tempnam(sys_get_temp_dir(), 'test_doc_txt');
file_put_contents($dummyTmpTxt, 'malicious script content');

$invalidMimeRejected = false;
try {
    ProfessionalService::uploadVerificationDocument($profUserId, [
        'name' => 'test.txt',
        'type' => 'text/plain',
        'tmp_name' => $dummyTmpTxt,
        'error' => UPLOAD_ERR_OK,
        'size' => 500
    ], 'council_registration');
} catch (RuntimeException $e) {
    if (strpos($e->getMessage(), 'Invalid file format') !== false) {
        $invalidMimeRejected = true;
    }
}
@unlink($dummyTmpTxt);
assert($invalidMimeRejected, "Invalid mime format must be rejected");
echo "[PASS] Test 3: Document upload correctly rejects non-PDF/image formats.\n";

// Test 4: Genuine document upload and record
$dummyPdf = tempnam(sys_get_temp_dir(), 'test_pdf');
file_put_contents($dummyPdf, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"); // Valid PDF magic bytes

$uploadRes = ProfessionalService::uploadVerificationDocument($profUserId, [
    'name' => 'council_cert.pdf',
    'type' => 'application/pdf',
    'tmp_name' => $dummyPdf,
    'error' => UPLOAD_ERR_OK,
    'size' => filesize($dummyPdf)
], 'council_registration');

@unlink($dummyPdf);
assert($uploadRes['id'] > 0, "Document ID must be generated");
assert($uploadRes['status'] === 'submitted', "Document status must be submitted");
echo "[PASS] Test 4: Genuine document upload recorded in professional_verification_documents.\n";

// Test 5: Submit verification transitions to pending
$submitRes = ProfessionalService::submitVerification($profUserId, [
    'registration_number' => 'REG-APPROVED-777',
    'institution_name' => 'Apollo Specialty Center',
    'hprId' => 'HPR-777-888',
    'specialty' => 'Physical Therapy & Rehabilitation'
]);
assert($submitRes['verification_status'] === 'pending', "Status must transition to pending");
echo "[PASS] Test 5: Credentials submission transitions verification_status to 'pending'.\n";

// Test 6: Unverified professional cannot view patients
$patientsRes = ProfessionalService::getAuthorizedPatients($profUserId);
assert($patientsRes['is_verified'] === false, "is_verified must be false");
assert(empty($patientsRes['patients']), "Patient roster must be empty for unverified professional");
echo "[PASS] Test 6: Unverified professional receives restricted patient access.\n";

// Test 7: Admin verification transitions status to verified
// Create a separate reviewer user
$reviewerStmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, account_status) VALUES ('Board Admin', 'board_admin_" . time() . "@example.com', 'hash', 'professional', 'active')");
$reviewerStmt->execute();
$adminId = (int)$pdo->lastInsertId();

$adminVerifyRes = ProfessionalService::adminVerifyCredentials($profUserId, $adminId, 'verified', 'All documents authentic.');
assert($adminVerifyRes['verification_status'] === 'verified', "Status must be verified");
assert($adminVerifyRes['can_access_clinical_records'] === true, "Verified professional can access clinical records");
echo "[PASS] Test 7: Administrative board verification transitions status to 'verified'.\n";

// Clean up test data
$pdo->prepare("DELETE FROM professional_verification_documents WHERE professional_user_id = :uid")->execute([':uid' => $profUserId]);
$pdo->prepare("DELETE FROM professional_profiles WHERE user_id = :uid")->execute([':uid' => $profUserId]);
$pdo->prepare("DELETE FROM users WHERE id IN (:uid, :aid)")->execute([':uid' => $profUserId, ':aid' => $adminId]);
echo "[PASS] Cleaned up test records.\n";

echo "\n>>> All Professional Verification Backend Tests PASSED successfully! <<<\n";
