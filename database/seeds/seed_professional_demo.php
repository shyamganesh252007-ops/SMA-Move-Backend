<?php
declare(strict_types=1);

/**
 * SMA-Move — Local Development Healthcare Professional Demo Seed Script
 *
 * Provisions ONLY the synthetic Healthcare Professional DEMO / SANDBOX account:
 *  - Name: Dr. Arjun Mehta (DEMO)
 *  - Email: professional.demo@smamove.test
 *  - Institution: SMA-Move Demo Medical Centre
 *  - Department/Specialty: Rehabilitation Medicine (DEMO / SANDBOX)
 *  - No fabricated council registration numbers, NMR ID, HPR ID, or documents.
 *
 * Does NOT create synthetic patients, consents, relationships, care tasks, or journals.
 *
 * Usage (local development CLI only):
 *   set SMA_DEMO_PASSWORD=YourLocalDevPassword
 *   C:\xampp\php\php.exe database\seeds\seed_professional_demo.php
 *   (or pass --password=YourLocalDevPassword)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: This seed script may only be executed from the local CLI.\n");
}

require_once dirname(__DIR__, 2) . '/config/config.php';
require_once dirname(__DIR__, 2) . '/config/database.php';

use SmaMove\Config\Database;

if (APP_ENV === 'production') {
    fwrite(STDERR, "Refused: Demo seed script cannot run when APP_ENV=production.\n");
    exit(1);
}

// Resolve demo password securely from CLI flag, environment variable, or interactive prompt
$demoPassword = null;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--password=')) {
        $demoPassword = substr($arg, strlen('--password='));
        break;
    }
}
if ($demoPassword === null || $demoPassword === '') {
    $envPass = getenv('SMA_DEMO_PASSWORD');
    if (is_string($envPass) && $envPass !== '') {
        $demoPassword = $envPass;
    }
}
if ($demoPassword === null || $demoPassword === '') {
    fwrite(STDOUT, "Enter a local development password for the professional demo account (min 8 chars): ");
    $line = fgets(STDIN);
    $demoPassword = is_string($line) ? trim($line) : '';
}

if (strlen($demoPassword) < 8) {
    fwrite(STDERR, "Error: Demo password must be at least 8 characters.\n");
    exit(1);
}

$pdo = Database::getConnection();
$pdo->beginTransaction();

try {
    $passwordHash = password_hash($demoPassword, PASSWORD_BCRYPT);

    // 1. Upsert Synthetic Healthcare Professional Demo User
    $profEmail = 'professional.demo@smamove.test';
    $profName = 'Dr. Arjun Mehta (DEMO)';

    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
    $stmt->execute([':email' => $profEmail]);
    $profUserId = (int)($stmt->fetchColumn() ?: 0);

    if ($profUserId === 0) {
        $ins = $pdo->prepare(
            "INSERT INTO users (full_name, email, password_hash, role, account_status, email_verified_at)
             VALUES (:name, :email, :hash, 'professional', 'active', NOW())"
        );
        $ins->execute([
            ':name' => $profName,
            ':email' => $profEmail,
            ':hash' => $passwordHash,
        ]);
        $profUserId = (int)$pdo->lastInsertId();
    } else {
        $upd = $pdo->prepare(
            "UPDATE users
             SET full_name = :name, password_hash = :hash, role = 'professional',
                 account_status = 'active', email_verified_at = COALESCE(email_verified_at, NOW())
             WHERE id = :id"
        );
        $upd->execute([
            ':name' => $profName,
            ':hash' => $passwordHash,
            ':id' => $profUserId,
        ]);
    }

    // 2. Upsert Professional Profile marked explicitly as DEMO / SANDBOX (no fabricated credentials)
    $profCheck = $pdo->prepare("SELECT id FROM professional_profiles WHERE user_id = :uid LIMIT 1");
    $profCheck->execute([':uid' => $profUserId]);
    $profProfileId = (int)($profCheck->fetchColumn() ?: 0);

    $demoTitle = 'DEMO / SANDBOX — Rehabilitation Medicine';
    $demoQualification = 'Sandbox Demo Profile (Not a Licensed Clinician)';
    $demoCategory = 'other';
    $demoInstitution = 'SMA-Move Demo Medical Centre';
    $demoSpecialty = 'Rehabilitation Medicine (DEMO / SANDBOX)';
    $demoNotes = 'DEMO / SANDBOX account provisioned for local presentation only. Not a legally verified medical practitioner.';

    if ($profProfileId === 0) {
        $insProf = $pdo->prepare(
            "INSERT INTO professional_profiles (
                user_id, professional_title, qualification, profession_category,
                registration_number, council_name, state_jurisdiction, hpr_id, nmr_id,
                institution_name, specialty, verification_status, verification_notes, verified_at
            ) VALUES (
                :uid, :title, :qual, :cat,
                NULL, NULL, NULL, NULL, NULL,
                :inst, :spec, 'verified', :notes, NOW()
            )"
        );
        $insProf->execute([
            ':uid' => $profUserId,
            ':title' => $demoTitle,
            ':qual' => $demoQualification,
            ':cat' => $demoCategory,
            ':inst' => $demoInstitution,
            ':spec' => $demoSpecialty,
            ':notes' => $demoNotes,
        ]);
    } else {
        $updProf = $pdo->prepare(
            "UPDATE professional_profiles
             SET professional_title = :title,
                 qualification = :qual,
                 profession_category = :cat,
                 registration_number = NULL,
                 council_name = NULL,
                 state_jurisdiction = NULL,
                 hpr_id = NULL,
                 nmr_id = NULL,
                 institution_name = :inst,
                 specialty = :spec,
                 verification_status = 'verified',
                 verification_notes = :notes,
                 verified_at = COALESCE(verified_at, NOW())
             WHERE user_id = :uid"
        );
        $updProf->execute([
            ':title' => $demoTitle,
            ':qual' => $demoQualification,
            ':cat' => $demoCategory,
            ':inst' => $demoInstitution,
            ':spec' => $demoSpecialty,
            ':notes' => $demoNotes,
            ':uid' => $profUserId,
        ]);
    }

    $pdo->commit();

    echo "Seeded local-development Healthcare Professional DEMO / SANDBOX account successfully:\n";
    echo "  Professional Demo Email : {$profEmail} (user_id={$profUserId})\n";
    echo "  Note: Real patient accounts, relationships, and consents were not modified.\n";
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Seed failed: " . $e->getMessage() . "\n");
    exit(1);
}
