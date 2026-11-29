<?php
namespace App\Models;

use App\Config\AppConfig;
use App\Config\Database;
use PDO;

/**
 * Access master by user type (role), with optional per-user extra access.
 *
 * Developer notes:
 * - Feature chips live in User::accessFeatureDefs() / defaultFeaturesForRole().
 * - ensureTable() seeds missing roles and runs migrations:
 *   ensureTasksAccessForAdmin() — Super Admin gets Tasks menu chips
 *   ensureTechnicianDefaultAccess() — field defaults ON; Live tracking OFF once
 * - UI: access_master.php · nav checks: AuthService::canFeature()
 *
 * @see User::accessFeatureDefs()
 * @see access_master.php
 * @see tasks.php
 * @see field_home.php
 */
class RoleAccess {
    private static bool $ensured = false;

    public static function ensureTable(): void {
        if (self::$ensured) {
            return;
        }
        $pdo = Database::getConnection();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `role_access` (
                `role` VARCHAR(32) NOT NULL,
                `permissions` JSON NOT NULL,
                `role_name` VARCHAR(80) NULL,
                `description` VARCHAR(255) NULL,
                `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`role`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        try {
            $cols = $pdo->query('SHOW COLUMNS FROM `role_access`')->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if (!in_array('role_name', $cols, true)) {
                $pdo->exec("ALTER TABLE `role_access` ADD COLUMN `role_name` VARCHAR(80) NULL AFTER `permissions`");
            }
            if (!in_array('description', $cols, true)) {
                $pdo->exec("ALTER TABLE `role_access` ADD COLUMN `description` VARCHAR(255) NULL AFTER `role_name`");
            }
        } catch (\Throwable $e) {
            // columns already present
        }
        self::$ensured = true;
        RoleMaster::ensureTable();
        self::seedMissingDefaults();
        self::ensureTasksAccessForAdmin();
        self::ensureTechnicianDefaultAccess();
        User::ensurePermissionsOverrideColumn();
    }

    /** One-time: turn on Tasks menu for Super Admin if missing in saved Access master. */
    private static function ensureTasksAccessForAdmin(): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare('SELECT `permissions` FROM `role_access` WHERE `role` = :r LIMIT 1');
            $stmt->execute(['r' => AppConfig::ROLE_SUPER_ADMIN]);
            $raw = $stmt->fetchColumn();
            if ($raw === false) {
                return;
            }
            $data = json_decode((string)$raw, true);
            if (!is_array($data)) {
                return;
            }
            $features = is_array($data['features'] ?? null) ? $data['features'] : [];
            $need = ['menu_tasks_view', 'menu_tasks_create', 'menu_tasks_update'];
            $changed = false;
            foreach ($need as $key) {
                if (!array_key_exists($key, $features) || empty($features[$key])) {
                    $features[$key] = true;
                    $changed = true;
                }
            }
            if (!$changed) {
                return;
            }
            $data['features'] = $features;
            $data['view'] = true;
            $data['create'] = true;
            $data['update'] = true;
            $norm = User::normalizePermissions($data, AppConfig::ROLE_SUPER_ADMIN);
            $json = User::encodePermissions($norm);
            $upd = $pdo->prepare('UPDATE `role_access` SET `permissions` = :p WHERE `role` = :r');
            $upd->execute(['p' => $json, 'r' => AppConfig::ROLE_SUPER_ADMIN]);
            $updUsers = $pdo->prepare(
                'UPDATE `users` SET `permissions` = :p
                 WHERE `role` = :r AND IFNULL(`permissions_override`, 0) = 0'
            );
            $updUsers->execute(['p' => $json, 'r' => AppConfig::ROLE_SUPER_ADMIN]);
        } catch (\Throwable $e) {
            // non-fatal
        }
    }

    /**
     * Keep Technician Access master defaults checked:
     * Home, Assets view/create/update, Scan, QR, AMC — not admin menus / delete / Tasks.
     * Live tracking (menu_tracking_view) forced OFF once via _tech_tracking_migrated flag.
     *
     * @see User::defaultFeaturesForRole()
     * @see field_home.php
     */
    private static function ensureTechnicianDefaultAccess(): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $role = AppConfig::ROLE_TECHNICIAN;
            $defaults = User::normalizePermissions(null, $role);
            $defaultFeatures = $defaults['features'] ?? User::defaultFeaturesForRole($role);

            $pdo = Database::getConnection();
            $stmt = $pdo->prepare('SELECT `permissions` FROM `role_access` WHERE `role` = :r LIMIT 1');
            $stmt->execute(['r' => $role]);
            $raw = $stmt->fetchColumn();

            $data = [];
            if ($raw !== false && is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }

            $features = is_array($data['features'] ?? null) ? $data['features'] : [];
            $changed = false;

            $mustOn = [
                'menu_home_view',
                'menu_assets_view',
                'menu_assets_create',
                'menu_assets_update',
                'menu_scan_view',
                'menu_scan_create',
                'menu_qr_view',
                'menu_qr_create',
                'menu_amc_update',
            ];

            // Broken / never seeded matrix → apply full technician defaults once
            $missingMust = 0;
            foreach ($mustOn as $key) {
                if (!array_key_exists($key, $features)) {
                    $missingMust++;
                }
            }
            $broken = ($raw === false)
                || $features === []
                || $missingMust >= 3
                || (array_key_exists('menu_assets_view', $features) && $features['menu_assets_view'] === false
                    && $missingMust > 0);

            if ($broken) {
                $features = $defaultFeatures;
                $features['menu_tracking_view'] = false;
                $data['view'] = true;
                $data['create'] = true;
                $data['update'] = true;
                if (!array_key_exists('delete', $data)) {
                    $data['delete'] = false;
                }
                $data['_tech_tracking_migrated'] = 1;
                $changed = true;
            } else {
                // Only fill NEW keys from defaults — don't re-check admin unchecked boxes
                foreach ($defaultFeatures as $key => $on) {
                    if (!array_key_exists($key, $features)) {
                        $features[$key] = (bool)$on;
                        $changed = true;
                    }
                }
                // One-time: old default had Live tracking on — turn off (can re-enable in Access master)
                if (empty($data['_tech_tracking_migrated'])) {
                    if (!empty($features['menu_tracking_view'])) {
                        $features['menu_tracking_view'] = false;
                        $changed = true;
                    }
                    $data['_tech_tracking_migrated'] = 1;
                    $changed = true;
                }
                foreach (['view', 'create', 'update'] as $k) {
                    if (!array_key_exists($k, $data)) {
                        $data[$k] = true;
                        $changed = true;
                    }
                }
                if (!array_key_exists('delete', $data)) {
                    $data['delete'] = false;
                    $changed = true;
                }
            }

            if (!$changed && $raw !== false) {
                return;
            }

            $data['features'] = $features;
            $norm = User::normalizePermissions($data, $role);
            if ($broken) {
                foreach ($mustOn as $key) {
                    $norm['features'][$key] = true;
                }
                $norm['view'] = true;
                $norm['create'] = true;
                $norm['update'] = true;
            }
            $json = User::encodePermissions($norm);
            $payload = json_decode($json, true);
            if (!is_array($payload)) {
                $payload = [];
            }
            $payload['_tech_tracking_migrated'] = 1;
            // After migrate / broken reset, tracking stays off unless admin checks it later
            if ($broken || empty($data['_tech_tracking_migrated'])) {
                $payload['features']['menu_tracking_view'] = false;
            }
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES);

            $upd = $pdo->prepare(
                'INSERT INTO `role_access` (`role`, `permissions`) VALUES (:r, :p)
                 ON DUPLICATE KEY UPDATE `permissions` = VALUES(`permissions`)'
            );
            $upd->execute(['r' => $role, 'p' => $json]);

            User::ensurePermissionsOverrideColumn();
            $updUsers = $pdo->prepare(
                'UPDATE `users` SET `permissions` = :p
                 WHERE `role` = :r AND IFNULL(`permissions_override`, 0) = 0'
            );
            $updUsers->execute(['p' => $json, 'r' => $role]);
        } catch (\Throwable $e) {
            // non-fatal
        }
    }

    /** Short display name from role master. */
    public static function defaultRoleName(string $role): string {
        return RoleMaster::displayName($role);
    }

    public static function defaultDescription(string $role): string {
        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            return 'Super Admin – dashboard, users, approvals, reports (customize with checkboxes).';
        }
        if ($role === AppConfig::ROLE_VIEWER) {
            return 'Viewer – view assets / tracking only (customize with checkboxes).';
        }
        return 'Technician – field scan, register, AMC (customize with checkboxes).';
    }

    /** @return array{role_name:string,description:string} */
    public static function metaForRole(string $role): array {
        self::ensureTable();
        if (!in_array($role, AppConfig::allowedRoles(), true)) {
            $role = AppConfig::ROLE_TECHNICIAN;
        }
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT `role_name`, `description` FROM `role_access` WHERE `role` = :r LIMIT 1');
        $stmt->execute(['r' => $role]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $name = trim((string)($row['role_name'] ?? ''));
        $desc = trim((string)($row['description'] ?? ''));
        return [
            'role_name' => $name !== '' ? $name : self::defaultRoleName($role),
            'description' => $desc !== '' ? $desc : self::defaultDescription($role),
        ];
    }

    /** Insert default matrix for any role not yet saved. */
    private static function seedMissingDefaults(): void {
        $pdo = Database::getConnection();
        foreach (AppConfig::allowedRoles() as $role) {
            $stmt = $pdo->prepare('SELECT 1 FROM `role_access` WHERE `role` = :r LIMIT 1');
            $stmt->execute(['r' => $role]);
            if ($stmt->fetchColumn()) {
                continue;
            }
            $perms = User::normalizePermissions(null, $role);
            $ins = $pdo->prepare('INSERT INTO `role_access` (`role`, `permissions`) VALUES (:r, :p)');
            $ins->execute([
                'r' => $role,
                'p' => User::encodePermissions($perms),
            ]);
        }
    }

    /**
     * @return array{view:bool,create:bool,update:bool,delete:bool,features:array<string,bool>}
     */
    public static function forRole(string $role): array {
        self::ensureTable();
        if (!in_array($role, AppConfig::allowedRoles(), true)) {
            $role = AppConfig::ROLE_TECHNICIAN;
        }
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT `permissions` FROM `role_access` WHERE `role` = :r LIMIT 1');
        $stmt->execute(['r' => $role]);
        $raw = $stmt->fetchColumn();
        return User::normalizePermissions($raw !== false ? $raw : null, $role);
    }

    /** Users of a type for the Access master dropdown. */
    public static function usersForRole(string $role): array {
        self::ensureTable();
        if (!in_array($role, AppConfig::allowedRoles(), true)) {
            return [];
        }
        User::ensurePermissionsOverrideColumn();
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT `id`, `name`, `email`, `role`, `status`, `permissions`, `permissions_override`
             FROM `users`
             WHERE `role` = :r
             ORDER BY `name` ASC, `id` ASC'
        );
        $stmt->execute(['r' => $role]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function userHasOverride(array $userRow): bool {
        return !empty($userRow['permissions_override'])
            || (isset($userRow['permissions_override']) && (int)$userRow['permissions_override'] === 1);
    }

    /**
     * Effective access for one account: custom override if set, else role default.
     *
     * @return array{view:bool,create:bool,update:bool,delete:bool,features:array<string,bool>}
     */
    public static function forUser(?array $userRow): array {
        self::ensureTable();
        if (!$userRow) {
            return User::normalizePermissions(null, AppConfig::ROLE_TECHNICIAN);
        }
        $role = (string)($userRow['role'] ?? AppConfig::ROLE_TECHNICIAN);
        if (!in_array($role, AppConfig::allowedRoles(), true)) {
            $role = AppConfig::ROLE_TECHNICIAN;
        }
        if (self::userHasOverride($userRow)) {
            return User::normalizePermissions($userRow['permissions'] ?? null, $role);
        }
        return self::forRole($role);
    }

    /**
     * Save Access master for a user type.
     * Syncs only users without a personal override (extra access).
     *
     * @param array{view?:bool,create?:bool,update?:bool,delete?:bool,features?:array<string,bool>} $perms
     * @return array{success:bool,error?:string,synced?:int}
     */
    /**
     * @param array{view?:bool,create?:bool,update?:bool,delete?:bool,features?:array<string,bool>} $perms
     * @param array{role_name?:string,description?:string} $meta
     */
    public static function save(string $role, array $perms, array $meta = []): array {
        self::ensureTable();
        if (!in_array($role, AppConfig::allowedRoles(), true)) {
            return ['success' => false, 'error' => 'Invalid user type.'];
        }
        $norm = User::normalizePermissions($perms, $role);
        $json = User::encodePermissions($norm);
        // Keep migrate flag so ensure() does not turn Live tracking off again after admin opts in
        if ($role === AppConfig::ROLE_TECHNICIAN) {
            $payload = json_decode($json, true);
            if (is_array($payload)) {
                $payload['_tech_tracking_migrated'] = 1;
                $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
            }
        }
        $roleName = trim((string)($meta['role_name'] ?? ''));
        if ($roleName === '') {
            $roleName = self::defaultRoleName($role);
        }
        $description = trim((string)($meta['description'] ?? ''));
        if ($description === '') {
            $description = self::defaultDescription($role);
        }
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO `role_access` (`role`, `permissions`, `role_name`, `description`)
             VALUES (:r, :p, :n, :d)
             ON DUPLICATE KEY UPDATE
                `permissions` = VALUES(`permissions`),
                `role_name` = VALUES(`role_name`),
                `description` = VALUES(`description`)'
        );
        $stmt->execute(['r' => $role, 'p' => $json, 'n' => $roleName, 'd' => $description]);

        $synced = 0;
        try {
            User::ensurePermissionsOverrideColumn();
            $upd = $pdo->prepare(
                'UPDATE `users` SET `permissions` = :p
                 WHERE `role` = :r AND IFNULL(`permissions_override`, 0) = 0'
            );
            $upd->execute(['p' => $json, 'r' => $role]);
            $synced = (int)$upd->rowCount();
        } catch (\Throwable $e) {
            // Role row saved; user sync is best-effort
        }

        return ['success' => true, 'synced' => $synced];
    }

    /**
     * Extra / custom access for one user (keeps their matrix even if role default changes).
     *
     * @param array{view?:bool,create?:bool,update?:bool,delete?:bool,features?:array<string,bool>} $perms
     * @return array{success:bool,error?:string}
     */
    public static function saveForUser(int $userId, array $perms): array {
        self::ensureTable();
        $user = User::findById($userId);
        if (!$user) {
            return ['success' => false, 'error' => 'User not found.'];
        }
        $role = (string)($user['role'] ?? AppConfig::ROLE_TECHNICIAN);
        $norm = User::normalizePermissions($perms, $role);
        $json = User::encodePermissions($norm);
        User::ensurePermissionsOverrideColumn();
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'UPDATE `users` SET `permissions` = :p, `permissions_override` = 1 WHERE `id` = :id'
        );
        $stmt->execute(['p' => $json, 'id' => $userId]);
        return ['success' => true];
    }

    /** Drop personal override — user follows role Access master again. */
    public static function clearUserOverride(int $userId): array {
        self::ensureTable();
        $user = User::findById($userId);
        if (!$user) {
            return ['success' => false, 'error' => 'User not found.'];
        }
        $role = (string)($user['role'] ?? AppConfig::ROLE_TECHNICIAN);
        $json = User::encodePermissions(self::forRole($role));
        User::ensurePermissionsOverrideColumn();
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'UPDATE `users` SET `permissions` = :p, `permissions_override` = 0 WHERE `id` = :id'
        );
        $stmt->execute(['p' => $json, 'id' => $userId]);
        return ['success' => true];
    }
}
