<?php
namespace App\Models;

use App\Config\AppConfig;
use App\Config\Database;
use PDO;

/**
 * Role master — system roles + custom roles created in Access master.
 */
class RoleMaster {
    private static bool $ensured = false;

    /** Built-in roles that cannot be deleted. */
    public static function systemRoleCodes(): array {
        return [
            AppConfig::ROLE_SUPER_ADMIN,
            AppConfig::ROLE_TECHNICIAN,
            AppConfig::ROLE_VIEWER,
        ];
    }

    public static function ensureTable(): void {
        if (self::$ensured) {
            return;
        }
        $pdo = Database::getConnection();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `roles` (
                `code` VARCHAR(32) NOT NULL,
                `name` VARCHAR(80) NOT NULL,
                `is_system` TINYINT(1) NOT NULL DEFAULT 0,
                `sort_order` INT NOT NULL DEFAULT 100,
                `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        self::$ensured = true;
        self::seedSystemRoles();
        User::ensureRoleColumn();
    }

    private static function seedSystemRoles(): void {
        $defaults = [
            [AppConfig::ROLE_SUPER_ADMIN, 'Super Admin', 1, 10],
            [AppConfig::ROLE_TECHNICIAN, 'Technician', 1, 20],
            [AppConfig::ROLE_VIEWER, 'Viewer', 1, 30],
        ];
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO `roles` (`code`, `name`, `is_system`, `sort_order`)
             VALUES (:c, :n, :s, :o)'
        );
        foreach ($defaults as [$code, $name, $sys, $ord]) {
            $stmt->execute(['c' => $code, 'n' => $name, 's' => $sys, 'o' => $ord]);
        }
    }

    /** @return list<array{value:string,label:string,is_system:bool}> */
    public static function getUserRoles(): array {
        self::ensureTable();
        try {
            $pdo = Database::getConnection();
            $rows = $pdo->query(
                'SELECT `code`, `name`, `is_system` FROM `roles` ORDER BY `sort_order` ASC, `name` ASC'
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($rows === []) {
                return self::fallbackRoles();
            }
            $out = [];
            foreach ($rows as $row) {
                $code = (string)$row['code'];
                $name = trim((string)$row['name']);
                $out[] = [
                    'value' => $code,
                    'label' => $name !== '' ? $name : $code,
                    'is_system' => !empty($row['is_system']),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            return self::fallbackRoles();
        }
    }

    /** @return list<array{value:string,label:string,is_system:bool}> */
    private static function fallbackRoles(): array {
        return [
            ['value' => AppConfig::ROLE_SUPER_ADMIN, 'label' => 'Super Admin', 'is_system' => true],
            ['value' => AppConfig::ROLE_TECHNICIAN, 'label' => 'Technician', 'is_system' => true],
            ['value' => AppConfig::ROLE_VIEWER, 'label' => 'Viewer', 'is_system' => true],
        ];
    }

    /** @return list<string> */
    public static function allowedCodes(): array {
        return array_column(self::getUserRoles(), 'value');
    }

    public static function isAllowed(string $code): bool {
        return in_array($code, self::allowedCodes(), true);
    }

    public static function isSystem(string $code): bool {
        return in_array($code, self::systemRoleCodes(), true);
    }

    public static function displayName(string $code): string {
        foreach (self::getUserRoles() as $r) {
            if ($r['value'] === $code) {
                return (string)$r['label'];
            }
        }
        return ucwords(str_replace('_', ' ', $code));
    }

    /** Slug for new role code: letters, numbers, underscore. */
    public static function slugify(string $name): string {
        $s = strtolower(trim($name));
        $s = preg_replace('/[^a-z0-9]+/', '_', $s) ?? '';
        $s = trim($s, '_');
        if ($s === '') {
            $s = 'role';
        }
        if (strlen($s) > 32) {
            $s = substr($s, 0, 32);
            $s = rtrim($s, '_');
        }
        // reserved / system
        if (in_array($s, self::systemRoleCodes(), true) || $s === 'admin' || $s === 'role') {
            $s = 'custom_' . $s;
            if (strlen($s) > 32) {
                $s = substr($s, 0, 32);
            }
        }
        return $s;
    }

    /**
     * Create a custom role and seed Access master defaults.
     *
     * @return array{success:bool,error?:string,code?:string}
     */
    public static function create(string $name, string $copyFrom = ''): array {
        self::ensureTable();
        RoleAccess::ensureTable();

        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name === '' || strlen($name) < 2) {
            return ['success' => false, 'error' => 'Enter a role name (at least 2 characters).'];
        }
        if (strlen($name) > 80) {
            return ['success' => false, 'error' => 'Role name is too long.'];
        }
        if (!preg_match("/^[A-Za-z][A-Za-z0-9 .'\\-]{0,78}$/", $name)) {
            return ['success' => false, 'error' => 'Role name: letters, numbers, spaces only.'];
        }

        $code = self::slugify($name);
        $pdo = Database::getConnection();
        $base = $code;
        $n = 2;
        while (true) {
            $chk = $pdo->prepare('SELECT 1 FROM `roles` WHERE `code` = :c LIMIT 1');
            $chk->execute(['c' => $code]);
            if (!$chk->fetchColumn()) {
                break;
            }
            $suffix = '_' . $n;
            $code = substr($base, 0, max(1, 32 - strlen($suffix))) . $suffix;
            $n++;
            if ($n > 50) {
                return ['success' => false, 'error' => 'Could not create a unique role code.'];
            }
        }

        if ($copyFrom === '' || !self::isAllowed($copyFrom)) {
            $copyFrom = AppConfig::ROLE_VIEWER;
        }
        $perms = RoleAccess::forRole($copyFrom);

        try {
            $ins = $pdo->prepare(
                'INSERT INTO `roles` (`code`, `name`, `is_system`, `sort_order`)
                 VALUES (:c, :n, 0, 100)'
            );
            $ins->execute(['c' => $code, 'n' => $name]);
            RoleAccess::save($code, $perms, ['role_name' => $name]);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'Could not create role.'];
        }

        return ['success' => true, 'code' => $code];
    }

    /**
     * Delete a custom role (not system). Fails if users still assigned.
     *
     * @return array{success:bool,error?:string}
     */
    public static function delete(string $code): array {
        self::ensureTable();
        if (self::isSystem($code) || !self::isAllowed($code)) {
            return ['success' => false, 'error' => 'System roles cannot be deleted.'];
        }
        $pdo = Database::getConnection();
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM `users` WHERE `role` = :r');
        $cnt->execute(['r' => $code]);
        if ((int)$cnt->fetchColumn() > 0) {
            return ['success' => false, 'error' => 'Reassign users off this role before deleting.'];
        }
        $pdo->prepare('DELETE FROM `roles` WHERE `code` = :c AND `is_system` = 0')->execute(['c' => $code]);
        try {
            $pdo->prepare('DELETE FROM `role_access` WHERE `role` = :r')->execute(['r' => $code]);
        } catch (\Throwable $e) {
            // ignore
        }
        return ['success' => true];
    }
}
