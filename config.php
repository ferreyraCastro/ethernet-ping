<?php
/**
 * ethernet-ping · configuración general
 * Ajustá estos valores según tu instalación de XAMPP.
 */

// --- Base de datos -----------------------------------------------------
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'ethernet_ping');
define('DB_USER', 'root');
define('DB_PASS', '');          // XAMPP por defecto no tiene contraseña en root
define('DB_CHARSET', 'utf8mb4');

// --- Ping / monitoreo ----------------------------------------------------
// Valores por defecto; también pueden ajustarse desde la tabla `settings`.
define('PING_COUNT_DEFAULT', 2);        // paquetes por chequeo
define('PING_TIMEOUT_MS_DEFAULT', 800); // timeout por paquete, en ms

// --- Zona horaria ----------------------------------------------------------
date_default_timezone_set('America/Argentina/Buenos_Aires');
