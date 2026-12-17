<?php

namespace Tests\Integration;

use Config\Database;
use Config\Tables;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Base de las pruebas que usan MariaDB/MySQL.
 * Crea las tablas que faltan y las vacia antes de cada prueba.
 */
abstract class DatabaseTestCase extends TestCase
{
    /** @var PDO */
    protected $db;

    private $env;
    private $server;

    protected function setUp(): void
    {
        $name = $_ENV['DB_NAME'];
        if ($name === '') {
            $this->markTestSkipped('Falta .env.testing (copia .env.testing.example)');
        }
        // Proteccion: estas pruebas borran datos
        if (substr($name, -5) !== '_test') {
            $this->fail("DB_NAME es '$name' y debe terminar en _test. No se ha tocado la base de datos.");
        }

        $this->comprobarConexion();

        $this->env = $_ENV;
        $this->server = $_SERVER;
        $this->db = Database::connect();
        $this->crearTablas();
    }

    /** Database::connect() termina con die() si falla y cortaria PHPUnit sin avisar. */
    private function comprobarConexion(): void
    {
        try {
            new PDO(
                "mysql:host={$_ENV['DB_HOST']};port={$_ENV['DB_PORT']};dbname={$_ENV['DB_NAME']}",
                $_ENV['DB_USERNAME'],
                $_ENV['DB_PASSWORD'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
        } catch (\PDOException $e) {
            $this->fail("No se pudo conectar a {$_ENV['DB_HOST']}:{$_ENV['DB_PORT']}. Revisa .env.testing. " . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        if ($this->env !== null) {
            $_ENV = $this->env;
            $_SERVER = $this->server;
        }
    }

    protected function valor(string $sql, array $params = [])
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * Inserta una fila de prueba indicando solo las columnas que importan.
     * Sirve con las tablas simples de crearTablas() y con una copia de la
     * estructura real de WordPress: igual que hace WordPress, se quita el modo
     * estricto para que las demas columnas obligatorias queden vacias.
     */
    protected function insertar(string $tabla, array $fila): void
    {
        $modo = $this->db->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $this->db->exec("SET SESSION sql_mode = ''");
        try {
            $columnas = '`' . implode('`, `', array_keys($fila)) . '`';
            $marcas = implode(', ', array_fill(0, count($fila), '?'));
            $this->db->prepare("INSERT INTO `$tabla` ($columnas) VALUES ($marcas)")->execute(array_values($fila));
        } finally {
            $this->db->prepare('SET SESSION sql_mode = ?')->execute([$modo]);
        }
    }

    private function crearTablas(): void
    {
        $tablas = [
            Tables::USERS => "id bigint unsigned AUTO_INCREMENT PRIMARY KEY, user varchar(255) NOT NULL UNIQUE,
                email varchar(255) NOT NULL UNIQUE, email_verified_at timestamp NULL, password varchar(255) NOT NULL,
                role enum('super','admin','user') NULL, token varchar(200) NULL, expiration_token datetime NULL,
                active tinyint(1) DEFAULT 0",
            Tables::LOGIN_ATTEMPTS => "id bigint unsigned AUTO_INCREMENT PRIMARY KEY, ip varchar(45) NOT NULL,
                username varchar(100) NULL, result varchar(20) NOT NULL, user_agent varchar(255) NULL,
                request_id varchar(64) NULL, created_at datetime NOT NULL",
            Tables::IP_BLOCKS => "ip varchar(45) PRIMARY KEY, blocked_until datetime NOT NULL,
                failed_count int unsigned NOT NULL DEFAULT 0, created_at datetime NOT NULL",
            Tables::WP_POSTS => "ID bigint unsigned PRIMARY KEY, post_title text NOT NULL,
                post_type varchar(20) NOT NULL, post_parent bigint unsigned DEFAULT 0",
            Tables::WP_POSTMETA => "meta_id bigint unsigned AUTO_INCREMENT PRIMARY KEY, post_id bigint unsigned NOT NULL,
                meta_key varchar(255) NULL, meta_value longtext NULL",
            Tables::WP_PRODUCT_LOOKUP => "product_id bigint PRIMARY KEY, stock_quantity double NULL,
                stock_status varchar(100) NULL, min_price decimal(19,4) NULL, max_price decimal(19,4) NULL",
            Tables::WP_OPTIONS => "option_id bigint unsigned AUTO_INCREMENT PRIMARY KEY,
                option_name varchar(191) UNIQUE, option_value longtext NOT NULL",
        ];
        foreach ($tablas as $nombre => $columnas) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS `$nombre` ($columnas) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->db->exec("DELETE FROM `$nombre`");
        }
    }
}
