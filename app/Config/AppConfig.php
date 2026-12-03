<?php
namespace App\Config;

use PDO;
use PDOException;
use RuntimeException;

/**
 * ONE CONFIG FILE — Live pe sirf yahan badlo.
 * DB credential + app settings + DB connection sab yahi hai.
 * (Alag Database.php nahi hai — confusion hataya.)
 */
class AppConfig {
    public const APP_NAME = 'ReeferON - SIM Freezer & Store Management';
    public const APP_SHORT_NAME = 'ReeferON SIM';
    public const VERSION = '2.1.0';

    // === DB CREDENTIAL (live pe yahi badlo) ===
    public const DB_HOST = '127.0.0.1';
    public const DB_PORT = 3306;
    public const DB_NAME = 'freezer_management';
    public const DB_USER = 'root';
    public const DB_PASS = '';

    private static ?PDO $instance = null;

    // File Uploads
    public const UPLOAD_DIR = __DIR__ . '/../../uploads';
    public const UPLOAD_FREEZERS = self::UPLOAD_DIR . '/freezers';
    public const UPLOAD_STORES = self::UPLOAD_DIR . '/stores';
    public const UPLOAD_IOT = self::UPLOAD_DIR . '/iot';
    public const UPLOAD_QR = self::UPLOAD_DIR . '/qrcodes';
    /** Staging folder for CSV import photos (filename listed in CSV columns) */
    public const UPLOAD_IMPORT = self::UPLOAD_DIR . '/import';

    public const MAX_FILE_SIZE = 10 * 1024 * 1024; // 10MB
    public const ALLOWED_IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    // User Roles
    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_TECHNICIAN = 'technician';
    public const ROLE_VIEWER = 'viewer';

    /**
     * Roles from Access master (system + custom).
     * @return list<array{value:string,label:string,is_system?:bool}>
     */
    public static function getUserRoles(): array {
        if (class_exists(\App\Models\RoleMaster::class)) {
            try {
                return \App\Models\RoleMaster::getUserRoles();
            } catch (\Throwable $e) {
                // fall through
            }
        }
        return [
            ['value' => self::ROLE_SUPER_ADMIN, 'label' => 'Super Admin', 'is_system' => true],
            ['value' => self::ROLE_TECHNICIAN, 'label' => 'Technician', 'is_system' => true],
            ['value' => self::ROLE_VIEWER, 'label' => 'Viewer', 'is_system' => true],
        ];
    }

    /** @return list<string> */
    public static function allowedRoles(): array {
        return array_column(self::getUserRoles(), 'value');
    }

    /** Store / user area zones (same as profile forms). */
    public const ZONES = ['CENTRAL', 'WEST', 'NORTH', 'SOUTH', 'EAST'];

    /** @return list<string> */
    public static function zones(): array {
        return self::ZONES;
    }

    /** IoT capture / telemetry UI (serial, SIM, photos, dashboard) — next phase */
    public const IOT_ENABLED = false;

    /**
     * Elixia VTS live tracking (warehouse / freezer GPS + status + temp).
     * Shown as a separate tab on the same store profile — not mixed with app fields.
     * Use HTTP: HTTPS on this host returns the web app HTML instead of JSON.
     */
    public const ELIXIA_VTS_ENABLED = true;
    public const ELIXIA_VTS_BASE_URL = 'http://speed.elixiatech.com/modules/api/vts/api.php';
    /** Rotate this key in production; do not commit real secrets long-term. */
    public const ELIXIA_VTS_USERKEY = '2c104e67604b1b88d8a7f17673084effba0b57b0';
    public const ELIXIA_VTS_PAGE_SIZE = 40; // API rejects larger page sizes
    public const ELIXIA_VTS_CACHE_SECONDS = 180; // 3 minutes
    public const ELIXIA_VTS_CACHE_FILE = __DIR__ . '/../../uploads/cache/elixia_vts_warehouse.json';

    /**
     * Optional outbound notify webhook (WhatsApp/SMS gateway).
     * Empty = log-only via NotifyService. HTTPS POST JSON when set.
     */
    public const NOTIFY_WEBHOOK_URL = '';

    /**
     * JWT auth (HS256). Change JWT_SECRET in production (min 32 chars).
     * Cookie holds the token for browser pages; APIs may send Authorization: Bearer.
     */
    public const JWT_SECRET = 'change-me-reeferon-df-jwt-secret-32chars-min';
    public const JWT_TTL_SECONDS = 60 * 60 * 12; // 12 hours
    public const JWT_COOKIE = 'reeferon_jwt';

    /**
     * Default Super Admin / seed password (local demo).
     * Change this before any shared or production deploy.
     */
    public const DEFAULT_ADMIN_PASSWORD = 'Admin@123';

    /** Default SIM / ICCID prefill (user can edit) */
    public const DEFAULT_SIM_NUMBER = '89919225034008649389';
    public const DEFAULT_SIM_COMPANY = 'Airtel';

    public static function getBaseUrl(): string {
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https://" : "http://";
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        $dir = str_replace('\\', '/', dirname($script));
        $dir = ($dir === '/' || $dir === '.') ? '' : $dir;
        return rtrim($protocol . $host . $dir, '/');
    }

    public static function initUploadDirs(): void {
        $dirs = [
            self::UPLOAD_DIR,
            self::UPLOAD_FREEZERS,
            self::UPLOAD_STORES,
            self::UPLOAD_IOT,
            self::UPLOAD_QR,
            self::UPLOAD_IMPORT,
        ];
        foreach ($dirs as $d) {
            if (!is_dir($d)) {
                mkdir($d, 0777, true);
            }
        }
    }

    /** DB connection (pehle Database.php me tha — ab yahi, ek hi file) */
    public static function getConnection(): PDO {
        if (self::$instance === null) {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                self::DB_HOST, self::DB_PORT, self::DB_NAME);
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            try {
                self::$instance = new PDO($dsn, self::DB_USER, self::DB_PASS, $options);
            } catch (PDOException $e) {
                error_log("Database connection failure: " . $e->getMessage());
                throw new RuntimeException("Database connection error. Please ensure MySQL is active.");
            }
        }
        return self::$instance;
    }
}
