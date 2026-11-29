<?php
namespace App\Models;

use App\Config\Database;
use App\Config\AppConfig;
use PDO;

class User {

    /** Ensure users.role is VARCHAR so Access master custom roles can be assigned. */
    public static function ensureRoleColumn(): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = Database::getConnection();
            // VARCHAR allows custom roles from Access master (not only fixed ENUM)
            $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` VARCHAR(32) NOT NULL DEFAULT 'super_admin'");
        } catch (\Throwable $e) {
            // column already updated or DB unavailable
        }
        self::ensureAreaColumns();
    }

    /** Ensure users.zone / users.city for area-scoped field users. */
    public static function ensureAreaColumns(): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = Database::getConnection();
            $cols = $pdo->query('SHOW COLUMNS FROM `users`')->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if (!in_array('zone', $cols, true)) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `zone` VARCHAR(20) NULL AFTER `phone`");
            }
            if (!in_array('city', $cols, true)) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `city` VARCHAR(100) NULL AFTER `zone`");
            }
        } catch (\Throwable $e) {
            // columns already present or DB unavailable
        }
        self::ensurePermissionsColumn();
    }

    /** JSON access flags: view / create / update / delete (technician master checkboxes). */
    public static function ensurePermissionsColumn(): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = Database::getConnection();
            $cols = $pdo->query('SHOW COLUMNS FROM `users`')->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if (!in_array('permissions', $cols, true)) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `permissions` TEXT NULL AFTER `city`");
            }
        } catch (\Throwable $e) {
            // column already present or DB unavailable
        }
        self::ensurePermissionsOverrideColumn();
    }

    /** 1 = Access master gave this user personal / extra access (not only role default). */
    public static function ensurePermissionsOverrideColumn(): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = Database::getConnection();
            $cols = $pdo->query('SHOW COLUMNS FROM `users`')->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if (!in_array('permissions_override', $cols, true)) {
                $pdo->exec(
                    "ALTER TABLE `users` ADD COLUMN `permissions_override` TINYINT(1) NOT NULL DEFAULT 0 AFTER `permissions`"
                );
            }
        } catch (\Throwable $e) {
            // column already present or DB unavailable
        }
    }

    /** @return list<string> */
    public static function permissionKeys(): array {
        return ['view', 'create', 'update', 'delete'];
    }

    /**
     * Access allows chips: every menu × CRUD that applies.
     * Access master menu×CRUD chips (sidebar / More / bottom nav).
     * group = view|create|update|delete ; menu = sidebar section key.
     * Defaults per role: defaultFeaturesForRole(). DB sync: RoleAccess::ensureTable().
     *
     * @see access_master.php
     * @see AuthService::canFeature()
     * @see includes/header.php
     * @see field_home.php  menu_home_view
     * @see tasks.php       menu_tasks_*
     * @return array<string, array{group:string,menu:string,label:string,hint:string}>
     */
    public static function accessFeatureDefs(): array {
        return [
            // Home → field_home.php (technician); chip menu_home_view
            'menu_home_view' => ['group' => 'view', 'menu' => 'Home', 'label' => 'Home – View', 'hint' => 'Technician Home / my tasks'],
            // Dashboard
            'menu_dashboard_view' => ['group' => 'view', 'menu' => 'Dashboard', 'label' => 'Dashboard – View', 'hint' => 'Admin dashboard'],
            // Freezer Assets
            'menu_assets_view' => ['group' => 'view', 'menu' => 'Freezer Assets', 'label' => 'Freezer Assets – View', 'hint' => 'List + open profile'],
            'menu_assets_create' => ['group' => 'create', 'menu' => 'Freezer Assets', 'label' => 'Freezer Assets – Create', 'hint' => 'Register new freezer / store'],
            'menu_assets_update' => ['group' => 'update', 'menu' => 'Freezer Assets', 'label' => 'Freezer Assets – Update', 'hint' => 'Edit profile / KYC'],
            'menu_assets_delete' => ['group' => 'delete', 'menu' => 'Freezer Assets', 'label' => 'Freezer Assets – Delete', 'hint' => 'Delete profile'],
            // Live tracking — technician default OFF (RoleAccess migrate); enable via Access master
            'menu_tracking_view' => ['group' => 'view', 'menu' => 'Live tracking', 'label' => 'Live tracking – View', 'hint' => 'Elixia / SIM map'],
            // Scan QR
            'menu_scan_view' => ['group' => 'view', 'menu' => 'Scan QR', 'label' => 'Scan QR – View', 'hint' => 'Open scanner'],
            'menu_scan_create' => ['group' => 'create', 'menu' => 'Scan QR', 'label' => 'Scan QR – Create', 'hint' => 'Scan blank → register'],
            // QR Management → blank_qr.php
            'menu_qr_view' => ['group' => 'view', 'menu' => 'QR Management', 'label' => 'QR Management – View', 'hint' => 'Blank QR list / print'],
            'menu_qr_create' => ['group' => 'create', 'menu' => 'QR Management', 'label' => 'QR Management – Create', 'hint' => 'Generate blank QR batch'],
            // Tasks admin → tasks.php (technician sees targets on Home only)
            'menu_tasks_view' => ['group' => 'view', 'menu' => 'Tasks', 'label' => 'Tasks – View', 'hint' => 'See allocation list'],
            'menu_tasks_create' => ['group' => 'create', 'menu' => 'Tasks', 'label' => 'Tasks – Create', 'hint' => 'Assign store + SIM targets'],
            'menu_tasks_update' => ['group' => 'update', 'menu' => 'Tasks', 'label' => 'Tasks – Update', 'hint' => 'Edit counts / done / cancel'],
            // AMC
            'menu_amc_update' => ['group' => 'update', 'menu' => 'AMC', 'label' => 'AMC – Update', 'hint' => 'Do AMC on store'],
            // Reports
            'menu_reports_view' => ['group' => 'view', 'menu' => 'Import / Export', 'label' => 'Import / Export – View', 'hint' => 'CSV import & data export'],
            // Manage Users
            'menu_users_view' => ['group' => 'view', 'menu' => 'Manage Users', 'label' => 'Manage Users – View', 'hint' => 'User directory'],
            'menu_users_create' => ['group' => 'create', 'menu' => 'Manage Users', 'label' => 'Manage Users – Create', 'hint' => 'Add user'],
            'menu_users_update' => ['group' => 'update', 'menu' => 'Manage Users', 'label' => 'Manage Users – Update', 'hint' => 'Edit / on-off'],
            'menu_users_delete' => ['group' => 'delete', 'menu' => 'Manage Users', 'label' => 'Manage Users – Delete', 'hint' => 'Delete user'],
            // Access master
            'menu_access_view' => ['group' => 'view', 'menu' => 'Access master', 'label' => 'Access master – View', 'hint' => 'Open access page'],
            'menu_access_update' => ['group' => 'update', 'menu' => 'Access master', 'label' => 'Access master – Update', 'hint' => 'Change role access'],
            // Logs
            'menu_logs_view' => ['group' => 'view', 'menu' => 'Logs', 'label' => 'Logs – View', 'hint' => 'Admin logs'],
        ];
    }

    /** @return list<string> */
    public static function accessFeatureKeys(): array {
        return array_keys(self::accessFeatureDefs());
    }

    /**
     * Menu section order for Access allows UI.
     * @return list<string>
     */
    public static function accessMenuOrder(): array {
        return [
            'Home',
            'Dashboard',
            'Freezer Assets',
            'Live tracking',
            'Scan QR',
            'QR Management',
            'Tasks',
            'AMC',
            'Import / Export',
            'Manage Users',
            'Access master',
            'Logs',
        ];
    }

    /** Map old Access master keys → new menu×CRUD keys. */
    private static function legacyFeatureMap(): array {
        return [
            'assets' => 'menu_assets_view',
            'tracking' => 'menu_tracking_view',
            'qr_print' => 'menu_qr_view',
            'register' => 'menu_assets_create',
            'blank_qr' => 'menu_qr_create',
            'edit_profile' => 'menu_assets_update',
            'amc' => 'menu_amc_update',
            'delete_profile' => 'menu_assets_delete',
        ];
    }

    /**
     * Default Access chips per role (seeded into role_access / new users).
     * Technician: Home ON, Live tracking OFF, Tasks OFF (see targets on field_home).
     *
     * @see RoleAccess::ensureTechnicianDefaultAccess()
     * @return array<string,bool>
     */
    public static function defaultFeaturesForRole(string $role): array {
        $crud = self::defaultPermissionsForRole($role);
        $out = [];
        foreach (self::accessFeatureDefs() as $key => $def) {
            $out[$key] = !empty($crud[$def['group']]);
        }
        // Non–super-admin: admin menus off by default
        if ($role !== AppConfig::ROLE_SUPER_ADMIN) {
            foreach ([
                'menu_dashboard_view',
                'menu_reports_view',
                'menu_users_view', 'menu_users_create', 'menu_users_update', 'menu_users_delete',
                'menu_access_view', 'menu_access_update',
                'menu_logs_view',
                'menu_tasks_view', 'menu_tasks_create', 'menu_tasks_update',
            ] as $adminKey) {
                $out[$adminKey] = false;
            }
        }
        if ($role === AppConfig::ROLE_VIEWER) {
            foreach (self::accessFeatureDefs() as $key => $def) {
                $out[$key] = ($def['group'] === 'view') && !empty($out[$key]);
            }
            $out['menu_assets_view'] = true;
            $out['menu_tracking_view'] = true;
            $out['menu_scan_view'] = true;
        }
        if ($role === AppConfig::ROLE_TECHNICIAN) {
            // Field defaults — these stay checked in Access master
            foreach (array_keys($out) as $key) {
                $out[$key] = false;
            }
            $out['menu_home_view'] = true;
            $out['menu_assets_view'] = true;
            $out['menu_assets_create'] = true;
            $out['menu_assets_update'] = true;
            $out['menu_assets_delete'] = false;
            $out['menu_tracking_view'] = false; // can enable via Access master
            $out['menu_scan_view'] = true;
            $out['menu_scan_create'] = true;
            $out['menu_qr_view'] = true;
            $out['menu_qr_create'] = true;
            $out['menu_amc_update'] = true;
            // Task assign is admin-only; technician sees own targets on Home
            $out['menu_tasks_view'] = false;
            $out['menu_tasks_create'] = false;
            $out['menu_tasks_update'] = false;
        }
        return $out;
    }

    /**
     * Default access by role.
     * Technician: view+create+update (delete off until admin checks it).
     * Viewer: view only. Super admin: all.
     *
     * @return array{view:bool,create:bool,update:bool,delete:bool}
     */
    public static function defaultPermissionsForRole(string $role): array {
        if ($role === AppConfig::ROLE_SUPER_ADMIN) {
            return ['view' => true, 'create' => true, 'update' => true, 'delete' => true];
        }
        if ($role === AppConfig::ROLE_VIEWER) {
            return ['view' => true, 'create' => false, 'update' => false, 'delete' => false];
        }
        if ($role === AppConfig::ROLE_TECHNICIAN) {
            return ['view' => true, 'create' => true, 'update' => true, 'delete' => false];
        }
        // Custom roles: start view-only (Access master can expand)
        return ['view' => true, 'create' => false, 'update' => false, 'delete' => false];
    }

    private static function truthy($v): bool {
        return ($v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'yes');
    }

    /**
     * Build CRUD + feature flags from POST (Access master checkboxes).
     * @param array<string,mixed> $post
     * @return array{view:bool,create:bool,update:bool,delete:bool,features:array<string,bool>}
     */
    public static function permissionsFromPost(array $post, string $role = AppConfig::ROLE_TECHNICIAN): array {
        // Access master always posts perm_access_matrix=1 — unread feat boxes = off
        if (!empty($post['perm_access_matrix'])) {
            $features = [];
            foreach (self::accessFeatureKeys() as $key) {
                $features[$key] = self::truthy($post['perm_feat_' . $key] ?? null);
            }
            return self::normalizePermissions(['features' => $features], $role);
        }
        return self::normalizePermissions([
            'view' => !empty($post['perm_view']),
            'create' => !empty($post['perm_create']),
            'update' => !empty($post['perm_update']),
            'delete' => !empty($post['perm_delete']),
        ], $role);
    }

    /**
     * Normalize posted / stored permissions.
     * @param array<string,mixed>|string|null $raw
     * @return array{view:bool,create:bool,update:bool,delete:bool,features:array<string,bool>}
     */
    public static function normalizePermissions($raw, string $role = AppConfig::ROLE_TECHNICIAN): array {
        $defaults = self::defaultPermissionsForRole($role);
        $defaultFeatures = self::defaultFeaturesForRole($role);
        $data = [];
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        } elseif (is_array($raw)) {
            $data = $raw;
        } else {
            return array_merge($defaults, ['features' => $defaultFeatures]);
        }

        $featuresIn = [];
        if (isset($data['features']) && is_array($data['features'])) {
            $featuresIn = $data['features'];
        }
        // Lift legacy keys into new menu×CRUD keys
        foreach (self::legacyFeatureMap() as $old => $new) {
            if (!array_key_exists($new, $featuresIn) && array_key_exists($old, $featuresIn)) {
                $featuresIn[$new] = $featuresIn[$old];
            }
            if (!array_key_exists($new, $data) && array_key_exists($old, $data)) {
                $data[$new] = $data[$old];
            }
        }
        // Legacy register also implies scan create
        if (!array_key_exists('menu_scan_create', $featuresIn) && !empty($featuresIn['register'])) {
            $featuresIn['menu_scan_create'] = true;
        }

        $hasFeatureKeys = false;
        foreach (array_merge(self::accessFeatureKeys(), array_keys(self::legacyFeatureMap())) as $fk) {
            if (array_key_exists($fk, $data) || array_key_exists($fk, $featuresIn)) {
                $hasFeatureKeys = true;
                break;
            }
        }

        $features = [];
        if ($hasFeatureKeys) {
            foreach (self::accessFeatureDefs() as $key => $def) {
                if (array_key_exists($key, $featuresIn)) {
                    $features[$key] = self::truthy($featuresIn[$key]);
                } elseif (array_key_exists($key, $data)) {
                    $features[$key] = self::truthy($data[$key]);
                } else {
                    $group = $def['group'];
                    if (array_key_exists($group, $data)) {
                        $features[$key] = self::truthy($data[$group]);
                    } else {
                        $features[$key] = (bool)$defaultFeatures[$key];
                    }
                }
            }
            $out = [
                'view' => false,
                'create' => false,
                'update' => false,
                'delete' => false,
                'features' => $features,
            ];
            foreach ($features as $fkey => $on) {
                if (!$on) {
                    continue;
                }
                $g = self::accessFeatureDefs()[$fkey]['group'] ?? '';
                if ($g !== '' && isset($out[$g])) {
                    $out[$g] = true;
                }
            }
        } else {
            $out = [];
            foreach (self::permissionKeys() as $key) {
                if (array_key_exists($key, $data)) {
                    $out[$key] = self::truthy($data[$key]);
                } else {
                    $out[$key] = (bool)$defaults[$key];
                }
            }
            $features = [];
            foreach (self::accessFeatureDefs() as $key => $def) {
                $features[$key] = !empty($out[$def['group']]);
            }
            // Keep admin menus off when expanding from CRUD-only for non–full matrices
            if (empty($out['create']) && empty($out['update']) && empty($out['delete'])) {
                foreach ([
                    'menu_dashboard_view',
                    'menu_reports_view', 'menu_users_view', 'menu_users_create', 'menu_users_update',
                    'menu_users_delete', 'menu_access_view', 'menu_access_update', 'menu_logs_view',
                    'menu_tasks_view', 'menu_tasks_create', 'menu_tasks_update',
                ] as $adminKey) {
                    $features[$adminKey] = false;
                }
            }
            $out['features'] = $features;
        }

        // At least Freezer Assets view so Home / Assets can open
        if (empty($out['view']) && empty($out['create']) && empty($out['update']) && empty($out['delete'])) {
            $out['view'] = true;
            $out['features']['menu_assets_view'] = true;
        }
        return $out;
    }

    /** @param array{view?:bool,create?:bool,update?:bool,delete?:bool,features?:array<string,bool>} $perms */
    public static function encodePermissions(array $perms): string {
        $norm = self::normalizePermissions($perms, AppConfig::ROLE_TECHNICIAN);
        return json_encode([
            'view' => !empty($norm['view']),
            'create' => !empty($norm['create']),
            'update' => !empty($norm['update']),
            'delete' => !empty($norm['delete']),
            'features' => $norm['features'] ?? self::defaultFeaturesForRole(AppConfig::ROLE_TECHNICIAN),
        ], JSON_UNESCAPED_SLASHES);
    }

    /** Short label for directory table: V C U D */
    public static function permissionsLabel(array $perms): string {
        $bits = [];
        if (!empty($perms['view'])) {
            $bits[] = 'View';
        }
        if (!empty($perms['create'])) {
            $bits[] = 'Create';
        }
        if (!empty($perms['update'])) {
            $bits[] = 'Update';
        }
        if (!empty($perms['delete'])) {
            $bits[] = 'Delete';
        }
        return $bits !== [] ? implode(' · ', $bits) : 'None';
    }

    /** Normalize assigned zone/city. Empty = no restriction. */
    public static function normalizeArea(?string $zone, ?string $city): array {
        $zone = strtoupper(trim((string)$zone));
        $city = trim((string)$city);
        if ($zone === '' || $zone === 'ALL' || !in_array($zone, AppConfig::zones(), true)) {
            $zone = '';
        }
        if ($city === '' || strcasecmp($city, 'All') === 0) {
            $city = '';
        }
        return ['zone' => $zone, 'city' => $city];
    }

    private static function selectCols(): string {
        self::ensurePermissionsColumn();
        self::ensurePermissionsOverrideColumn();
        return '`id`, `name`, `email`, `role`, `phone`, `zone`, `city`, `permissions`, `permissions_override`, `status`, `last_login`, `created_at`';
    }

    public static function all(): array {
        self::ensureRoleColumn();
        $pdo = Database::getConnection();
        $stmt = $pdo->query('SELECT ' . self::selectCols() . ' FROM `users` ORDER BY `id` ASC');
        return $stmt->fetchAll();
    }

    public static function countAll(): int {
        self::ensureRoleColumn();
        $pdo = Database::getConnection();
        return (int)$pdo->query('SELECT COUNT(*) FROM `users`')->fetchColumn();
    }

    /** @return list<array> */
    public static function listPaged(int $limit = 20, int $offset = 0): array {
        self::ensureRoleColumn();
        $pdo = Database::getConnection();
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $stmt = $pdo->prepare(
            'SELECT ' . self::selectCols() . '
             FROM `users`
             ORDER BY `id` ASC
             LIMIT :lim OFFSET :off'
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public static function findByEmail(string $email): ?array {
        self::ensureAreaColumns();
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM `users` WHERE `email` = :email LIMIT 1');
        $stmt->execute(['email' => trim($email)]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function findById(int $id): ?array {
        self::ensureRoleColumn();
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT ' . self::selectCols() . ' FROM `users` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Update user profile (Super Admin). Password optional — blank keeps existing.
     */
    public static function update(int $id, array $data): array {
        $existing = self::findById($id);
        if (!$existing) {
            return ['success' => false, 'error' => 'User not found.'];
        }

        self::ensureRoleColumn();
        $name = trim($data['name'] ?? '');
        $email = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';
        $role = trim((string)($data['role'] ?? $existing['role'] ?? AppConfig::ROLE_SUPER_ADMIN));
        $status = trim($data['status'] ?? $existing['status']);
        $allowedRoles = AppConfig::allowedRoles();
        // Zone/city only for Technician at create/edit — Viewer & Super Admin always All areas
        $area = ['zone' => '', 'city' => ''];
        if ($role === AppConfig::ROLE_TECHNICIAN) {
            $area = self::normalizeArea($data['zone'] ?? null, $data['city'] ?? null);
        }
        if (array_key_exists('permissions', $data)) {
            $permsJson = self::encodePermissions(
                self::normalizePermissions($data['permissions'], $role)
            );
        } else {
            $permsJson = self::encodePermissions(
                self::normalizePermissions($existing['permissions'] ?? null, $role)
            );
        }

        if ($name === '' || $email === '') {
            return ['success' => false, 'error' => 'Name and email are required.'];
        }

        if (!preg_match("/^[A-Za-z][A-Za-z .'-]{1,98}$/", $name)) {
            return ['success' => false, 'error' => 'Name must contain only letters (text). Numbers and special symbols are not allowed.'];
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $email)) {
            return ['success' => false, 'error' => 'Please enter a valid email format (e.g. name@company.com).'];
        }

        if ($password !== '' && strlen($password) < 6) {
            return ['success' => false, 'error' => 'Password must be at least 6 characters (or leave blank to keep current).'];
        }

        if (!in_array($role, $allowedRoles, true)) {
            return ['success' => false, 'error' => 'Invalid role selected.'];
        }

        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = $existing['status'];
        }

        $phoneResult = self::normalizeIndianPhone($data['phone'] ?? '');
        if (!$phoneResult['success']) {
            return ['success' => false, 'error' => $phoneResult['error']];
        }
        $phone = $phoneResult['phone'];

        $other = self::findByEmail($email);
        if ($other && (int)$other['id'] !== $id) {
            return ['success' => false, 'error' => 'A user with this email already exists.'];
        }

        self::ensurePermissionsColumn();
        self::ensurePermissionsOverrideColumn();
        // Manage Users applies role Access master — clear personal override
        $override = array_key_exists('permissions_override', $data)
            ? (!empty($data['permissions_override']) ? 1 : 0)
            : 0;
        $pdo = Database::getConnection();
        if ($password !== '') {
            $stmt = $pdo->prepare('UPDATE `users` SET
                `name` = :name, `email` = :email, `password` = :password,
                `role` = :role, `phone` = :phone, `zone` = :zone, `city` = :city,
                `permissions` = :permissions, `permissions_override` = :permissions_override,
                `status` = :status
                WHERE `id` = :id');
            $ok = $stmt->execute([
                'id' => $id,
                'name' => $name,
                'email' => $email,
                'password' => \App\Services\PasswordService::hash($password),
                'role' => $role,
                'phone' => $phone,
                'zone' => $area['zone'] !== '' ? $area['zone'] : null,
                'city' => $area['city'] !== '' ? $area['city'] : null,
                'permissions' => $permsJson,
                'permissions_override' => $override,
                'status' => $status,
            ]);
        } else {
            $stmt = $pdo->prepare('UPDATE `users` SET
                `name` = :name, `email` = :email,
                `role` = :role, `phone` = :phone, `zone` = :zone, `city` = :city,
                `permissions` = :permissions, `permissions_override` = :permissions_override,
                `status` = :status
                WHERE `id` = :id');
            $ok = $stmt->execute([
                'id' => $id,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'phone' => $phone,
                'zone' => $area['zone'] !== '' ? $area['zone'] : null,
                'city' => $area['city'] !== '' ? $area['city'] : null,
                'permissions' => $permsJson,
                'permissions_override' => $override,
                'status' => $status,
            ]);
        }

        if (!$ok) {
            return ['success' => false, 'error' => 'Could not update user.'];
        }

        return ['success' => true, 'id' => $id];
    }

    /**
     * Normalize Indian mobile to +91XXXXXXXXXX. Empty input returns null.
     * Accepts 10 digits, or values with +91 / 91 / 0 prefix.
     */
    public static function normalizeIndianPhone(string $phone): array {
        $raw = trim($phone);
        if ($raw === '') {
            return ['success' => true, 'phone' => null];
        }

        $digits = preg_replace('/\D/', '', $raw);

        // Strip country / trunk prefixes: +91..., 91..., 0...
        if (strlen($digits) >= 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, -10);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        } elseif (strlen($digits) > 10) {
            $digits = substr($digits, -10);
        }

        if (!preg_match('/^[6-9]\d{9}$/', $digits)) {
            return [
                'success' => false,
                'error' => 'Phone must be a valid 10-digit Indian mobile starting with 6, 7, 8 or 9.',
                'phone' => null,
            ];
        }

        return ['success' => true, 'phone' => '+91' . $digits];
    }

    public static function create(array $data): array {
        self::ensureRoleColumn();
        $name = trim($data['name'] ?? '');
        $email = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';
        $role = trim((string)($data['role'] ?? AppConfig::ROLE_SUPER_ADMIN));
        $status = trim($data['status'] ?? 'active');
        $allowedRoles = AppConfig::allowedRoles();
        // Zone/city only for Technician — Viewer & Super Admin always All areas
        $area = ['zone' => '', 'city' => ''];
        if ($role === AppConfig::ROLE_TECHNICIAN) {
            $area = self::normalizeArea($data['zone'] ?? null, $data['city'] ?? null);
        }
        $perms = self::normalizePermissions($data['permissions'] ?? null, $role);
        $permsJson = self::encodePermissions($perms);

        if ($name === '' || $email === '' || $password === '') {
            return ['success' => false, 'error' => 'Name, email and password are required.'];
        }

        // Letters, spaces, dot, apostrophe, hyphen only (person name)
        if (!preg_match("/^[A-Za-z][A-Za-z .'-]{1,98}$/", $name)) {
            return ['success' => false, 'error' => 'Name must contain only letters (text). Numbers and special symbols are not allowed.'];
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $email)) {
            return ['success' => false, 'error' => 'Please enter a valid email format (e.g. name@company.com).'];
        }

        if (strlen($password) < 6) {
            return ['success' => false, 'error' => 'Password must be at least 6 characters.'];
        }

        if (!in_array($role, $allowedRoles, true)) {
            return ['success' => false, 'error' => 'Invalid role selected.'];
        }

        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }

        $phoneResult = self::normalizeIndianPhone($data['phone'] ?? '');
        if (!$phoneResult['success']) {
            return ['success' => false, 'error' => $phoneResult['error']];
        }
        $phone = $phoneResult['phone'];

        if (self::findByEmail($email)) {
            return ['success' => false, 'error' => 'A user with this email already exists.'];
        }

        self::ensurePermissionsColumn();
        self::ensurePermissionsOverrideColumn();
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO `users` (`name`, `email`, `password`, `role`, `phone`, `zone`, `city`, `permissions`, `permissions_override`, `status`)
            VALUES (:name, :email, :password, :role, :phone, :zone, :city, :permissions, 0, :status)'
        );
        $stmt->execute([
            'name' => $name,
            'email' => $email,
            'password' => \App\Services\PasswordService::hash($password),
            'role' => $role,
            'phone' => $phone,
            'zone' => $area['zone'] !== '' ? $area['zone'] : null,
            'city' => $area['city'] !== '' ? $area['city'] : null,
            'permissions' => $permsJson,
            'status' => $status,
        ]);

        return [
            'success' => true,
            'id' => (int)$pdo->lastInsertId(),
        ];
    }

    public static function setStatus(int $id, string $status): bool {
        if (!in_array($status, ['active', 'inactive'], true)) {
            return false;
        }
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('UPDATE `users` SET `status` = :status WHERE `id` = :id');
        return $stmt->execute(['status' => $status, 'id' => $id]);
    }

    public static function delete(int $id): bool {
        if ($id <= 0) {
            return false;
        }
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('DELETE FROM `users` WHERE `id` = :id');
        return $stmt->execute(['id' => $id]);
    }

    /** Full row including password hash — for undo snapshots. */
    public static function findRawById(int $id): ?array {
        self::ensureRoleColumn();
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM `users` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Re-insert a previously deleted user from undo snapshot (keeps same id). */
    public static function restoreSnapshot(array $row): bool {
        self::ensureRoleColumn();
        $id = (int)($row['id'] ?? 0);
        $email = strtolower(trim((string)($row['email'] ?? '')));
        $name = trim((string)($row['name'] ?? ''));
        $password = (string)($row['password'] ?? '');
        if ($id <= 0 || $email === '' || $name === '' || $password === '') {
            return false;
        }
        if (self::findById($id) || self::findByEmail($email)) {
            return false;
        }

        $role = (string)($row['role'] ?? AppConfig::ROLE_SUPER_ADMIN);
        if (!in_array($role, AppConfig::allowedRoles(), true)) {
            $role = AppConfig::ROLE_SUPER_ADMIN;
        }
        $status = (($row['status'] ?? '') === 'inactive') ? 'inactive' : 'active';
        $area = self::normalizeArea($row['zone'] ?? null, $row['city'] ?? null);
        if ($role !== AppConfig::ROLE_TECHNICIAN) {
            $area = ['zone' => '', 'city' => ''];
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO `users`
                (`id`, `name`, `email`, `password`, `role`, `phone`, `zone`, `city`, `status`, `last_login`, `created_at`)
             VALUES
                (:id, :name, :email, :password, :role, :phone, :zone, :city, :status, :last_login, :created_at)'
        );
        return $stmt->execute([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => $role,
            'phone' => ($row['phone'] ?? null) !== '' ? ($row['phone'] ?? null) : null,
            'zone' => $area['zone'] !== '' ? $area['zone'] : null,
            'city' => $area['city'] !== '' ? $area['city'] : null,
            'status' => $status,
            'last_login' => $row['last_login'] ?? null,
            'created_at' => $row['created_at'] ?? date('Y-m-d H:i:s'),
        ]);
    }

    /** Restore editable fields from undo snapshot (does not change password unless provided). */
    public static function restoreEditSnapshot(int $id, array $row): bool {
        self::ensureRoleColumn();
        if ($id <= 0 || !self::findById($id)) {
            return false;
        }
        $role = (string)($row['role'] ?? AppConfig::ROLE_SUPER_ADMIN);
        if (!in_array($role, AppConfig::allowedRoles(), true)) {
            $role = AppConfig::ROLE_SUPER_ADMIN;
        }
        $status = (($row['status'] ?? '') === 'inactive') ? 'inactive' : 'active';
        $area = self::normalizeArea($row['zone'] ?? null, $row['city'] ?? null);
        if ($role !== AppConfig::ROLE_TECHNICIAN) {
            $area = ['zone' => '', 'city' => ''];
        }

        $pdo = Database::getConnection();
        $params = [
            'id' => $id,
            'name' => trim((string)($row['name'] ?? '')),
            'email' => strtolower(trim((string)($row['email'] ?? ''))),
            'role' => $role,
            'phone' => ($row['phone'] ?? null) !== '' ? ($row['phone'] ?? null) : null,
            'zone' => $area['zone'] !== '' ? $area['zone'] : null,
            'city' => $area['city'] !== '' ? $area['city'] : null,
            'status' => $status,
        ];
        $sql = 'UPDATE `users` SET
            `name` = :name, `email` = :email, `role` = :role, `phone` = :phone,
            `zone` = :zone, `city` = :city, `status` = :status';
        if (!empty($row['password'])) {
            $sql .= ', `password` = :password';
            $params['password'] = (string)$row['password'];
        }
        $sql .= ' WHERE `id` = :id';
        $stmt = $pdo->prepare($sql);
        return $stmt->execute($params);
    }
}
