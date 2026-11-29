<?php
namespace App\Models;

use App\Config\Database;
use App\Config\AppConfig;
use PDO;
use Exception;

/**
 * Field task allocation (store profile + freezer SIM targets per technician).
 *
 * Flow for developers:
 * 1. Admin assigns/edits targets in tasks.php (Access: menu_tasks_*).
 * 2. Technician sees open tasks on field_home.php (My tasks) — not Tasks admin menu.
 * 3. Progress = new stores/freezers created by that user in the task zone since assign
 *    (baseline snapshot at assign time — see stores_baseline / freezers_baseline).
 *
 * @see tasks.php          Admin UI (assign form + list; ?edit=id loads same form)
 * @see field_home.php     Technician Home — openForUser()
 * @see User::accessFeatureDefs()  menu_tasks_view|create|update
 * @see RoleAccess         Super Admin gets Tasks; Technician does not by default
 */
class FieldTask {

    private static bool $tableReady = false;

    /** Creates `field_tasks` if missing (safe to call on every request). */
    public static function ensureTable(): void {
        if (self::$tableReady) {
            return;
        }
        $pdo = Database::getConnection();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `field_tasks` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `zone` VARCHAR(20) NOT NULL,
                `assigned_user_id` INT NOT NULL,
                `store_target` INT NOT NULL DEFAULT 0,
                `freezer_target` INT NOT NULL DEFAULT 0,
                `stores_baseline` INT NOT NULL DEFAULT 0,
                `freezers_baseline` INT NOT NULL DEFAULT 0,
                `notes` VARCHAR(255) NULL,
                `status` ENUM('open','done','cancelled') NOT NULL DEFAULT 'open',
                `created_by` INT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_field_tasks_user` (`assigned_user_id`),
                INDEX `idx_field_tasks_zone` (`zone`),
                INDEX `idx_field_tasks_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        self::$tableReady = true;
    }

    /** Current store count for user in zone (lifetime). Returns 0 on DB failure. */
    public static function countStoresForUser(int $userId, string $zone = ''): int {
        if ($userId < 1) {
            return 0;
        }
        try {
            $pdo = Database::getConnection();
            $zone = strtoupper(trim($zone));
            if ($zone !== '' && in_array($zone, AppConfig::zones(), true)) {
                $st = $pdo->prepare(
                    "SELECT COUNT(*) FROM `stores`
                     WHERE `created_by` = :uid AND UPPER(TRIM(`zone`)) = :zone"
                );
                $st->execute(['uid' => $userId, 'zone' => $zone]);
            } else {
                $st = $pdo->prepare("SELECT COUNT(*) FROM `stores` WHERE `created_by` = :uid");
                $st->execute(['uid' => $userId]);
            }
            return (int)$st->fetchColumn();
        } catch (\Throwable $e) {
            \App\Services\AppLogger::exception($e, 'field_task.count_stores');
            return 0;
        }
    }

    /** Current freezer count for user in zone (lifetime). Returns 0 on DB failure. */
    public static function countFreezersForUser(int $userId, string $zone = ''): int {
        if ($userId < 1) {
            return 0;
        }
        try {
            $pdo = Database::getConnection();
            $zone = strtoupper(trim($zone));
            if ($zone !== '' && in_array($zone, AppConfig::zones(), true)) {
                $st = $pdo->prepare(
                    "SELECT COUNT(*) FROM `freezers` f
                     INNER JOIN `stores` s ON s.`id` = f.`store_id`
                     WHERE f.`created_by` = :uid AND UPPER(TRIM(s.`zone`)) = :zone"
                );
                $st->execute(['uid' => $userId, 'zone' => $zone]);
            } else {
                $st = $pdo->prepare("SELECT COUNT(*) FROM `freezers` WHERE `created_by` = :uid");
                $st->execute(['uid' => $userId]);
            }
            return (int)$st->fetchColumn();
        } catch (\Throwable $e) {
            \App\Services\AppLogger::exception($e, 'field_task.count_freezers');
            return 0;
        }
    }

    /**
     * Live progress vs targets (capped at target). Used for auto-done + Home counts.
     *
     * @return array{stores_done:int,freezers_done:int,stores_left:int,freezers_left:int,pct:int,is_complete:bool}
     */
    public static function progress(array $task): array {
        $uid = (int)($task['assigned_user_id'] ?? 0);
        $zone = (string)($task['zone'] ?? '');
        $storeTarget = max(0, (int)($task['store_target'] ?? 0));
        $freezerTarget = max(0, (int)($task['freezer_target'] ?? 0));
        $storesBase = max(0, (int)($task['stores_baseline'] ?? 0));
        $freezersBase = max(0, (int)($task['freezers_baseline'] ?? 0));

        $storesNow = self::countStoresForUser($uid, $zone);
        $freezersNow = self::countFreezersForUser($uid, $zone);

        $storesDone = max(0, $storesNow - $storesBase);
        $freezersDone = max(0, $freezersNow - $freezersBase);
        if ($storeTarget > 0) {
            $storesDone = min($storesDone, $storeTarget);
        }
        if ($freezerTarget > 0) {
            $freezersDone = min($freezersDone, $freezerTarget);
        }

        $storesLeft = max(0, $storeTarget - $storesDone);
        $freezersLeft = max(0, $freezerTarget - $freezersDone);

        $need = $storeTarget + $freezerTarget;
        $got = $storesDone + $freezersDone;
        $pct = $need > 0 ? (int)min(100, round(($got / $need) * 100)) : 0;
        $isComplete = ($storeTarget <= 0 || $storesDone >= $storeTarget)
            && ($freezerTarget <= 0 || $freezersDone >= $freezerTarget)
            && ($storeTarget > 0 || $freezerTarget > 0);

        return [
            'stores_done' => $storesDone,
            'freezers_done' => $freezersDone,
            'stores_left' => $storesLeft,
            'freezers_left' => $freezersLeft,
            'pct' => $pct,
            'is_complete' => $isComplete,
        ];
    }

    public static function refreshStatus(int $taskId): void {
        if ($taskId < 1) {
            return;
        }
        try {
            self::ensureTable();
            $task = self::findById($taskId);
            if (!$task || ($task['status'] ?? '') !== 'open') {
                return;
            }
            $p = self::progress($task);
            if ($p['is_complete']) {
                $pdo = Database::getConnection();
                $st = $pdo->prepare("UPDATE `field_tasks` SET `status` = 'done' WHERE `id` = :id AND `status` = 'open'");
                $st->execute(['id' => $taskId]);
            }
        } catch (\Throwable $e) {
            \App\Services\AppLogger::exception($e, 'field_task.refresh_status', ['id' => $taskId]);
        }
    }

    public static function findById(int $id): ?array {
        self::ensureTable();
        $pdo = Database::getConnection();
        $st = $pdo->prepare(
            "SELECT t.*, u.`name` AS user_name, u.`email` AS user_email, u.`zone` AS user_zone
             FROM `field_tasks` t
             LEFT JOIN `users` u ON u.`id` = t.`assigned_user_id`
             WHERE t.`id` = :id LIMIT 1"
        );
        $st->execute(['id' => $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @return list<array>
     */
    public static function listAll(string $status = '', string $zone = '', ?int $userId = null): array {
        self::ensureTable();
        $pdo = Database::getConnection();
        $where = ['1=1'];
        $params = [];
        if ($status !== '' && in_array($status, ['open', 'done', 'cancelled'], true)) {
            $where[] = 't.`status` = :status';
            $params['status'] = $status;
        }
        $zone = strtoupper(trim($zone));
        if ($zone !== '' && in_array($zone, AppConfig::zones(), true)) {
            $where[] = 't.`zone` = :zone';
            $params['zone'] = $zone;
        }
        if ($userId !== null && $userId > 0) {
            $where[] = 't.`assigned_user_id` = :uid';
            $params['uid'] = $userId;
        }
        $sql = "SELECT t.*, u.`name` AS user_name, u.`email` AS user_email, u.`zone` AS user_zone
                FROM `field_tasks` t
                LEFT JOIN `users` u ON u.`id` = t.`assigned_user_id`
                WHERE " . implode(' AND ', $where) . "
                ORDER BY FIELD(t.`status`,'open','done','cancelled'), t.`id` DESC";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Open tasks for technician Home (field_home.php My tasks).
     * Auto-marks done when progress() hits both targets.
     *
     * @return list<array> each row includes ['progress' => progress()]
     */
    public static function openForUser(int $userId): array {
        if ($userId < 1) {
            return [];
        }
        try {
            $rows = self::listAll('open', '', $userId);
        } catch (\Throwable $e) {
            \App\Services\AppLogger::exception($e, 'field_task.open_for_user');
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            try {
                $progress = self::progress($row);
                if ($progress['is_complete']) {
                    self::refreshStatus((int)$row['id']);
                    $row['status'] = 'done';
                }
                $row['progress'] = $progress;
            } catch (\Throwable $e) {
                \App\Services\AppLogger::exception($e, 'field_task.open_for_user.progress', [
                    'task_id' => $row['id'] ?? null,
                ]);
                $row['progress'] = [
                    'stores_done' => 0,
                    'freezers_done' => 0,
                    'stores_left' => max(0, (int)($row['store_target'] ?? 0)),
                    'freezers_left' => max(0, (int)($row['freezer_target'] ?? 0)),
                    'pct' => 0,
                    'is_complete' => false,
                ];
            }
            if (($row['status'] ?? '') === 'open') {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Latest open task for user+zone (avoids duplicate assigns from tasks.php).
     */
    public static function findOpenForUserZone(int $userId, string $zone): ?array {
        self::ensureTable();
        $zone = strtoupper(trim($zone));
        if ($userId < 1 || $zone === '' || !in_array($zone, AppConfig::zones(), true)) {
            return null;
        }
        $pdo = Database::getConnection();
        $st = $pdo->prepare(
            "SELECT t.*, u.`name` AS user_name
             FROM `field_tasks` t
             LEFT JOIN `users` u ON u.`id` = t.`assigned_user_id`
             WHERE t.`assigned_user_id` = :uid AND t.`zone` = :zone AND t.`status` = 'open'
             ORDER BY t.`id` DESC
             LIMIT 1"
        );
        $st->execute(['uid' => $userId, 'zone' => $zone]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Create a new open task; snapshots current store/freezer counts as baseline.
     *
     * @see updateTargets() Admin raise/lower counts without losing progress baseline
     */
    public static function assign(
        string $zone,
        int $userId,
        int $storeTarget,
        int $freezerTarget,
        ?int $createdBy = null,
        ?string $notes = null
    ): array {
        self::ensureTable();
        $zone = strtoupper(trim($zone));
        if ($zone === '' || !in_array($zone, AppConfig::zones(), true)) {
            throw new Exception('Select a valid zone.');
        }
        if ($userId < 1) {
            throw new Exception('Select a user.');
        }
        $storeTarget = max(0, $storeTarget);
        $freezerTarget = max(0, $freezerTarget);
        if ($storeTarget < 1 && $freezerTarget < 1) {
            throw new Exception('Enter at least 1 store or freezer target.');
        }

        $user = User::findById($userId);
        if (!$user) {
            throw new Exception('User not found.');
        }
        if (($user['role'] ?? '') !== AppConfig::ROLE_TECHNICIAN) {
            throw new Exception('Assign tasks to technicians only.');
        }
        if (strtolower((string)($user['status'] ?? 'active')) !== 'active') {
            throw new Exception('Selected user is not active.');
        }

        $storesBase = self::countStoresForUser($userId, $zone);
        $freezersBase = self::countFreezersForUser($userId, $zone);

        $pdo = Database::getConnection();
        $st = $pdo->prepare("
            INSERT INTO `field_tasks`
                (`zone`, `assigned_user_id`, `store_target`, `freezer_target`,
                 `stores_baseline`, `freezers_baseline`, `notes`, `status`, `created_by`)
            VALUES
                (:zone, :uid, :st, :ft, :sb, :fb, :notes, 'open', :by)
        ");
        $st->execute([
            'zone' => $zone,
            'uid' => $userId,
            'st' => $storeTarget,
            'ft' => $freezerTarget,
            'sb' => $storesBase,
            'fb' => $freezersBase,
            'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            'by' => $createdBy,
        ]);
        $id = (int)$pdo->lastInsertId();
        $row = self::findById($id);
        if (!$row) {
            throw new Exception('Could not create task.');
        }
        return $row;
    }

    /**
     * Admin raise/lower store & freezer targets (tasks.php Save / Edit).
     * Completing work → done; raising target again → reopen.
     */
    public static function updateTargets(
        int $id,
        int $storeTarget,
        int $freezerTarget,
        ?string $notes = null
    ): array {
        self::ensureTable();
        $task = self::findById($id);
        if (!$task) {
            throw new Exception('Task not found.');
        }
        $storeTarget = max(0, $storeTarget);
        $freezerTarget = max(0, $freezerTarget);
        if ($storeTarget < 1 && $freezerTarget < 1) {
            throw new Exception('Enter at least 1 store or freezer target.');
        }

        $pdo = Database::getConnection();
        $params = [
            'st' => $storeTarget,
            'ft' => $freezerTarget,
            'id' => $id,
        ];
        $notesSql = '';
        if ($notes !== null) {
            $notesSql = ', `notes` = :notes';
            $params['notes'] = trim($notes) !== '' ? trim($notes) : null;
        }
        $st = $pdo->prepare("
            UPDATE `field_tasks`
            SET `store_target` = :st, `freezer_target` = :ft{$notesSql}
            WHERE `id` = :id
        ");
        $st->execute($params);

        $fresh = self::findById($id);
        if (!$fresh) {
            throw new Exception('Could not update task.');
        }
        $progress = self::progress($fresh);
        if ($progress['is_complete']) {
            self::setStatus($id, 'done');
        } elseif (($fresh['status'] ?? '') === 'done' || ($fresh['status'] ?? '') === 'cancelled') {
            // Raised target / still work left → reopen
            self::setStatus($id, 'open');
        }
        $out = self::findById($id);
        if (!$out) {
            throw new Exception('Could not reload task.');
        }
        return $out;
    }

    public static function setStatus(int $id, string $status): bool {
        if ($id < 1 || !in_array($status, ['open', 'done', 'cancelled'], true)) {
            return false;
        }
        try {
            self::ensureTable();
            $pdo = Database::getConnection();
            $st = $pdo->prepare("UPDATE `field_tasks` SET `status` = :s WHERE `id` = :id");
            return $st->execute(['s' => $status, 'id' => $id]);
        } catch (\Throwable $e) {
            \App\Services\AppLogger::exception($e, 'field_task.set_status', ['id' => $id, 'status' => $status]);
            return false;
        }
    }

    public static function delete(int $id): bool {
        if ($id < 1) {
            return false;
        }
        try {
            self::ensureTable();
            $pdo = Database::getConnection();
            $st = $pdo->prepare("DELETE FROM `field_tasks` WHERE `id` = :id");
            return $st->execute(['id' => $id]);
        } catch (\Throwable $e) {
            \App\Services\AppLogger::exception($e, 'field_task.delete', ['id' => $id]);
            return false;
        }
    }
}
