<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_auth_page(db());
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ethernet-ping · Mapa de red</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<header class="topbar">
    <div class="topbar-left">
        <span class="brand">🔌 ethernet-ping</span>
        <span class="brand-sub">Mapa de infraestructura de red</span>
    </div>

    <div class="topbar-center">
        <input id="searchInput" type="text" placeholder="Buscar dispositivo, IP o MAC…" autocomplete="off">
        <select id="typeFilter">
            <option value="">Todos los tipos</option>
        </select>
        <select id="vlanFilter">
            <option value="">Todas las VLAN</option>
        </select>
    </div>

    <div class="topbar-right">
        <div class="btn-group">
            <button id="btnAddDevice" class="btn btn-primary">+ Dispositivo</button>
            <button id="btnConnectMode" class="btn">🔗 Conectar</button>
            <button id="btnDiscover" class="btn" title="Buscar dispositivos en la red (ping + ARP)">🔍 Descubrir</button>
        </div>
        <div class="topbar-sep"></div>
        <div class="btn-group">
            <button id="btnPingNow" class="btn" title="Verificar ahora">↻</button>
            <label class="autopoll-toggle" title="Verificación automática periódica">
                <input type="checkbox" id="autoPollToggle" checked>
                <span>Auto (<span id="pollIntervalLabel">30s</span>)</span>
            </label>
            <button id="btnToggleDash" class="btn">📊 Monitoreo</button>
            <button id="btnSettings" class="btn" title="Configuración">⚙ Configuración</button>
            <?php if (auth_is_enabled(db())): ?>
            <button id="btnLogout" class="btn" title="Cerrar sesión">🚪 Salir</button>
            <?php endif; ?>
        </div>
    </div>
</header>

<div class="app-body">

    <aside id="dashboard" class="dashboard">
        <div class="dash-header">
            <h2>Panel de monitoreo</h2>
            <button id="btnCloseDash" class="icon-btn" title="Cerrar">✕</button>
        </div>

        <div class="dash-section">
            <div class="stat-grid">
                <div class="stat-tile">
                    <span class="stat-value" id="statTotalDevices">–</span>
                    <span class="stat-label">Dispositivos</span>
                </div>
                <div class="stat-tile">
                    <span class="stat-value" id="statTotalConns">–</span>
                    <span class="stat-label">Conexiones</span>
                </div>
                <div class="stat-tile">
                    <span class="stat-value" id="statPortsUsed">–</span>
                    <span class="stat-label">Puertos usados</span>
                </div>
                <div class="stat-tile">
                    <span class="stat-value" id="statPortsFree">–</span>
                    <span class="stat-label">Puertos libres</span>
                </div>
            </div>
        </div>

        <div class="dash-section">
            <h3>Estado de dispositivos</h3>
            <div class="status-bars" id="deviceStatusBars"></div>
        </div>

        <div class="dash-section">
            <h3>Estado de conexiones</h3>
            <div class="status-bars" id="connStatusBars"></div>
        </div>

        <div class="dash-section">
            <h3>Dispositivos por tipo</h3>
            <div id="typeBreakdown" class="type-breakdown"></div>
        </div>

        <div class="dash-section">
            <h3>⚠ Problemas detectados</h3>
            <div id="problemsList" class="problems-list">
                <p class="muted">Sin problemas detectados.</p>
            </div>
        </div>

        <div class="dash-footer">
            <span id="lastCheckLabel" class="muted">Sin verificaciones aún</span>
        </div>
    </aside>

    <main class="canvas-wrap">
        <div id="canvas" class="canvas">
            <svg id="linksSvg" class="links-svg"></svg>
            <div id="world" class="world">
                <img id="mapBackgroundImg" class="map-bg hidden" alt="">
            </div>
        </div>

        <div id="connTooltip" class="conn-tooltip hidden"></div>

        <div class="legend collapsed" id="legend">
            <button type="button" id="btnToggleLegend" class="legend-toggle-btn" title="Mostrar/ocultar leyenda">
                🔗 Leyenda de conexiones <span class="legend-caret">▾</span>
            </button>
            <div class="legend-body" id="legendBody">
                <div class="legend-row" id="legendStatus"></div>
            </div>
        </div>

        <div class="zoom-controls">
            <button id="zoomIn" class="icon-btn">＋</button>
            <button id="zoomOut" class="icon-btn">－</button>
            <button id="zoomReset" class="icon-btn" title="Restablecer vista">⤢</button>
        </div>

        <div id="connectBanner" class="connect-banner hidden">
            Modo conexión: hacé clic en el dispositivo/puerto de <b>origen</b> y luego en el de <b>destino</b>.
            <button id="btnCancelConnect" class="btn btn-small">Cancelar</button>
        </div>
    </main>

    <aside id="detailPanel" class="detail-panel hidden">
        <div class="detail-header">
            <h2 id="detailTitle">Dispositivo</h2>
            <button id="btnCloseDetail" class="icon-btn" title="Cerrar">✕</button>
        </div>
        <div id="detailBody" class="detail-body"></div>
    </aside>

</div>

<!-- ---------- Modal: alta/edición de dispositivo ---------- -->
<div id="deviceModal" class="modal-overlay hidden">
    <div class="modal">
        <div class="modal-header">
            <h2 id="deviceModalTitle">Nuevo dispositivo</h2>
            <button class="icon-btn js-close-modal">✕</button>
        </div>
        <form id="deviceForm" class="modal-body">
            <input type="hidden" id="deviceId">
            <label>Nombre *
                <input type="text" id="deviceName" required maxlength="120" placeholder="Ej: PC - Recepción">
            </label>
            <label>Tipo *
                <select id="deviceType" required></select>
            </label>
            <div class="form-row">
                <label>Dirección IP
                    <input type="text" id="deviceIp" maxlength="45" placeholder="192.168.0.10">
                </label>
                <label>Dirección MAC
                    <input type="text" id="deviceMac" maxlength="17" placeholder="AA:BB:CC:DD:EE:FF">
                </label>
            </div>
            <div class="form-row">
                <label>Grupo de trabajo / dominio
                    <input type="text" id="deviceWorkgroup" maxlength="120">
                </label>
                <label>Ubicación
                    <input type="text" id="deviceLocation" maxlength="150" placeholder="Ej: Biblioteca">
                </label>
            </div>
            <div class="form-row">
                <label>Modelo
                    <input type="text" id="deviceModel" maxlength="120" placeholder="Ej: TP-Link TL-SG1024">
                </label>
                <label>Cantidad de puertos
                    <input type="number" id="devicePortCount" min="0" max="512" placeholder="Vacío = un solo puerto">
                </label>
            </div>
            <label>Notas
                <textarea id="deviceNotes" rows="2" maxlength="2000"></textarea>
            </label>
            <label class="checkbox-line">
                <input type="checkbox" id="devicePingEnabled" checked>
                Verificar estado automáticamente por ping
            </label>
            <div class="modal-actions">
                <button type="button" id="btnDeleteDevice" class="btn btn-danger hidden">Eliminar</button>
                <div class="modal-actions-right">
                    <button type="button" class="btn js-close-modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Guardar</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ---------- Modal: alta/edición de conexión ---------- -->
<div id="connModal" class="modal-overlay hidden">
    <div class="modal">
        <div class="modal-header">
            <h2 id="connModalTitle">Nueva conexión</h2>
            <button class="icon-btn js-close-modal">✕</button>
        </div>
        <form id="connForm" class="modal-body">
            <input type="hidden" id="connId">
            <div class="conn-endpoint-summary" id="connEndpointSummary"></div>

            <div class="form-row">
                <label>Puerto de origen
                    <select id="connSourcePort"><option value="">— (único puerto) —</option></select>
                </label>
                <label>Puerto de destino
                    <select id="connDestPort"><option value="">— (único puerto) —</option></select>
                </label>
            </div>
            <div id="connPortHint" class="conn-port-hint hidden"></div>
            <div class="form-row">
                <label>VLAN
                    <input type="text" id="connVlan" maxlength="20" placeholder="Ej: 10">
                </label>
                <label>Velocidad
                    <select id="connSpeed">
                        <option value="">Sin especificar</option>
                        <option>10 Mbps</option>
                        <option>100 Mbps</option>
                        <option>1 Gbps</option>
                        <option>2.5 Gbps</option>
                        <option>10 Gbps</option>
                    </select>
                </label>
            </div>
            <div class="form-row">
                <label>Tipo de cable
                    <select id="connCableType">
                        <option value="">Sin especificar</option>
                        <option>UTP Cat5e</option>
                        <option>UTP Cat6</option>
                        <option>UTP Cat6a</option>
                        <option>Fibra óptica</option>
                        <option>Inalámbrico</option>
                    </select>
                </label>
                <label>Estado
                    <select id="connStatusMode">
                        <option value="auto">Automático (según ping)</option>
                        <option value="manual">Manual</option>
                    </select>
                </label>
            </div>
            <label id="connManualStatusWrap" class="hidden">Estado manual
                <select id="connManualStatus">
                    <option value="green">🟢 Activa</option>
                    <option value="yellow">🟡 Advertencia</option>
                    <option value="red">🔴 Caída</option>
                    <option value="gray">⚪ Sin verificar</option>
                </select>
            </label>
            <label>Notas
                <textarea id="connNotes" rows="2" maxlength="2000"></textarea>
            </label>
            <div id="connHistorySection" class="conn-history-section hidden">
                <h3>Historial reciente</h3>
                <div id="connHistoryBox"></div>
            </div>
            <div class="modal-actions">
                <button type="button" id="btnDeleteConn" class="btn btn-danger hidden">Eliminar</button>
                <div class="modal-actions-right">
                    <button type="button" class="btn js-close-modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Guardar</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ---------- Modal: descubrir dispositivos en la red (ping + ARP) ---------- -->
<div id="discoverModal" class="modal-overlay hidden">
    <div class="modal modal-wide">
        <div class="modal-header">
            <h2>🔍 Descubrir dispositivos en la red</h2>
            <button class="icon-btn js-close-modal">✕</button>
        </div>
        <div class="modal-body">
            <p class="muted" style="margin:0;">
                Busca equipos conectados a la red por ping y tabla ARP (sin SNMP, así que no
                puede saber a qué switch/puerto está enchufado cada uno — eso lo elegís vos
                después de agregarlos).
            </p>
            <div class="form-row discover-scan-row">
                <label>Subred a escanear
                    <input type="text" id="discoverSubnet" placeholder="192.168.0.0/24">
                </label>
                <button type="button" id="btnRunScan" class="btn btn-primary">Escanear</button>
            </div>
            <div id="discoverStatus" class="muted"></div>
            <div id="discoverResults" class="discover-results"></div>
            <div class="form-row discover-autoconnect-row">
                <label>Conectar automáticamente a
                    <select id="discoverAnchorDevice">
                        <option value="">— sin conexión automática —</option>
                    </select>
                </label>
                <label class="checkbox-line discover-wifi-check">
                    <input type="checkbox" id="discoverMarkWifi">
                    Marcar como conexión WiFi 📶
                </label>
            </div>
            <p class="muted discover-autoconnect-hint">
                No hay forma de saber a qué puerto físico está enchufado cada equipo sin SNMP, así
                que esto solo crea una conexión "genérica" hacia el equipo elegido — después la
                podés editar para asignarle puerto, VLAN, etc.
            </p>
            <div class="modal-actions">
                <span id="discoverSelectedCount" class="muted"></span>
                <div class="modal-actions-right">
                    <button type="button" class="btn js-close-modal">Cerrar</button>
                    <button type="button" id="btnAddDiscovered" class="btn btn-primary" disabled>Agregar seleccionados</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ---------- Modal: configuración (ping, notificaciones) ---------- -->
<div id="settingsModal" class="modal-overlay hidden">
    <div class="modal modal-wide">
        <div class="modal-header">
            <h2>⚙ Configuración</h2>
            <button class="icon-btn js-close-modal">✕</button>
        </div>
        <div class="modal-body">

            <div class="settings-section">
                <h3>Verificación de red</h3>
                <div class="form-row">
                    <label>Intervalo de verificación automática (segundos)
                        <input type="number" id="setPingInterval" min="5" max="3600">
                    </label>
                    <label>Cantidad de pings por verificación
                        <input type="number" id="setPingCount" min="1" max="10">
                    </label>
                </div>
                <label>Timeout por ping (ms)
                    <input type="number" id="setPingTimeout" min="100" max="10000">
                </label>
            </div>

            <div class="settings-section">
                <h3>Notificaciones · Telegram</h3>
                <label class="checkbox-line">
                    <input type="checkbox" id="setTelegramEnabled">
                    Habilitar notificaciones por Telegram
                </label>
                <div class="form-row">
                    <label>Token del bot
                        <input type="text" id="setTelegramToken" placeholder="123456789:ABC-defGhIjk...">
                    </label>
                    <label>Chat ID
                        <input type="text" id="setTelegramChat" placeholder="-100123456789">
                    </label>
                </div>
                <div class="settings-test-row">
                    <button type="button" class="btn btn-small" id="btnTestTelegram">✅ Probar conectado</button>
                    <button type="button" class="btn btn-small" id="btnTestTelegramDown">🔴 Probar caída</button>
                    <span class="settings-test-result" id="testTelegramResult"></span>
                </div>
            </div>

            <div class="settings-section">
                <h3>Notificaciones · Correo</h3>
                <label class="checkbox-line">
                    <input type="checkbox" id="setEmailEnabled">
                    Habilitar notificaciones por correo
                </label>
                <label>Correo destino
                    <input type="text" id="setEmailTo" placeholder="admin@ejemplo.com">
                </label>
                <div class="settings-test-row">
                    <button type="button" class="btn btn-small" id="btnTestEmail">Probar</button>
                    <span class="settings-test-result" id="testEmailResult"></span>
                </div>
            </div>

            <div class="settings-section">
                <label>Espera mínima entre avisos repetidos de la misma entidad (minutos)
                    <input type="number" id="setCooldown" min="0" max="1440">
                </label>
            </div>

            <div class="settings-section">
                <h3>Escalamiento de alertas</h3>
                <p class="muted" style="margin-top:0;">
                    Si algo sigue caído después de este tiempo, se manda un segundo aviso — útil para
                    lo que no se puede permitir que pase desapercibido (ej: el transmisor).
                </p>
                <label class="checkbox-line">
                    <input type="checkbox" id="setEscalationEnabled">
                    Habilitar escalamiento
                </label>
                <div class="form-row">
                    <label>Sigue caído después de (minutos)
                        <input type="number" id="setEscalationMinutes" min="1" max="1440">
                    </label>
                    <label>Chat ID de Telegram para el escalamiento
                        <input type="text" id="setEscalationTelegramChat" placeholder="-100123456789">
                    </label>
                </div>
                <label>Correo para el escalamiento
                    <input type="text" id="setEscalationEmail" placeholder="guardia@ejemplo.com">
                </label>
                <p class="muted" style="margin-bottom:0;">
                    Usa el mismo bot de Telegram configurado arriba, solo cambia a qué chat/correo llega.
                </p>
            </div>

            <div class="settings-section">
                <h3>Historial de latencia</h3>
                <label>Guardar muestras de ping por (horas)
                    <input type="number" id="setSamplesRetention" min="1" max="720">
                </label>
            </div>

            <div class="settings-section">
                <h3>Seguridad · Login</h3>
                <p class="muted" style="margin-top:0;" id="authStatusLabel">Cargando…</p>
                <div class="form-row">
                    <label id="authCurrentRow" class="hidden">Contraseña actual
                        <input type="password" id="authCurrentPassword" autocomplete="current-password">
                    </label>
                    <label>Nueva contraseña
                        <input type="password" id="authNewPassword" autocomplete="new-password" placeholder="Dejar vacío para desactivar el login">
                    </label>
                </div>
                <div class="settings-test-row">
                    <button type="button" class="btn btn-small" id="btnSetPassword">Guardar contraseña</button>
                    <span class="settings-test-result" id="authResult"></span>
                </div>
            </div>

            <div class="settings-section">
                <h3>Fondo del mapa (plano del estudio)</h3>
                <p class="muted" style="margin-top:0;">
                    Subí una foto o plano de la planta para ubicar los equipos sobre el lugar real
                    (además de cómo están conectados entre sí).
                </p>
                <div class="settings-test-row">
                    <label class="btn btn-small" id="btnMapBgUploadLabel" style="cursor:pointer;">
                        🖼️ Subir imagen
                        <input type="file" id="mapBgFile" accept=".jpg,.jpeg,.png,.webp" style="display:none;">
                    </label>
                    <button type="button" class="btn btn-small" id="btnMapBgRemove">Quitar fondo</button>
                    <span class="settings-test-result" id="mapBgResult"></span>
                </div>
                <label>Opacidad del fondo
                    <input type="range" id="mapBgOpacity" min="5" max="90" step="5">
                </label>
            </div>

            <div class="settings-section">
                <h3>Copia de seguridad</h3>
                <p class="muted" style="margin-top:0;">
                    Exportá todo (dispositivos, conexiones, configuración, historial) a un archivo. Si el
                    servidor se rompe, con ese archivo se reconstruye todo el mapa.
                </p>
                <div class="settings-test-row">
                    <button type="button" class="btn btn-small" id="btnBackupExport">⬇ Descargar backup</button>
                    <label class="btn btn-small" id="btnBackupImportLabel" style="cursor:pointer;">
                        ⬆ Restaurar desde archivo
                        <input type="file" id="backupImportFile" accept=".json" style="display:none;">
                    </label>
                </div>
                <p class="muted" id="backupResult" style="margin-bottom:0;"></p>
            </div>

            <div class="modal-actions">
                <span class="muted" style="font-size:11.5px;">
                    Los cambios recién se aplican al hacer clic en Guardar.
                </span>
                <div class="modal-actions-right">
                    <button type="button" class="btn js-close-modal">Cancelar</button>
                    <button type="button" id="btnSaveSettings" class="btn btn-primary">Guardar</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ---------- Modal: mantenimiento de un dispositivo ---------- -->
<div id="maintenanceModal" class="modal-overlay hidden">
    <div class="modal">
        <div class="modal-header">
            <h2>🛠 Modo mantenimiento</h2>
            <button class="icon-btn js-close-modal">✕</button>
        </div>
        <form id="maintenanceForm" class="modal-body">
            <input type="hidden" id="maintenanceDeviceId">
            <p class="muted" style="margin-top:0;">
                Mientras está activo, este equipo (y sus conexiones) no van a mandar avisos de
                Telegram/correo aunque se caigan. El mapa y el historial siguen mostrando el estado real.
            </p>
            <label>Duración
                <select id="maintenanceDuration">
                    <option value="30">30 minutos</option>
                    <option value="60" selected>1 hora</option>
                    <option value="120">2 horas</option>
                    <option value="240">4 horas</option>
                    <option value="480">8 horas</option>
                    <option value="1440">24 horas</option>
                    <option value="0">Sin límite (hasta que lo desactive)</option>
                </select>
            </label>
            <label>Nota (opcional)
                <input type="text" id="maintenanceNote" maxlength="255" placeholder="Ej: cambio de switch programado">
            </label>
            <div class="modal-actions">
                <button type="button" id="btnEndMaintenance" class="btn btn-danger hidden">Desactivar mantenimiento</button>
                <div class="modal-actions-right">
                    <button type="button" class="btn js-close-modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Activar</button>
                </div>
            </div>
        </form>
    </div>
</div>

<div id="toast" class="toast hidden"></div>

<script src="assets/js/app.js"></script>
</body>
</html>
