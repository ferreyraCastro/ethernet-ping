-- ethernet-ping · esquema de base de datos (MySQL / MariaDB)
-- Importar en phpMyAdmin o con:  mysql -u root ethernet_ping < schema.sql

CREATE DATABASE IF NOT EXISTS ethernet_ping CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE ethernet_ping;

-- ---------------------------------------------------------------------
-- devices: todo elemento de la red (PC, switch, router, AP, impresora,
-- cámara, servidor, control de acceso, teléfono IP, etc.)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS devices (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(120)    NOT NULL,
    type           VARCHAR(30)     NOT NULL DEFAULT 'other',
    ip_address     VARCHAR(45)     NULL,
    mac_address    VARCHAR(17)     NULL,
    workgroup      VARCHAR(120)    NULL,
    location       VARCHAR(150)    NULL,
    model          VARCHAR(120)    NULL,
    notes          TEXT            NULL,
    port_count     INT             NULL,               -- NULL/0 = dispositivo de un solo puerto (PC, cámara, AP, etc.)
    pos_x          INT             NOT NULL DEFAULT 80,
    pos_y          INT             NOT NULL DEFAULT 80,
    ping_enabled   TINYINT(1)      NOT NULL DEFAULT 1,
    status         VARCHAR(10)     NOT NULL DEFAULT 'gray',   -- green | yellow | red | gray
    last_checked   DATETIME        NULL,
    last_seen      DATETIME        NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_devices_type (type),
    INDEX idx_devices_ip (ip_address)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Columnas agregadas después del lanzamiento inicial. "ADD COLUMN IF NOT
-- EXISTS" (MariaDB 10.0+ / MySQL 8.0.29+, lo que trae XAMPP hoy) hace que
-- también sea seguro reimportar este archivo sobre una base existente: si
-- la columna ya está, no hace nada; si no está, la agrega sin tocar filas.
ALTER TABLE devices ADD COLUMN IF NOT EXISTS maintenance_enabled TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS maintenance_until   DATETIME NULL;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS maintenance_note    VARCHAR(255) NULL;

-- ---------------------------------------------------------------------
-- device_ports: puertos físicos de dispositivos multipuerto
-- (switches, routers, patch panels). Se generan automáticamente
-- según port_count al crear el dispositivo.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS device_ports (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    device_id      INT             NOT NULL,
    port_number    VARCHAR(15)     NOT NULL,
    label          VARCHAR(100)    NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_device_port (device_id, port_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- connections: enlaces entre dos dispositivos (hilos del mapa)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS connections (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    source_device_id   INT             NOT NULL,
    source_port_id     INT             NULL,
    dest_device_id     INT             NOT NULL,
    dest_port_id       INT             NULL,
    vlan               VARCHAR(20)     NULL,
    speed              VARCHAR(20)     NULL,           -- "1 Gbps", "100 Mbps", "10 Gbps", etc.
    cable_type         VARCHAR(30)     NULL,           -- UTP Cat5e/Cat6, Fibra, etc.
    status_mode        VARCHAR(10)     NOT NULL DEFAULT 'auto',  -- auto | manual
    manual_status      VARCHAR(10)     NULL,           -- green | yellow | red | gray (si status_mode = manual)
    status             VARCHAR(10)     NOT NULL DEFAULT 'gray', -- estado efectivo, recalculado en cada ping
    notes              TEXT            NULL,
    created_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (source_device_id) REFERENCES devices(id) ON DELETE CASCADE,
    FOREIGN KEY (dest_device_id)   REFERENCES devices(id) ON DELETE CASCADE,
    FOREIGN KEY (source_port_id)   REFERENCES device_ports(id) ON DELETE SET NULL,
    FOREIGN KEY (dest_port_id)     REFERENCES device_ports(id) ON DELETE SET NULL,
    INDEX idx_conn_source (source_device_id),
    INDEX idx_conn_dest (dest_device_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- settings: configuración general del sistema (clave/valor)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
    `key`    VARCHAR(50)  PRIMARY KEY,
    `value`  VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- INSERT IGNORE (no "ON DUPLICATE KEY UPDATE"): si la clave ya existe -por
-- ejemplo porque ya configuraste Telegram desde el panel- este script NO la
-- pisa. Así, importar schema.sql de nuevo siempre es seguro: nunca borra tus
-- dispositivos/conexiones (son solo CREATE TABLE IF NOT EXISTS) ni resetea
-- una configuración que ya guardaste.
INSERT IGNORE INTO settings (`key`, `value`) VALUES
    ('ping_interval_seconds', '30'),
    ('ping_timeout_ms', '800'),
    ('ping_count', '2'),
    ('notify_telegram_enabled', '0'),
    ('notify_telegram_bot_token', ''),
    ('notify_telegram_chat_id', ''),
    ('notify_email_enabled', '0'),
    ('notify_email_to', ''),
    ('notify_cooldown_minutes', '15'),
    ('ping_samples_retention_hours', '72'),
    ('notify_escalation_enabled', '0'),
    ('notify_escalation_minutes', '30'),
    ('notify_escalation_telegram_chat_id', ''),
    ('notify_escalation_email_to', ''),
    ('auth_password_hash', ''),
    ('map_background_image', ''),
    ('map_background_opacity', '35');

-- ---------------------------------------------------------------------
-- status_events: historial de cambios de estado (para poder ver caídas
-- pasadas de un dispositivo/conexión, no solo el estado actual).
-- entity_name queda "congelado" al momento del evento para que el
-- historial se siga leyendo bien aunque el dispositivo se borre después.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS status_events (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    entity_type   VARCHAR(10) NOT NULL,      -- 'device' | 'connection'
    entity_id     INT NOT NULL,
    entity_name   VARCHAR(160) NULL,
    from_status   VARCHAR(10) NULL,
    to_status     VARCHAR(10) NOT NULL,
    occurred_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    notified      TINYINT(1) NOT NULL DEFAULT 0,
    INDEX idx_events_entity (entity_type, entity_id, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- "escalated": si ya se mandó el aviso de escalamiento (segundo aviso, a un
-- contacto distinto) para la caída que empezó en esta fila, para no repetirlo
-- en cada chequeo mientras sigue caído.
ALTER TABLE status_events ADD COLUMN IF NOT EXISTS escalated TINYINT(1) NOT NULL DEFAULT 0;

-- ---------------------------------------------------------------------
-- ping_samples: una fila por cada chequeo de ping (no solo cuando cambia
-- el estado), para poder graficar la latencia en el tiempo y ver si un
-- equipo empieza a responder más lento antes de caerse del todo. Se poda
-- automáticamente en cada barrido según ping_samples_retention_hours.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ping_samples (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    device_id     INT NOT NULL,
    checked_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status        VARCHAR(10) NOT NULL,
    avg_ms        DECIMAL(7,2) NULL,
    loss_pct      TINYINT NULL,
    FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
    INDEX idx_samples_device (device_id, checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
