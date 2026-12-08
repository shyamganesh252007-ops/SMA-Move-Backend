<?php
declare(strict_types=1);

/**
 * SMA-Move — Care Task & Protocol Model
 *
 * Manages patient care plan tasks, caregiver-scheduled tasks, recurring schedules,
 * two-way assistance requests, occurrence completions, and activity history.
 */

namespace SmaMove\Models;

require_once dirname(__DIR__) . '/config/database.php';

use SmaMove\Config\Database;
use PDO;

class CareTask
{
    private static ?bool $hasMigration019 = null;
    private static ?bool $hasMigration020 = null;

    public static function hasSchedulingSchema(?PDO $pdo = null): bool
    {
        if (self::$hasMigration019 !== null) {
            return self::$hasMigration019;
        }
        $pdo = $pdo ?? Database::getConnection();
        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE()
                   AND table_name = 'care_tasks'
                   AND column_name = 'schedule_type'"
            );
            $stmt->execute();
            self::$hasMigration019 = ((int)$stmt->fetchColumn()) > 0;
        } catch (\Throwable $e) {
            self::$hasMigration019 = false;
        }
        return self::$hasMigration019;
    }

    public static function hasRecommendationSchema(?PDO $pdo = null): bool
    {
        if (self::$hasMigration020 !== null) {
            return self::$hasMigration020;
        }
        $pdo = $pdo ?? Database::getConnection();
        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE()
                   AND table_name = 'care_tasks'
                   AND column_name = 'recommendation_status'"
            );
            $stmt->execute();
            self::$hasMigration020 = ((int)$stmt->fetchColumn()) > 0;
        } catch (\Throwable $e) {
            self::$hasMigration020 = false;
        }
        return self::$hasMigration020;
    }

    /**
     * Retrieve all active care tasks matching a specific date, including steps and occurrence status.
     */
    public static function findTasksForPatient(int $patientUserId, string $date): array
    {
        $pdo = Database::getConnection();
        $has019 = self::hasSchedulingSchema($pdo);

        if ($has019) {
            $has020 = self::hasRecommendationSchema($pdo);
            $recCols = $has020 ? "ct.recommendation_status, ct.safety_instructions, ct.responded_at," : "";
            $isoDay = (string)date('N', strtotime($date)); // 1 (Mon) .. 7 (Sun)
            $sql = "SELECT ct.id,
                           ct.patient_user_id,
                           ct.created_by_user_id,
                           ct.created_by_role,
                           ct.task_source,
                           {$recCols}
                           ct.title,
                           ct.description,
                           ct.category,
                           ct.duration_text,
                           ct.scheduled_time,
                           ct.schedule_type,
                           ct.scheduled_date,
                           ct.recurrence_days,
                           ct.reminder_enabled,
                           ct.reminder_minutes_before,
                           ct.prescribed_by,
                           ct.is_active,
                           COALESCE(ptc.is_completed, 0) AS is_completed,
                           COALESCE(ptc.occurrence_status, CASE WHEN COALESCE(ptc.is_completed, 0) = 1 THEN 'completed' ELSE 'pending' END) AS occurrence_status,
                           ptc.completed_at,
                           ptc.notes AS completion_notes,
                           ptc.assistance_note,
                           ptc.assistance_provider_note,
                           ptc.skip_reason,
                           ptc.postponed_to_date
                    FROM care_tasks ct
                    LEFT JOIN patient_task_completions ptc
                           ON ptc.task_id = ct.id
                          AND ptc.patient_user_id = :puid_comp
                          AND ptc.completed_date = :cdate
                    WHERE (ct.patient_user_id = :puid OR ct.patient_user_id IS NULL)
                      AND ct.is_active = 1
                      AND (
                            (ct.schedule_type = 'daily' AND (ct.scheduled_date IS NULL OR ct.scheduled_date <= :cdate_daily))
                            OR (ct.schedule_type = 'one_time' AND ct.scheduled_date = :cdate_once)
                            OR (ct.schedule_type = 'weekly'
                                AND (ct.scheduled_date IS NULL OR ct.scheduled_date <= :cdate_weekly)
                                AND FIND_IN_SET(:iso_day, COALESCE(ct.recurrence_days, '')) > 0)
                            OR ptc.postponed_to_date = :cdate_postponed
                          )
                    ORDER BY ct.scheduled_time ASC, ct.id ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':puid' => $patientUserId,
                ':puid_comp' => $patientUserId,
                ':cdate' => $date,
                ':cdate_daily' => $date,
                ':cdate_once' => $date,
                ':cdate_weekly' => $date,
                ':iso_day' => $isoDay,
                ':cdate_postponed' => $date
            ]);
        } else {
            $sql = "SELECT ct.id,
                           ct.patient_user_id,
                           ct.title,
                           ct.description,
                           ct.category,
                           ct.duration_text,
                           ct.scheduled_time,
                           ct.prescribed_by,
                           ct.is_active,
                           COALESCE(ptc.is_completed, 0) AS is_completed,
                           ptc.completed_at,
                           ptc.notes AS completion_notes
                    FROM care_tasks ct
                    LEFT JOIN patient_task_completions ptc
                           ON ptc.task_id = ct.id
                          AND ptc.patient_user_id = :puid_comp
                          AND ptc.completed_date = :cdate
                    WHERE (ct.patient_user_id = :puid OR ct.patient_user_id IS NULL)
                      AND ct.is_active = 1
                    ORDER BY ct.scheduled_time ASC, ct.id ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':puid' => $patientUserId,
                ':puid_comp' => $patientUserId,
                ':cdate' => $date
            ]);
        }

        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($tasks)) {
            return [];
        }

        $taskIds = array_column($tasks, 'id');
        $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
        $stepsStmt = $pdo->prepare(
            "SELECT id, task_id, step_number, title, instruction
             FROM care_task_steps
             WHERE task_id IN ($placeholders)
             ORDER BY task_id ASC, step_number ASC"
        );
        $stepsStmt->execute($taskIds);
        $allSteps = $stepsStmt->fetchAll(PDO::FETCH_ASSOC);

        $stepsByTask = [];
        foreach ($allSteps as $step) {
            $tId = (int)$step['task_id'];
            $stepsByTask[$tId][] = [
                'id' => (int)$step['id'],
                'step_number' => (int)$step['step_number'],
                'title' => $step['title'],
                'instruction' => $step['instruction']
            ];
        }

        foreach ($tasks as &$task) {
            $task = self::normalizeTaskRow($task, $stepsByTask[(int)$task['id']] ?? [], $date);
        }
        unset($task);

        return $tasks;
    }

    /**
     * Retrieve upcoming scheduled occurrences for the next N days (excluding today).
     */
    public static function findUpcomingTasksForPatient(int $patientUserId, string $fromDate, int $days = 7): array
    {
        if (!self::hasSchedulingSchema()) {
            return [];
        }
        $upcoming = [];
        $seen = [];
        $baseTs = strtotime($fromDate);
        for ($offset = 1; $offset <= $days; $offset++) {
            $d = date('Y-m-d', strtotime("+{$offset} day", $baseTs));
            $dayTasks = self::findTasksForPatient($patientUserId, $d);
            foreach ($dayTasks as $t) {
                $key = $t['id'] . '_' . $d;
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $t['occurrence_date'] = $d;
                    $upcoming[] = $t;
                }
            }
        }
        return $upcoming;
    }

    /**
     * Retrieve all pending assistance requests for a patient.
     */
    public static function findAssistanceRequestsForPatient(int $patientUserId): array
    {
        if (!self::hasSchedulingSchema()) {
            return [];
        }
        $pdo = Database::getConnection();
        $sql = "SELECT ct.id,
                       ct.patient_user_id,
                       ct.created_by_user_id,
                       ct.created_by_role,
                       ct.task_source,
                       ct.title,
                       ct.description,
                       ct.category,
                       ct.duration_text,
                       ct.scheduled_time,
                       ct.schedule_type,
                       ct.scheduled_date,
                       ct.recurrence_days,
                       ct.reminder_enabled,
                       ct.reminder_minutes_before,
                       ct.prescribed_by,
                       ct.is_active,
                       ptc.completed_date AS occurrence_date,
                       ptc.is_completed,
                       ptc.occurrence_status,
                       ptc.completed_at,
                       ptc.notes AS completion_notes,
                       ptc.assistance_note,
                       ptc.assistance_requested_at,
                       ptc.assistance_provider_note,
                       ptc.skip_reason,
                       ptc.postponed_to_date
                FROM patient_task_completions ptc
                INNER JOIN care_tasks ct ON ct.id = ptc.task_id
                WHERE ptc.patient_user_id = :puid
                  AND ptc.occurrence_status = 'needs_assistance'
                ORDER BY ptc.assistance_requested_at DESC, ptc.completed_date DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':puid' => $patientUserId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function ($row) {
            return self::normalizeTaskRow($row, [], $row['occurrence_date'] ?? date('Y-m-d'));
        }, $rows);
    }

    /**
     * Get detailed task information by ID.
     */
    public static function findById(int $taskId, int $patientUserId, string $date): ?array
    {
        $pdo = Database::getConnection();
        $has019 = self::hasSchedulingSchema($pdo);
        $has020 = self::hasRecommendationSchema($pdo);

        $recCols = $has020 ? "ct.recommendation_status, ct.safety_instructions, ct.responded_at," : "";
        $extraCols = $has019
            ? "ct.created_by_user_id, ct.created_by_role, ct.task_source, {$recCols} ct.schedule_type, ct.scheduled_date, ct.recurrence_days, ct.reminder_enabled, ct.reminder_minutes_before,
               COALESCE(ptc.occurrence_status, CASE WHEN COALESCE(ptc.is_completed, 0) = 1 THEN 'completed' ELSE 'pending' END) AS occurrence_status,
               ptc.assistance_note, ptc.assistance_provider_note, ptc.skip_reason, ptc.postponed_to_date, ptc.updated_by_role,"
            : "";

        $sql = "SELECT ct.id,
                       ct.patient_user_id,
                       ct.title,
                       ct.description,
                       ct.category,
                       ct.duration_text,
                       ct.scheduled_time,
                       ct.prescribed_by,
                       ct.is_active,
                       {$extraCols}
                       COALESCE(ptc.is_completed, 0) AS is_completed,
                       ptc.completed_at,
                       ptc.notes AS completion_notes
                FROM care_tasks ct
                LEFT JOIN patient_task_completions ptc
                       ON ptc.task_id = ct.id
                      AND ptc.patient_user_id = :puid_comp
                      AND ptc.completed_date = :cdate
                WHERE ct.id = :tid
                  AND (ct.patient_user_id = :puid OR ct.patient_user_id IS NULL)
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':tid' => $taskId,
            ':puid' => $patientUserId,
            ':puid_comp' => $patientUserId,
            ':cdate' => $date
        ]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task) {
            return null;
        }

        $stepsStmt = $pdo->prepare(
            "SELECT id, step_number, title, instruction
             FROM care_task_steps
             WHERE task_id = :tid
             ORDER BY step_number ASC"
        );
        $stepsStmt->execute([':tid' => $taskId]);
        $steps = array_map(function ($s) {
            return [
                'id' => (int)$s['id'],
                'step_number' => (int)$s['step_number'],
                'title' => $s['title'],
                'instruction' => $s['instruction']
            ];
        }, $stepsStmt->fetchAll(PDO::FETCH_ASSOC));

        return self::normalizeTaskRow($task, $steps, $date);
    }

    /**
     * Create a new care task (patient, caregiver, or professional).
     */
    public static function createTask(int $patientUserId, array $data, array $steps = []): int
    {
        $pdo = Database::getConnection();
        $has019 = self::hasSchedulingSchema($pdo);
        $has020 = self::hasRecommendationSchema($pdo);
        $pdo->beginTransaction();

        try {
            if ($has019) {
                $recStatus = $data['recommendation_status'] ?? 'none';
                $isActive = ($recStatus === 'pending_patient_approval' || $recStatus === 'declined' || $recStatus === 'paused' || $recStatus === 'cancelled')
                    ? 0
                    : (isset($data['is_active']) ? (int)!empty($data['is_active']) : 1);

                $recInsertCol = $has020 ? "recommendation_status,\n                            safety_instructions," : "";
                $recInsertVal = $has020 ? ":rec_status,\n                            :safety_instructions," : "";

                $sql = "INSERT INTO care_tasks (
                            patient_user_id,
                            created_by_user_id,
                            created_by_role,
                            task_source,
                            {$recInsertCol}
                            title,
                            description,
                            category,
                            duration_text,
                            scheduled_time,
                            schedule_type,
                            scheduled_date,
                            recurrence_days,
                            reminder_enabled,
                            reminder_minutes_before,
                            prescribed_by,
                            is_active
                        ) VALUES (
                            :puid,
                            :created_by,
                            :created_role,
                            :task_source,
                            {$recInsertVal}
                            :title,
                            :description,
                            :category,
                            :duration_text,
                            :scheduled_time,
                            :schedule_type,
                            :scheduled_date,
                            :recurrence_days,
                            :reminder_enabled,
                            :reminder_minutes_before,
                            :prescribed_by,
                            :is_active
                        )";
                $stmt = $pdo->prepare($sql);
                $params = [
                    ':puid' => $patientUserId,
                    ':created_by' => $data['created_by_user_id'] ?? $patientUserId,
                    ':created_role' => $data['created_by_role'] ?? 'patient',
                    ':task_source' => $data['task_source'] ?? ($data['created_by_role'] ?? 'patient'),
                    ':title' => trim((string)$data['title']),
                    ':description' => trim((string)($data['description'] ?? '')),
                    ':category' => $data['category'],
                    ':duration_text' => $data['duration_text'] ?? '15 mins',
                    ':scheduled_time' => $data['scheduled_time'] ?? '09:00 AM',
                    ':schedule_type' => $data['schedule_type'] ?? 'daily',
                    ':scheduled_date' => $data['scheduled_date'] ?? date('Y-m-d'),
                    ':recurrence_days' => $data['recurrence_days'] ?? null,
                    ':reminder_enabled' => !empty($data['reminder_enabled']) ? 1 : 0,
                    ':reminder_minutes_before' => (int)($data['reminder_minutes_before'] ?? 0),
                    ':prescribed_by' => $data['prescribed_by'] ?? 'Care Plan',
                    ':is_active' => $isActive
                ];
                if ($has020) {
                    $params[':rec_status'] = $recStatus;
                    $params[':safety_instructions'] = isset($data['safety_instructions']) && trim((string)$data['safety_instructions']) !== ''
                        ? trim((string)$data['safety_instructions'])
                        : null;
                }
                $stmt->execute($params);
            } else {
                $sql = "INSERT INTO care_tasks (
                            patient_user_id,
                            title,
                            description,
                            category,
                            duration_text,
                            scheduled_time,
                            prescribed_by,
                            is_active
                        ) VALUES (
                            :puid,
                            :title,
                            :description,
                            :category,
                            :duration_text,
                            :scheduled_time,
                            :prescribed_by,
                            1
                        )";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':puid' => $patientUserId,
                    ':title' => trim((string)$data['title']),
                    ':description' => trim((string)($data['description'] ?? '')),
                    ':category' => $data['category'],
                    ':duration_text' => $data['duration_text'] ?? '15 mins',
                    ':scheduled_time' => $data['scheduled_time'] ?? '09:00 AM',
                    ':prescribed_by' => $data['prescribed_by'] ?? 'Clinician Prescribed'
                ]);
            }

            $taskId = (int)$pdo->lastInsertId();

            if ($has019 && ($data['recommendation_status'] ?? 'none') === 'pending_patient_approval') {
                self::recordHistory(
                    $pdo,
                    $taskId,
                    $patientUserId,
                    $data['scheduled_date'] ?? date('Y-m-d'),
                    (int)($data['created_by_user_id'] ?? $patientUserId),
                    (string)($data['created_by_role'] ?? 'professional'),
                    'recommend_task',
                    'none',
                    'pending_patient_approval',
                    $data['safety_instructions'] ?? null
                );
            }

            if (!empty($steps)) {
                $stepSql = "INSERT INTO care_task_steps (task_id, step_number, title, instruction)
                            VALUES (:tid, :step_num, :title, :instruction)";
                $stepStmt = $pdo->prepare($stepSql);
                $stepNum = 1;
                foreach ($steps as $step) {
                    $stepStmt->execute([
                        ':tid' => $taskId,
                        ':step_num' => $step['step_number'] ?? $stepNum,
                        ':title' => trim((string)$step['title']),
                        ':instruction' => trim((string)$step['instruction'])
                    ]);
                    $stepNum++;
                }
            }

            if ($has019) {
                self::recordHistory(
                    $pdo,
                    $taskId,
                    $patientUserId,
                    $data['scheduled_date'] ?? date('Y-m-d'),
                    (int)($data['created_by_user_id'] ?? $patientUserId),
                    (string)($data['created_by_role'] ?? 'patient'),
                    'task_created',
                    null,
                    'pending',
                    trim((string)$data['title'])
                );
            }

            $pdo->commit();
            return $taskId;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Update a scheduled task without modifying historical completion records.
     */
    public static function updateTask(int $taskId, int $patientUserId, array $data, int $actorUserId, string $actorRole): bool
    {
        $pdo = Database::getConnection();
        if (!self::hasSchedulingSchema($pdo)) {
            return false;
        }

        $pdo->beginTransaction();
        try {
            $checkStmt = $pdo->prepare("SELECT id, task_source, is_active FROM care_tasks WHERE id = :tid AND patient_user_id = :puid LIMIT 1 FOR UPDATE");
            $checkStmt->execute([':tid' => $taskId, ':puid' => $patientUserId]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing || (int)$existing['is_active'] !== 1) {
                $pdo->rollBack();
                return false;
            }

            if ($actorRole === 'caregiver' && ($existing['task_source'] ?? '') !== 'caregiver') {
                $pdo->rollBack();
                throw new \RuntimeException('Access denied. Caregivers can only modify caregiver-created tasks.', 403);
            }

            $sourceGuard = ($actorRole === 'caregiver') ? " AND task_source = 'caregiver'" : '';
            $sql = "UPDATE care_tasks SET
                        title = :title,
                        description = :description,
                        category = :category,
                        duration_text = :duration_text,
                        scheduled_time = :scheduled_time,
                        schedule_type = :schedule_type,
                        scheduled_date = :scheduled_date,
                        recurrence_days = :recurrence_days,
                        reminder_enabled = :reminder_enabled,
                        reminder_minutes_before = :reminder_minutes_before
                    WHERE id = :tid AND patient_user_id = :puid AND is_active = 1{$sourceGuard}";

            $stmt = $pdo->prepare($sql);
            $ok = $stmt->execute([
                ':title' => trim((string)$data['title']),
                ':description' => trim((string)($data['description'] ?? '')),
                ':category' => $data['category'],
                ':duration_text' => $data['duration_text'] ?? '15 mins',
                ':scheduled_time' => $data['scheduled_time'] ?? '09:00 AM',
                ':schedule_type' => $data['schedule_type'] ?? 'daily',
                ':scheduled_date' => $data['scheduled_date'] ?? date('Y-m-d'),
                ':recurrence_days' => $data['recurrence_days'] ?? null,
                ':reminder_enabled' => !empty($data['reminder_enabled']) ? 1 : 0,
                ':reminder_minutes_before' => (int)($data['reminder_minutes_before'] ?? 0),
                ':tid' => $taskId,
                ':puid' => $patientUserId
            ]);

            if ($ok && $stmt->rowCount() > 0) {
                self::recordHistory(
                    $pdo,
                    $taskId,
                    $patientUserId,
                    $data['scheduled_date'] ?? date('Y-m-d'),
                    $actorUserId,
                    $actorRole,
                    'task_updated',
                    null,
                    'updated',
                    trim((string)$data['title'])
                );
                $pdo->commit();
                return true;
            }
            $pdo->rollBack();
            return false;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Soft-cancel/deactivate a scheduled task while preserving historical completions.
     */
    public static function cancelTask(int $taskId, int $patientUserId, int $actorUserId, string $actorRole, ?string $reason = null): bool
    {
        $pdo = Database::getConnection();
        if (self::hasSchedulingSchema($pdo)) {
            $pdo->beginTransaction();
            try {
                $checkStmt = $pdo->prepare("SELECT id, task_source, is_active FROM care_tasks WHERE id = :tid AND patient_user_id = :puid LIMIT 1 FOR UPDATE");
                $checkStmt->execute([':tid' => $taskId, ':puid' => $patientUserId]);
                $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$existing || (int)$existing['is_active'] !== 1) {
                    $pdo->rollBack();
                    return false;
                }

                if ($actorRole === 'caregiver' && ($existing['task_source'] ?? '') !== 'caregiver') {
                    $pdo->rollBack();
                    throw new \RuntimeException('Access denied. Caregivers can only cancel caregiver-created tasks.', 403);
                }

                $sourceGuard = ($actorRole === 'caregiver') ? " AND task_source = 'caregiver'" : '';
                $sql = "UPDATE care_tasks
                        SET is_active = 0, cancelled_at = NOW(), cancelled_by_user_id = :actor
                        WHERE id = :tid AND patient_user_id = :puid AND is_active = 1{$sourceGuard}";
                $stmt = $pdo->prepare($sql);
                $ok = $stmt->execute([
                    ':actor' => $actorUserId,
                    ':tid' => $taskId,
                    ':puid' => $patientUserId
                ]);
                if ($ok && $stmt->rowCount() > 0) {
                    self::recordHistory(
                        $pdo,
                        $taskId,
                        $patientUserId,
                        date('Y-m-d'),
                        $actorUserId,
                        $actorRole,
                        'task_cancelled',
                        'active',
                        'cancelled',
                        $reason
                    );
                    $pdo->commit();
                    return true;
                }
                $pdo->rollBack();
                return false;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        if ($actorRole === 'caregiver') {
            throw new \RuntimeException('Access denied. Caregivers can only cancel caregiver-created tasks.', 403);
        }

        $stmt = $pdo->prepare("UPDATE care_tasks SET is_active = 0 WHERE id = :tid AND patient_user_id = :puid");
        return $stmt->execute([':tid' => $taskId, ':puid' => $patientUserId]) && $stmt->rowCount() > 0;
    }

    /**
     * Record or toggle task completion for a patient on a date (legacy-compatible).
     */
    public static function setCompletion(
        int $taskId,
        int $patientUserId,
        string $date,
        bool $isCompleted,
        ?string $notes = null
    ): bool {
        $status = $isCompleted ? 'completed' : 'pending';
        return self::updateOccurrenceStatus(
            taskId: $taskId,
            patientUserId: $patientUserId,
            date: $date,
            newStatus: $status,
            actorUserId: $patientUserId,
            actorRole: 'patient',
            note: $notes
        );
    }

    /**
     * Idempotently update occurrence status (`completed`, `pending`, `needs_assistance`,
     * `postponed`, `skipped`, `assistance_provided`) and record audit history.
     */
    public static function updateOccurrenceStatus(
        int $taskId,
        int $patientUserId,
        string $date,
        string $newStatus,
        int $actorUserId,
        string $actorRole,
        ?string $note = null,
        ?string $postponedToDate = null
    ): bool {
        $pdo = Database::getConnection();
        $has019 = self::hasSchedulingSchema($pdo);
        $isCompleted = ($newStatus === 'completed' || $newStatus === 'assistance_provided') ? 1 : 0;

        if (!$has019) {
            $sql = "INSERT INTO patient_task_completions (
                        patient_user_id, task_id, completed_date, is_completed, completed_at, notes
                    ) VALUES (
                        :puid, :tid, :cdate, :is_comp, NOW(), :notes
                    ) ON DUPLICATE KEY UPDATE
                        is_completed = VALUES(is_completed),
                        completed_at = CASE WHEN VALUES(is_completed) = 1 THEN NOW() ELSE completed_at END,
                        notes = VALUES(notes)";
            $stmt = $pdo->prepare($sql);
            return $stmt->execute([
                ':puid' => $patientUserId,
                ':tid' => $taskId,
                ':cdate' => $date,
                ':is_comp' => $isCompleted,
                ':notes' => $note
            ]);
        }

        // Check existing occurrence to preserve patient-completed records and capture status_from
        $existingStmt = $pdo->prepare(
            "SELECT occurrence_status, updated_by_role
             FROM patient_task_completions
             WHERE patient_user_id = :puid AND task_id = :tid AND completed_date = :cdate
             LIMIT 1"
        );
        $existingStmt->execute([':puid' => $patientUserId, ':tid' => $taskId, ':cdate' => $date]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        $statusFrom = $existing['occurrence_status'] ?? 'pending';

        // Never allow caregiver to overwrite a patient-completed occurrence as caregiver-completed
        if ($actorRole === 'caregiver' && $statusFrom === 'completed' && ($existing['updated_by_role'] ?? '') === 'patient') {
            return true;
        }

        $assistanceRequestedAt = ($newStatus === 'needs_assistance') ? date('Y-m-d H:i:s') : null;
        $assistanceNote = ($newStatus === 'needs_assistance') ? $note : null;
        $assistanceProvidedAt = ($newStatus === 'assistance_provided') ? date('Y-m-d H:i:s') : null;
        $assistanceProvidedBy = ($newStatus === 'assistance_provided') ? $actorUserId : null;
        $assistanceProviderNote = ($newStatus === 'assistance_provided') ? $note : null;
        $skipReason = ($newStatus === 'skipped') ? $note : null;

        $sql = "INSERT INTO patient_task_completions (
                    patient_user_id,
                    task_id,
                    completed_date,
                    is_completed,
                    occurrence_status,
                    completed_at,
                    notes,
                    updated_by_user_id,
                    updated_by_role,
                    assistance_requested_at,
                    assistance_note,
                    assistance_provided_at,
                    assistance_provided_by_user_id,
                    assistance_provider_note,
                    skip_reason,
                    postponed_to_date
                ) VALUES (
                    :puid,
                    :tid,
                    :cdate,
                    :is_comp,
                    :occ_status,
                    NOW(),
                    :notes,
                    :actor_id,
                    :actor_role,
                    :assist_req_at,
                    :assist_note,
                    :assist_prov_at,
                    :assist_prov_by,
                    :assist_prov_note,
                    :skip_reason,
                    :postponed_to
                ) ON DUPLICATE KEY UPDATE
                    is_completed = VALUES(is_completed),
                    occurrence_status = VALUES(occurrence_status),
                    completed_at = CASE WHEN VALUES(is_completed) = 1 THEN NOW() ELSE completed_at END,
                    notes = COALESCE(VALUES(notes), notes),
                    updated_by_user_id = VALUES(updated_by_user_id),
                    updated_by_role = VALUES(updated_by_role),
                    assistance_requested_at = COALESCE(VALUES(assistance_requested_at), assistance_requested_at),
                    assistance_note = COALESCE(VALUES(assistance_note), assistance_note),
                    assistance_provided_at = COALESCE(VALUES(assistance_provided_at), assistance_provided_at),
                    assistance_provided_by_user_id = COALESCE(VALUES(assistance_provided_by_user_id), assistance_provided_by_user_id),
                    assistance_provider_note = COALESCE(VALUES(assistance_provider_note), assistance_provider_note),
                    skip_reason = COALESCE(VALUES(skip_reason), skip_reason),
                    postponed_to_date = COALESCE(VALUES(postponed_to_date), postponed_to_date)";

        $stmt = $pdo->prepare($sql);
        $ok = $stmt->execute([
            ':puid' => $patientUserId,
            ':tid' => $taskId,
            ':cdate' => $date,
            ':is_comp' => $isCompleted,
            ':occ_status' => $newStatus,
            ':notes' => $note,
            ':actor_id' => $actorUserId,
            ':actor_role' => $actorRole,
            ':assist_req_at' => $assistanceRequestedAt,
            ':assist_note' => $assistanceNote,
            ':assist_prov_at' => $assistanceProvidedAt,
            ':assist_prov_by' => $assistanceProvidedBy,
            ':assist_prov_note' => $assistanceProviderNote,
            ':skip_reason' => $skipReason,
            ':postponed_to' => $postponedToDate
        ]);

        if ($ok) {
            self::recordHistory(
                $pdo,
                $taskId,
                $patientUserId,
                $date,
                $actorUserId,
                $actorRole,
                "status_{$newStatus}",
                $statusFrom,
                $newStatus,
                $note
            );
        }
        return $ok;
    }

    /**
     * Retrieve recent care task status & assistance audit history for a patient.
     */
    public static function getActivityHistory(int $patientUserId, ?int $taskId = null, int $limit = 40): array
    {
        $pdo = Database::getConnection();
        if (!self::hasSchedulingSchema($pdo)) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $taskFilter = $taskId !== null ? "AND ctah.task_id = :tid" : "";
        $sql = "SELECT ctah.id,
                       ctah.task_id,
                       ct.title AS task_title,
                       ctah.occurrence_date,
                       ctah.actor_user_id,
                       ctah.actor_role,
                       ctah.action,
                       ctah.status_from,
                       ctah.status_to,
                       ctah.note,
                       ctah.created_at
                FROM care_task_activity_history ctah
                INNER JOIN care_tasks ct ON ct.id = ctah.task_id
                WHERE ctah.patient_user_id = :puid {$taskFilter}
                ORDER BY ctah.created_at DESC, ctah.id DESC
                LIMIT {$limit}";

        $stmt = $pdo->prepare($sql);
        $params = [':puid' => $patientUserId];
        if ($taskId !== null) {
            $params[':tid'] = $taskId;
        }
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function ($r) {
            $r['id'] = (int)$r['id'];
            $r['task_id'] = (int)$r['task_id'];
            $r['actor_user_id'] = (int)$r['actor_user_id'];
            return $r;
        }, $rows);
    }

    /**
     * Get completion & assistance summary metrics for a date.
     */
    public static function getSummaryForDate(int $patientUserId, string $date): array
    {
        $tasks = self::findTasksForPatient($patientUserId, $date);
        $total = count($tasks);
        $completed = 0;
        $assistanceRequests = 0;
        $pending = 0;

        foreach ($tasks as $t) {
            $status = $t['occurrence_status'] ?? (!empty($t['is_completed']) ? 'completed' : 'pending');
            if (!empty($t['is_completed']) || $status === 'completed' || $status === 'assistance_provided') {
                $completed++;
            } elseif ($status === 'needs_assistance') {
                $assistanceRequests++;
                $pending++;
            } elseif ($status === 'pending' || $status === 'postponed') {
                $pending++;
            }
        }

        $progressPercent = $total > 0 ? (int)round(($completed / $total) * 100) : 0;

        return [
            'total_tasks' => $total,
            'completed_tasks' => $completed,
            'pending_tasks' => $pending,
            'assistance_requests' => $assistanceRequests,
            'progress_percent' => $progressPercent,
            'date' => $date
        ];
    }

    public static function hasDuplicatePendingRecommendation(int $patientUserId, int $professionalUserId, string $title): bool
    {
        $pdo = Database::getConnection();
        if (!self::hasRecommendationSchema($pdo)) {
            return false;
        }
        $stmt = $pdo->prepare(
            "SELECT 1 FROM care_tasks
             WHERE patient_user_id = :puid
               AND created_by_user_id = :cuid
               AND LOWER(TRIM(title)) = LOWER(TRIM(:title))
               AND recommendation_status = 'pending_patient_approval'
             LIMIT 1"
        );
        $stmt->execute([
            ':puid' => $patientUserId,
            ':cuid' => $professionalUserId,
            ':title' => $title
        ]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * List professional care recommendations for a patient (optionally filtered by recommending professional).
     */
    public static function findRecommendationsForPatient(int $patientUserId, ?int $createdByUserId = null): array
    {
        $pdo = Database::getConnection();
        if (!self::hasRecommendationSchema($pdo)) {
            return [];
        }
        $creatorFilter = $createdByUserId !== null ? "AND ct.created_by_user_id = :cuid" : "";
        $sql = "SELECT ct.id,
                       ct.patient_user_id,
                       ct.created_by_user_id,
                       ct.created_by_role,
                       ct.task_source,
                       ct.recommendation_status,
                       ct.title,
                       ct.description,
                       ct.safety_instructions,
                       ct.category,
                       ct.duration_text,
                       ct.scheduled_time,
                       ct.schedule_type,
                       ct.scheduled_date,
                       ct.recurrence_days,
                       ct.reminder_enabled,
                       ct.reminder_minutes_before,
                       ct.prescribed_by,
                       ct.is_active,
                       ct.responded_at,
                       ct.created_at,
                       u.full_name AS recommended_by_name
                FROM care_tasks ct
                LEFT JOIN users u ON u.id = ct.created_by_user_id
                WHERE ct.patient_user_id = :puid
                  AND (ct.task_source = 'professional' OR ct.recommendation_status <> 'none')
                  {$creatorFilter}
                ORDER BY FIELD(ct.recommendation_status, 'pending_patient_approval', 'approved', 'paused', 'declined', 'cancelled', 'none'),
                         ct.id DESC";
        $stmt = $pdo->prepare($sql);
        $params = [':puid' => $patientUserId];
        if ($createdByUserId !== null) {
            $params[':cuid'] = $createdByUserId;
        }
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $today = date('Y-m-d');
        return array_map(function ($row) use ($today) {
            return self::normalizeTaskRow($row, [], $today);
        }, $rows);
    }

    /**
     * Patient responds to a professional care recommendation with strict state-machine enforcement.
     */
    public static function respondToRecommendation(
        int $taskId,
        int $patientUserId,
        string $action,
        ?string $note = null
    ): array {
        $pdo = Database::getConnection();
        if (!self::hasRecommendationSchema($pdo)) {
            throw new \RuntimeException('Recommendation schema is not available.', 500);
        }

        $targetStatus = match (strtolower(trim($action))) {
            'approve', 'resume' => 'approved',
            'decline' => 'declined',
            'pause' => 'paused',
            'cancel', 'discontinue' => 'cancelled',
            default => throw new \InvalidArgumentException("Invalid recommendation action: '{$action}'.")
        };

        $allowedTransitions = [
            'pending_patient_approval' => ['approved', 'declined'],
            'approved' => ['paused', 'cancelled'],
            'paused' => ['approved', 'cancelled'],
        ];

        $pdo->beginTransaction();
        try {
            $sel = $pdo->prepare(
                "SELECT id, patient_user_id, recommendation_status, is_active, scheduled_date
                 FROM care_tasks
                 WHERE id = :tid AND patient_user_id = :puid
                 LIMIT 1
                 FOR UPDATE"
            );
            $sel->execute([':tid' => $taskId, ':puid' => $patientUserId]);
            $task = $sel->fetch(PDO::FETCH_ASSOC);
            if (!$task) {
                throw new \RuntimeException('Care recommendation not found for this patient.', 404);
            }

            $currentStatus = (string)($task['recommendation_status'] ?? 'none');
            $allowedNext = $allowedTransitions[$currentStatus] ?? [];
            if (!in_array($targetStatus, $allowedNext, true)) {
                throw new \RuntimeException(
                    "Invalid recommendation transition from '{$currentStatus}' to '{$targetStatus}'.",
                    422
                );
            }

            $newActive = ($targetStatus === 'approved') ? 1 : 0;
            $cancelCols = ($targetStatus === 'cancelled')
                ? ", cancelled_at = NOW(), cancelled_by_user_id = :cby"
                : "";

            $upd = $pdo->prepare(
                "UPDATE care_tasks
                 SET recommendation_status = :rstatus,
                     is_active = :active,
                     responded_at = NOW()
                     {$cancelCols}
                 WHERE id = :tid AND patient_user_id = :puid"
            );
            $params = [
                ':rstatus' => $targetStatus,
                ':active' => $newActive,
                ':tid' => $taskId,
                ':puid' => $patientUserId
            ];
            if ($targetStatus === 'cancelled') {
                $params[':cby'] = $patientUserId;
            }
            $upd->execute($params);

            self::recordHistory(
                $pdo,
                $taskId,
                $patientUserId,
                date('Y-m-d'),
                $patientUserId,
                'patient',
                "recommendation_{$targetStatus}",
                $currentStatus,
                $targetStatus,
                $note
            );

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::findById($taskId, $patientUserId, date('Y-m-d')) ?? [];
    }

    private static function normalizeTaskRow(array $task, array $steps, string $date): array
    {
        $task['id'] = (int)$task['id'];
        $task['patient_user_id'] = $task['patient_user_id'] !== null ? (int)$task['patient_user_id'] : null;
        $task['created_by_user_id'] = isset($task['created_by_user_id']) && $task['created_by_user_id'] !== null ? (int)$task['created_by_user_id'] : null;
        $task['created_by_role'] = $task['created_by_role'] ?? 'patient';
        $task['task_source'] = $task['task_source'] ?? $task['created_by_role'];
        $task['schedule_type'] = $task['schedule_type'] ?? 'daily';
        $task['reminder_enabled'] = !empty($task['reminder_enabled']);
        $task['reminder_minutes_before'] = (int)($task['reminder_minutes_before'] ?? 0);
        $task['is_active'] = !empty($task['is_active']);
        $task['is_completed'] = !empty($task['is_completed']);
        $task['recommendation_status'] = $task['recommendation_status'] ?? 'none';
        $task['safety_instructions'] = $task['safety_instructions'] ?? null;
        $task['responded_at'] = $task['responded_at'] ?? null;
        $task['occurrence_status'] = $task['occurrence_status'] ?? ($task['is_completed'] ? 'completed' : 'pending');
        $task['occurrence_date'] = $task['occurrence_date'] ?? $date;
        $task['steps'] = $steps;
        return $task;
    }

    private static function recordHistory(
        PDO $pdo,
        int $taskId,
        int $patientUserId,
        string $occurrenceDate,
        int $actorUserId,
        string $actorRole,
        string $action,
        ?string $statusFrom,
        string $statusTo,
        ?string $note
    ): void {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO care_task_activity_history
                 (task_id, patient_user_id, occurrence_date, actor_user_id, actor_role, action, status_from, status_to, note)
                 VALUES (:tid, :puid, :odate, :actor_id, :actor_role, :action, :sfrom, :sto, :note)"
            );
            $stmt->execute([
                ':tid' => $taskId,
                ':puid' => $patientUserId,
                ':odate' => $occurrenceDate,
                ':actor_id' => $actorUserId,
                ':actor_role' => $actorRole,
                ':action' => $action,
                ':sfrom' => $statusFrom,
                ':sto' => $statusTo,
                ':note' => $note
            ]);
        } catch (\Throwable $e) {
            error_log("[CareTask History Warning] " . $e->getMessage());
        }
    }
}
