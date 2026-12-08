<?php
declare(strict_types=1);

/**
 * SMA-Move — Local Development Cleanup Script for Synthetic Demo Patient
 *
 * Safely removes ONLY the synthetic patient account (`patient.demo@smamove.test`)
 * and its dependent synthetic records (profile, consent, professional access,
 * care tasks, wellbeing journal entries, and auth tokens).
 *
 * Explicitly preserves:
 *  - Healthcare Professional demo account (`professional.demo@smamove.test`, user_id=655)
 *  - Real patient accounts (including Shyam, user_id=630)
 *  - Real patient-professional connections (including patient_professional_access.id=45)
 *
 * Usage (local development CLI only):
 *   C:\xampp\php\php.exe C:\xampp\htdocs\sma-move-backend\database\seeds\cleanup_synthetic_demo_patient.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: This cleanup script may only be executed from the local CLI.\n");
}

require_once dirname(__DIR__, 2) . '/config/config.php';
require_once dirname(__DIR__, 2) . '/config/database.php';

use SmaMove\Config\Database;

if (APP_ENV === 'production') {
    fwrite(STDERR, "Refused: Cleanup script cannot run when APP_ENV=production.\n");
    exit(1);
}

$targetEmail = 'patient.demo@smamove.test';
$pdo = Database::getConnection();

// 1. Locate and strictly verify the synthetic patient record
$userStmt = $pdo->prepare(
    "SELECT id, full_name, email, role, account_status
     FROM users
     WHERE email = :email AND role = 'patient'
     LIMIT 1"
);
$userStmt->execute([':email' => $targetEmail]);
$targetUser = $userStmt->fetch(PDO::FETCH_ASSOC);

if (!$targetUser) {
    fwrite(STDOUT, "No synthetic patient found with email '{$targetEmail}'. Nothing to delete.\n");
    exit(0);
}

$patUserId = (int)$targetUser['id'];
$fullName = (string)($targetUser['full_name'] ?? '');

if (!str_contains($fullName, '[SYNTHETIC]') && !str_contains($fullName, 'Aarav Demo Patient')) {
    fwrite(STDERR, "Aborted: Account {$patUserId} ('{$fullName}') does not carry synthetic demo markers.\n");
    exit(1);
}

// 2. Preview exact dependent records targeted for deletion
$countQuery = function (string $sql, array $params) use ($pdo): int {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int)$st->fetchColumn();
};

$journalCount = $countQuery("SELECT COUNT(*) FROM wellbeing_journal_entries WHERE patient_user_id = :uid", [':uid' => $patUserId]);
$taskCount    = $countQuery("SELECT COUNT(*) FROM care_tasks WHERE patient_user_id = :uid", [':uid' => $patUserId]);
$accessCount  = $countQuery("SELECT COUNT(*) FROM patient_professional_access WHERE patient_user_id = :uid", [':uid' => $patUserId]);
$consentCount = $countQuery("SELECT COUNT(*) FROM consents WHERE patient_user_id = :uid", [':uid' => $patUserId]);
$profileCount = $countQuery("SELECT COUNT(*) FROM patient_profiles WHERE user_id = :uid", [':uid' => $patUserId]);
$tokenCount   = $countQuery("SELECT COUNT(*) FROM auth_tokens WHERE user_id = :uid", [':uid' => $patUserId]);

// Verify preserved records
$profCheck = $pdo->query("SELECT id, email FROM users WHERE email = 'professional.demo@smamove.test' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$shyamConn = $pdo->query("SELECT id, patient_user_id, professional_user_id, access_status FROM patient_professional_access WHERE id = 45 LIMIT 1")->fetch(PDO::FETCH_ASSOC);

echo "=== SYNTHETIC DEMO PATIENT CLEANUP PREVIEW ===\n";
echo "Target Synthetic User:\n";
echo "  user_id : {$patUserId}\n";
echo "  name    : {$fullName}\n";
echo "  email   : {$targetUser['email']}\n";
echo "Dependent Records to Delete (scoped strictly to user_id={$patUserId}):\n";
echo "  wellbeing_journal_entries   : {$journalCount}\n";
echo "  care_tasks                  : {$taskCount}\n";
echo "  patient_professional_access : {$accessCount}\n";
echo "  consents                    : {$consentCount}\n";
echo "  patient_profiles            : {$profileCount}\n";
echo "  auth_tokens                 : {$tokenCount}\n";
echo "  users (row id={$patUserId}) : 1\n";
echo "Explicitly Preserved:\n";
echo "  Demo Professional : " . ($profCheck ? "id={$profCheck['id']} ({$profCheck['email']})" : "none") . "\n";
echo "  Shyam Connection  : " . ($shyamConn ? "access_id={$shyamConn['id']} (patient={$shyamConn['patient_user_id']}, prof={$shyamConn['professional_user_id']}, status={$shyamConn['access_status']})" : "none") . "\n";
echo "==============================================\n";
echo "Type DELETE to permanently remove ONLY synthetic patient user_id={$patUserId}: ";

$confirmation = fgets(STDIN);
if (!is_string($confirmation) || trim($confirmation) !== 'DELETE') {
    fwrite(STDOUT, "Cancelled: Confirmation not received. Database was not modified.\n");
    exit(0);
}

// 3. Execute transactional deletion in FK-safe dependency order
$pdo->beginTransaction();
try {
    $deleteSteps = [
        'wellbeing_journal_entries'   => "DELETE FROM wellbeing_journal_entries WHERE patient_user_id = :uid",
        'care_tasks'                  => "DELETE FROM care_tasks WHERE patient_user_id = :uid",
        'patient_professional_access' => "DELETE FROM patient_professional_access WHERE patient_user_id = :uid",
        'consents'                    => "DELETE FROM consents WHERE patient_user_id = :uid",
        'patient_profiles'            => "DELETE FROM patient_profiles WHERE user_id = :uid",
        'auth_tokens'                 => "DELETE FROM auth_tokens WHERE user_id = :uid",
        'users'                       => "DELETE FROM users WHERE id = :uid AND email = :email AND role = 'patient'",
    ];

    $deletedCounts = [];
    foreach ($deleteSteps as $table => $sql) {
        $st = $pdo->prepare($sql);
        $params = [':uid' => $patUserId];
        if ($table === 'users') {
            $params[':email'] = $targetEmail;
        }
        $st->execute($params);
        $deletedCounts[$table] = $st->rowCount();
    }

    $pdo->commit();

    echo "Cleanup completed successfully:\n";
    foreach ($deletedCounts as $table => $count) {
        echo "  {$table}: {$count} row(s) deleted\n";
    }
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Cleanup failed and was rolled back: " . $e->getMessage() . "\n");
    exit(1);
}
