<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

$pdo = db();
if (!auth_is_enabled($pdo) || auth_is_logged_in()) {
    header('Location: index.php');
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ethernet-ping · Iniciar sesión</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="login-page">

<div class="login-box">
    <div class="login-brand">
        <span class="brand">🔌 ethernet-ping</span>
        <span class="brand-sub">Mapa de infraestructura de red</span>
    </div>
    <form id="loginForm">
        <label>Contraseña
            <input type="password" id="loginPassword" autofocus required autocomplete="current-password">
        </label>
        <button type="submit" class="btn btn-primary" id="btnLogin">Entrar</button>
        <p id="loginError" class="login-error hidden"></p>
    </form>
</div>

<script>
document.getElementById('loginForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const err = document.getElementById('loginError');
    const btn = document.getElementById('btnLogin');
    err.classList.add('hidden');
    btn.disabled = true;
    try {
        const res = await fetch('api/auth.php?action=login', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ password: document.getElementById('loginPassword').value }),
        });
        const data = await res.json().catch(() => null);
        if (!res.ok) throw new Error((data && data.error) || 'No se pudo iniciar sesión.');
        window.location.href = 'index.php';
    } catch (ex) {
        err.textContent = ex.message;
        err.classList.remove('hidden');
        btn.disabled = false;
    }
});
</script>

</body>
</html>
