<?php
require_once __DIR__ . '/Config.php';

class Database {
    private static $instance = null;
    private $connection;

    private function __construct() {
        $host = Config::get('DB_HOST', 'localhost');
        $name = Config::get('DB_NAME', 'verdant_siege');
        $user = Config::get('DB_USER', 'root');
        $pass = Config::get('DB_PASS', '');

        $this->connection = new PDO(
            "mysql:host={$host};dbname={$name};charset=utf8mb4",
            $user,
            $pass
        );

        $this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->connection;
    }
}
