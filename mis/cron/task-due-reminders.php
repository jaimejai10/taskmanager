<?php
/**
 * MIS Helpdesk - Daily technician due-date SMS reminders
 *
 * Sends ONE consolidated SMS per technician every morning.
 * Includes each technician's own open overdue tasks AND tasks due today.
 * Sends one consolidated SMS per technician; never mixes technicians.
 * Uses tasks.assigned_id first, then tasks.assigned_to as fallback.
 *
 * Run manually:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\MIS\cron\task-due-reminders.php --dry-run
 *
 * Live run (sends real SMS):
 *   C:\xampp\php\php.exe C:\xampp\htdocs\MIS\cron\task-due-reminders.php
 */

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../../DB_connection.php';
require_once __DIR__ . '/../../includes/sms.php';

if (!isset($conn) || !($conn instanceof PDO)) {
    fwrite(STDERR, "DB_connection.php must define \$conn as PDO.\n");
    exit(1);
}

$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$dryRun = in_array('--dry-run', $argv ?? [], true);
$today = new DateTimeImmutable('today');
$todayText = $today->format('Y-m-d');
$dailyOverdueCode = 'daily_overdue_' . $today->format('Ymd');
$dailyDueTodayCode = 'daily_due_today_' . $today->format('Ymd');

function normalizeTechnicianNumber(string $number): ?string
{
    $number = preg_replace('/[\s\-()]+/', '', trim($number));

    if (strpos($number, '+63') === 0) {
        $number = substr($number, 1);
    } elseif (strpos($number, '09') === 0) {
        $number = '63' . substr($number, 1);
    } elseif (preg_match('/^9\d{9}$/', $number)) {
        $number = '63' . $number;
    }

    return preg_match('/^639\d{9}$/', $number) ? $number : null;
}

function daysOverdue(string $dueDate, DateTimeImmutable $today): int
{
    $due = DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate);
    if (!$due || $due->format('Y-m-d') !== $dueDate) {
        return 0;
    }

    return max(0, (int)$due->diff($today)->format('%r%a'));
}

function semaphoreAccepted($response): bool
{
    if (!is_string($response) || trim($response) === '') {
        return false;
    }

    $decoded = json_decode($response, true);

    // Semaphore normally returns a non-empty JSON array for an accepted request.
    // Reject empty, invalid JSON, and explicit error responses.
    if (!is_array($decoded) || empty($decoded)) {
        return false;
    }

    if (isset($decoded['status']) && in_array(
        strtolower((string)$decoded['status']),
        ['error', 'failed', 'failure'],
        true
    )) {
        return false;
    }

    return true;
}

function buildTechnicianMessage(string $technicianName, array $tasks, DateTimeImmutable $today): string
{
    $overdueTasks = array_values(array_filter(
        $tasks,
        static fn(array $task): bool => ($task['_reminder_type'] ?? '') === 'OVERDUE'
    ));

    $dueTodayTasks = array_values(array_filter(
        $tasks,
        static fn(array $task): bool => ($task['_reminder_type'] ?? '') === 'DUE TODAY'
    ));

    $lines = [
        'MIS HELPDESK - TASK REMINDER',
        'Good morning, ' . $technicianName . '!'
    ];

    if ($overdueTasks) {
        $lines[] = '';
        $lines[] = 'OVERDUE TASKS (' . count($overdueTasks) . '):';

        foreach ($overdueTasks as $task) {
            $days = daysOverdue((string)$task['due_date'], $today);
            $title = trim((string)$task['title']);

            $lines[] = 'SR ' . $task['report_id'] . ' - ' . $title
                . ' (' . $days . ' day(s) overdue)';
        }
    }

    if ($dueTodayTasks) {
        $lines[] = '';
        $lines[] = 'DUE TODAY (' . count($dueTodayTasks) . '):';

        foreach ($dueTodayTasks as $task) {
            $title = trim((string)$task['title']);
            $lines[] = 'SR ' . $task['report_id'] . ' - ' . $title;
        }
    }

    $lines[] = '';
    $lines[] = 'Please prioritize these tasks and update their status.';
    $lines[] = '- MIS Helpdesk';

    return implode("\n", $lines);
}

$checked = 0;
$sent = 0;
$failed = 0;
$skipped = 0;

try {
    // Fetch open overdue tasks AND tasks due today, tied to their assigned technician.
    // assigned_id is the primary assignment field; assigned_to is the fallback.
    $sql = "
        SELECT
            t.task_id,
            t.report_id,
            t.title,
            t.due_date,
            t.status,
            COALESCE(
                NULLIF(t.assigned_id, 0),
                NULLIF(t.assigned_to, 0)
            ) AS assigned_user_id,
            u.full_name AS technician_name,
            u.mobile_no AS technician_mobile
        FROM tasks t
        INNER JOIN users u
            ON u.user_id = COALESCE(
                NULLIF(t.assigned_id, 0),
                NULLIF(t.assigned_to, 0)
            )
        WHERE t.due_date IS NOT NULL
          AND t.due_date <> '0000-00-00'
          AND t.due_date <= CURDATE()
          AND LOWER(TRIM(t.status)) NOT IN (
              'completed', 'complete', 'cancelled', 'canceled'
          )
        ORDER BY assigned_user_id, t.due_date ASC, t.report_id ASC
    ";

    $tasks = $conn->query($sql)->fetchAll();
    $checked = count($tasks);

    // Group tasks by technician so each technician receives one SMS only.
    // Due-today tasks and overdue tasks are kept separately within that technician's group.
    $groups = [];
    foreach ($tasks as $task) {
        $userId = (int)$task['assigned_user_id'];
        $phone = normalizeTechnicianNumber((string)$task['technician_mobile']);

        if ($userId <= 0 || !$phone) {
            $skipped++;
            echo "SKIPPED SR {$task['report_id']}: missing/invalid technician assignment or mobile number.\n";
            continue;
        }

        if (!isset($groups[$userId])) {
            $groups[$userId] = [
                'name' => (string)$task['technician_name'],
                'phone' => $phone,
                'tasks' => []
            ];
        }

        $task['normalized_phone'] = $phone;
        $groups[$userId]['tasks'][] = $task;
    }

    $findLog = $conn->prepare("
        SELECT id, send_status
        FROM task_reminder_logs
        WHERE task_id = ?
          AND due_date_snapshot = ?
          AND reminder_code = ?
        LIMIT 1
    ");

    $insertLog = $conn->prepare("
        INSERT INTO task_reminder_logs
            (task_id, assigned_user_id, due_date_snapshot, reminder_code,
             recipient_number, message, send_status)
        VALUES (?, ?, ?, ?, ?, ?, 'processing')
    ");

    $updateLog = $conn->prepare("
        UPDATE task_reminder_logs
        SET assigned_user_id = ?, recipient_number = ?, message = ?,
            send_status = 'processing', response = NULL, sent_at = NULL
        WHERE id = ? AND send_status <> 'sent'
    ");

    $saveLog = $conn->prepare("
        UPDATE task_reminder_logs
        SET send_status = ?, response = ?, sent_at = ?
        WHERE id = ?
    ");

    foreach ($groups as $userId => $group) {
        $pendingTasks = [];

        // Build this technician's reminder list, excluding tasks already reminded today.
        foreach ($group['tasks'] as $task) {
            $dueDate = (string)$task['due_date'];
            $code = $dailyOverdueCode;

            $findLog->execute([(int)$task['task_id'], $dueDate, $code]);
            $oldLog = $findLog->fetch();

            if ($oldLog && $oldLog['send_status'] === 'sent') {
                $skipped++;
                continue;
            }

            $task['_reminder_code'] = $code;
            $task['_reminder_type'] = $isDueToday ? 'DUE TODAY' : 'OVERDUE';
            $pendingTasks[] = $task;
        }

        if (!$pendingTasks) {
            continue;
        }

        $message = buildTechnicianMessage($group['name'], $pendingTasks, $today);

        echo "\n----------------------------------------\n";
        echo "TECHNICIAN: {$group['name']}\n";
        echo "MOBILE: {$group['phone']}\n";
        $overdueCount = count(array_filter($pendingTasks, static fn(array $task): bool => $task['_reminder_type'] === 'OVERDUE'));
        $dueTodayCount = count(array_filter($pendingTasks, static fn(array $task): bool => $task['_reminder_type'] === 'DUE TODAY'));
        echo "OVERDUE TASKS: {$overdueCount}\n";
        echo "DUE TODAY TASKS: {$dueTodayCount}\n";
        echo "MESSAGE PREVIEW:\n{$message}\n";
        echo "----------------------------------------\n";

        if ($dryRun) {
            echo "DRY RUN: SMS not sent and no reminder logs written.\n";
            continue;
        }

        // Create/update one log row per task. All rows refer to the same consolidated SMS.
        $logIds = [];
        foreach ($pendingTasks as $task) {
            $taskId = (int)$task['task_id'];
            $dueDate = (string)$task['due_date'];
            $code = (string)$task['_reminder_code'];

            $findLog->execute([$taskId, $dueDate, $code]);
            $oldLog = $findLog->fetch();

            if ($oldLog && $oldLog['send_status'] === 'sent') {
                continue;
            }

            if ($oldLog) {
                $updateLog->execute([
                    $userId,
                    $group['phone'],
                    $message,
                    (int)$oldLog['id']
                ]);
                if ($updateLog->rowCount() > 0) {
                    $logIds[] = (int)$oldLog['id'];
                }
            } else {
                try {
                    $insertLog->execute([
                        $taskId,
                        $userId,
                        $dueDate,
                        $code,
                        $group['phone'],
                        $message
                    ]);
                    $logIds[] = (int)$conn->lastInsertId();
                } catch (PDOException $e) {
                    // A duplicate usually means another run already claimed this task.
                    if ($e->getCode() !== '23000') {
                        throw $e;
                    }
                }
            }
        }

        if (!$logIds) {
            $skipped += count($pendingTasks);
            continue;
        }

        try {
            // One SMS call for the technician, regardless of the number of tasks.
            $response = send_sms($group['phone'], $message);
            $ok = semaphoreAccepted($response);
            $responseText = is_string($response)
                ? $response
                : 'Semaphore returned no response.';

            foreach ($logIds as $logId) {
                $saveLog->execute([
                    $ok ? 'sent' : 'failed',
                    $responseText,
                    $ok ? date('Y-m-d H:i:s') : null,
                    $logId
                ]);
            }

            if ($ok) {
                $sent++;
                echo "SENT one consolidated SMS to {$group['name']} ({$group['phone']}).\n";
            } else {
                $failed++;
                error_log("Daily reminder SMS failed for technician {$userId}: " . $responseText);
                echo "FAILED SMS for {$group['name']}.\n";
            }
        } catch (Throwable $e) {
            foreach ($logIds as $logId) {
                $saveLog->execute(['failed', $e->getMessage(), null, $logId]);
            }
            $failed++;
            error_log("Daily reminder exception for technician {$userId}: " . $e->getMessage());
            echo "FAILED SMS for {$group['name']}: {$e->getMessage()}\n";
        }
    }

    if ($dryRun) {
        echo "\nDRY RUN COMPLETE. Checked tasks: {$checked}; Technicians previewed: "
            . count($groups) . "; Skipped: {$skipped}. No SMS sent.\n";
    } else {
        echo "\nFINISHED. Checked tasks: {$checked}; SMS sent: {$sent}; "
            . "SMS failed: {$failed}; Skipped tasks: {$skipped}.\n";
    }
} catch (Throwable $e) {
    error_log('Daily task reminder script error: ' . $e->getMessage());
    fwrite(STDERR, "Reminder script error: " . $e->getMessage() . "\n");
    exit(1);
}
