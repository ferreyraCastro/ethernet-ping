<?php
/**
 * Imagen de fondo del mapa (plano/foto del estudio), para ubicar los
 * equipos sobre la planta física real. Se guarda un solo archivo a la vez
 * en assets/uploads/ — subir uno nuevo reemplaza al anterior.
 *
 * POST   /api/map_background.php  (multipart/form-data, campo "image")
 * DELETE /api/map_background.php  -> quita el fondo actual
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
require_auth_api($pdo);

const UPLOAD_DIR = __DIR__ . '/../assets/uploads';
const ALLOWED_EXT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
const MAX_BYTES = 12 * 1024 * 1024; // 12 MB

function remove_current_background(PDO $pdo): void
{
    $current = (string) get_setting($pdo, 'map_background_image', '');
    if ($current !== '') {
        $path = __DIR__ . '/../' . ltrim($current, '/');
        if (is_file($path)) @unlink($path);
    }
    set_setting($pdo, 'map_background_image', '');
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'DELETE') {
    remove_current_background($pdo);
    json_out(['ok' => true]);
}

if ($method === 'POST') {
    if (empty($_FILES['image']) || !is_uploaded_file($_FILES['image']['tmp_name'])) {
        json_error('No se recibió ningún archivo.', 422);
    }
    $file = $_FILES['image'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_error('Error al subir el archivo (código ' . $file['error'] . ').', 422);
    }
    if ($file['size'] > MAX_BYTES) {
        json_error('La imagen es demasiado grande (máximo 12 MB).', 422);
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!isset(ALLOWED_EXT[$ext])) {
        json_error('Formato no soportado. Usá JPG, PNG o WEBP.', 422);
    }

    if (!is_dir(UPLOAD_DIR)) {
        @mkdir(UPLOAD_DIR, 0775, true);
    }
    if (!is_dir(UPLOAD_DIR) || !is_writable(UPLOAD_DIR)) {
        json_error('No se pudo escribir en assets/uploads/ — revisá los permisos de la carpeta.', 500);
    }

    remove_current_background($pdo); // borra el archivo anterior, si había uno con otra extensión

    $filename = 'map_background_' . time() . '.' . $ext;
    $dest = UPLOAD_DIR . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        json_error('No se pudo guardar la imagen en el servidor.', 500);
    }

    $relativeUrl = 'assets/uploads/' . $filename;
    set_setting($pdo, 'map_background_image', $relativeUrl);

    json_out(['ok' => true, 'url' => $relativeUrl]);
}

json_error('Método no soportado.', 405);
