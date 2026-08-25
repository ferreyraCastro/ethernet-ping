<?php
/**
 * Conexión PDO reutilizable (singleton) a MySQL/MariaDB.
 */
require_once __DIR__ . '/../config.php';

function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'error' => 'No se pudo conectar a la base de datos. Revisá config.php y que el ' .
                           'servicio MySQL de XAMPP esté iniciado.',
                'detail' => $e->getMessage(),
            ]);
            exit;
        }
    }

    return $pdo;
}
