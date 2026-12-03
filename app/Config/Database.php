<?php
namespace App\Config;

use PDO;
use PDOException;
use RuntimeException;

class Database {
    private static ?PDO $instance = null;

    // Single source: AppConfig — live pe credentials wahan badlo

    private function __construct() {}
    private function __clone() {}

    public static function getConnection(): PDO {
        if (self::$instance === null) {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                AppConfig::DB_HOST,
                AppConfig::DB_PORT,
                AppConfig::DB_NAME
            );

            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];

            try {
                self::$instance = new PDO($dsn, AppConfig::DB_USER, AppConfig::DB_PASS, $options);
            } catch (PDOException $e) {
                error_log("Database connection failure: " . $e->getMessage());
                if (class_exists(\App\Services\AppLogger::class)) {
                    \App\Services\AppLogger::error('db.connect', 'Database connection failure', [
                        'error' => $e->getMessage(),
                    ]);
                }
                throw new RuntimeException("Database connection error. Please ensure MySQL is active.");
            }
        }
        return self::$instance;
    }
}
