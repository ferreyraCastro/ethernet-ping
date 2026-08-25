-- ethernet-ping · datos de ejemplo (opcional)
-- Importar DESPUÉS de schema.sql para tener un mapa de demostración con
-- distintos tipos de equipos, un enlace troncal entre switches y un par de
-- conexiones con problemas simulados.
--
--   mysql -u root ethernet_ping < schema.sql
--   mysql -u root ethernet_ping < seed.sql
--
-- Es seguro ejecutar este archivo más de una vez (por ejemplo si algo salió
-- mal la primera vez, o si ya habías creado dispositivos de prueba a mano):
-- antes de cargar los datos de ejemplo, borra todo lo que hubiera en las
-- tablas devices / device_ports / connections y reinicia los contadores.
-- Además, las conexiones se arman buscando cada dispositivo y puerto POR
-- NOMBRE (no por ID fijo), así que funciona sin importar qué IDs les haya
-- asignado MySQL.

USE ethernet_ping;

-- --------------------------------------------------------------- limpieza
SET FOREIGN_KEY_CHECKS = 0;
DELETE FROM connections;
DELETE FROM device_ports;
DELETE FROM devices;
ALTER TABLE connections   AUTO_INCREMENT = 1;
ALTER TABLE device_ports  AUTO_INCREMENT = 1;
ALTER TABLE devices       AUTO_INCREMENT = 1;
SET FOREIGN_KEY_CHECKS = 1;

-- --------------------------------------------------------------- dispositivos
INSERT INTO devices (name, type, ip_address, mac_address, workgroup, location, model, notes, port_count, pos_x, pos_y, ping_enabled) VALUES
('Internet',                     'internet',       NULL,             NULL,                 NULL,        'Enlace externo',      NULL,                          'Enlace de internet del proveedor', NULL, 60,  480, 0),
('Módem Fibra',                  'modem',          '10.0.0.1',       NULL,                 NULL,        'Sala de servidores',  'Huawei HG8245',               NULL,                                NULL, 60,  380, 1),
('Router Principal',             'router',         '192.168.0.1',    'AA:11:22:33:44:01',  NULL,        'Sala de servidores',  'MikroTik RB1100AHx4',         'Router / gateway principal',       NULL, 60,  280, 1),
('Switch Central',               'switch',         '192.168.0.2',    'AA:11:22:33:44:02',  NULL,        'Sala de servidores',  'TP-Link TL-SG1024',           'Switch troncal / central del edificio', 24, 300, 150, 1),
('Switch Biblioteca',            'switch',         '192.168.0.3',    'AA:11:22:33:44:03',  NULL,        'Biblioteca',          'TP-Link TL-SG1024',           'Conecta a Switch Central (troncal)', 24, 660, 60, 1),
('Servidor - Archivos',          'server',         '192.168.0.10',   'AA:11:22:33:44:10',  'WORKGROUP', 'Sala de servidores',  'Dell PowerEdge T140',         NULL,                                NULL, 300, 380, 1),
('PC - Portería',                'pc',             '192.168.0.51',   NULL,                 'WORKGROUP', 'Portería',            NULL,                          NULL,                                NULL, 60,  60,  1),
('PC - Biblioteca',              'pc',             '192.168.0.52',   NULL,                 'WORKGROUP', 'Biblioteca',          NULL,                          NULL,                                NULL, 940, 60,  1),
('PC - Sexto Grado',             'pc',             '192.168.0.53',   NULL,                 'WORKGROUP', 'Aula Sexto Grado',    NULL,                          NULL,                                NULL, 940, 220, 1),
('Lector biométrico - Portería', 'access_control', '192.168.0.60',   NULL,                 NULL,        'Portería',            NULL,                          'Control de ingreso de personal',   NULL, 60,  460, 1),
('Molinete - Entrada principal', 'access_control', '192.168.0.61',   NULL,                 NULL,        'Entrada principal',   NULL,                          NULL,                                NULL, 660, 460, 1),
('Impresora - Secretaría',       'printer',        '192.168.0.70',   NULL,                 NULL,        'Secretaría',          'HP LaserJet M404dn',          NULL,                                NULL, 300, 550, 1),
('Cámara - Entrada',             'camera',         '192.168.0.80',   NULL,                 NULL,        'Entrada principal',   'Hikvision DS-2CD1023',        NULL,                                NULL, 460, 550, 1),
('AP - Patio',                   'ap',             '192.168.0.90',   NULL,                 NULL,        'Patio',               'Ubiquiti UniFi AP',           NULL,                                NULL, 460, 60,  1),
('Teléfono IP - Secretaría',     'ip_phone',       '192.168.0.95',   NULL,                 NULL,        'Secretaría',          'Grandstream GXP1610',         NULL,                                NULL, 300, 460, 1);

-- --------------------------------------------------------- puertos (1..24) de los dos switches
-- Se buscan los switches por nombre: no importa qué ID les haya tocado.
INSERT INTO device_ports (device_id, port_number)
SELECT (SELECT id FROM devices WHERE name = 'Switch Central'), n FROM (
    SELECT 1 n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8
    UNION SELECT 9 UNION SELECT 10 UNION SELECT 11 UNION SELECT 12 UNION SELECT 13 UNION SELECT 14 UNION SELECT 15 UNION SELECT 16
    UNION SELECT 17 UNION SELECT 18 UNION SELECT 19 UNION SELECT 20 UNION SELECT 21 UNION SELECT 22 UNION SELECT 23 UNION SELECT 24
) nums ORDER BY n;

INSERT INTO device_ports (device_id, port_number)
SELECT (SELECT id FROM devices WHERE name = 'Switch Biblioteca'), n FROM (
    SELECT 1 n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8
    UNION SELECT 9 UNION SELECT 10 UNION SELECT 11 UNION SELECT 12 UNION SELECT 13 UNION SELECT 14 UNION SELECT 15 UNION SELECT 16
    UNION SELECT 17 UNION SELECT 18 UNION SELECT 19 UNION SELECT 20 UNION SELECT 21 UNION SELECT 22 UNION SELECT 23 UNION SELECT 24
) nums ORDER BY n;

-- --------------------------------------------------------------- conexiones
-- Cada dispositivo y cada puerto se busca por nombre / número de puerto,
-- así que estas filas funcionan sin importar qué IDs haya asignado MySQL.
INSERT INTO connections (source_device_id, source_port_id, dest_device_id, dest_port_id, vlan, speed, cable_type, status_mode, manual_status, notes) VALUES

-- Internet <-> Módem <-> Router (dispositivos de un solo enlace, sin puertos)
((SELECT id FROM devices WHERE name='Internet'), NULL,
 (SELECT id FROM devices WHERE name='Módem Fibra'), NULL,
 NULL, NULL, NULL, 'auto', NULL, NULL),

((SELECT id FROM devices WHERE name='Módem Fibra'), NULL,
 (SELECT id FROM devices WHERE name='Router Principal'), NULL,
 NULL, '1 Gbps', 'UTP Cat6', 'auto', NULL, NULL),

-- Router -> Switch Central puerto 1
((SELECT id FROM devices WHERE name='Router Principal'), NULL,
 (SELECT id FROM devices WHERE name='Switch Central'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Central' AND dp.port_number='1'),
 NULL, '1 Gbps', 'UTP Cat6', 'auto', NULL, NULL),

-- Switch Central puerto 24 <-> Switch Biblioteca puerto 24 (troncal)
((SELECT id FROM devices WHERE name='Switch Central'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Central' AND dp.port_number='24'),
 (SELECT id FROM devices WHERE name='Switch Biblioteca'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Biblioteca' AND dp.port_number='24'),
 'Trunk 1/10/20/30/40', '1 Gbps', 'Fibra óptica', 'auto', NULL, 'Enlace troncal entre switches'),

-- Switch Central: servidor, PC portería, lector biométrico, impresora, cámara, teléfono IP
((SELECT id FROM devices WHERE name='Switch Central'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Central' AND dp.port_number='2'),
 (SELECT id FROM devices WHERE name='Servidor - Archivos'), NULL,
 '10', '1 Gbps', 'UTP Cat6', 'auto', NULL, NULL),

((SELECT id FROM devices WHERE name='Switch Central'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Central' AND dp.port_number='3'),
 (SELECT id FROM devices WHERE name='PC - Portería'), NULL,
 '20', '100 Mbps', 'UTP Cat5e', 'auto', NULL, NULL),

((SELECT id FROM devices WHERE name='Switch Central'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Central' AND dp.port_number='4'),
 (SELECT id FROM devices WHERE name='Lector biométrico - Portería'), NULL,
 '30', '100 Mbps', 'UTP Cat5e', 'auto', NULL, NULL),

((SELECT id FROM devices WHERE name='Switch Central'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Central' AND dp.port_number='5'),
 (SELECT id FROM devices WHERE name='Impresora - Secretaría'), NULL,
 '20', '100 Mbps', 'UTP Cat5e', 'auto', NULL, NULL),

((SELECT id FROM devices WHERE name='Switch Central'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Central' AND dp.port_number='6'),
 (SELECT id FROM devices WHERE name='Cámara - Entrada'), NULL,
 '30', '100 Mbps', 'UTP Cat5e', 'manual', 'red', 'Cámara reportada sin imagen por el sereno'),

((SELECT id FROM devices WHERE name='Switch Central'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Central' AND dp.port_number='7'),
 (SELECT id FROM devices WHERE name='Teléfono IP - Secretaría'), NULL,
 '40', '100 Mbps', 'UTP Cat5e', 'auto', NULL, NULL),

-- Switch Biblioteca: AP, molinete, PC biblioteca, PC sexto grado
((SELECT id FROM devices WHERE name='Switch Biblioteca'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Biblioteca' AND dp.port_number='1'),
 (SELECT id FROM devices WHERE name='AP - Patio'), NULL,
 '20', '1 Gbps', 'UTP Cat6', 'auto', NULL, NULL),

((SELECT id FROM devices WHERE name='Switch Biblioteca'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Biblioteca' AND dp.port_number='2'),
 (SELECT id FROM devices WHERE name='Molinete - Entrada principal'), NULL,
 '30', '100 Mbps', 'UTP Cat5e', 'manual', 'yellow', 'Intermitencia reportada por portería'),

((SELECT id FROM devices WHERE name='Switch Biblioteca'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Biblioteca' AND dp.port_number='5'),
 (SELECT id FROM devices WHERE name='PC - Biblioteca'), NULL,
 '20', '100 Mbps', 'UTP Cat5e', 'auto', NULL, NULL),

((SELECT id FROM devices WHERE name='Switch Biblioteca'),
 (SELECT dp.id FROM device_ports dp JOIN devices d ON d.id = dp.device_id WHERE d.name='Switch Biblioteca' AND dp.port_number='16'),
 (SELECT id FROM devices WHERE name='PC - Sexto Grado'), NULL,
 '20', '100 Mbps', 'UTP Cat5e', 'auto', NULL, NULL);

-- Refleja de inmediato el estado manual (si no, se actualiza solo con el primer ping automático)
UPDATE connections SET status = manual_status WHERE status_mode = 'manual';
