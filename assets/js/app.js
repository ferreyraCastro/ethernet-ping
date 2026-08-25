/* ethernet-ping · mapa de red — lógica de frontend (sin dependencias externas) */
(function () {
'use strict';

const SVG_NS = 'http://www.w3.org/2000/svg';

const API = {
    devices: 'api/devices.php',
    ports: 'api/ports.php',
    connections: 'api/connections.php',
    ping: 'api/ping.php',
    stats: 'api/stats.php',
    discover: 'api/discover.php',
    settings: 'api/settings.php',
    events: 'api/events.php',
    traceroute: 'api/traceroute.php',
    backup: 'api/backup.php',
    deviceStats: 'api/device_stats.php',
    auth: 'api/auth.php',
    mapBackground: 'api/map_background.php',
};

const DEVICE_TYPES = [
    { key: 'pc',             label: 'PC / Notebook',            icon: '💻', color: '--type-pc' },
    { key: 'switch',         label: 'Switch',                   icon: '🔀', color: '--type-switch' },
    { key: 'router',         label: 'Router',                   icon: '📡', color: '--type-router' },
    { key: 'modem',          label: 'Módem',                    icon: '📶', color: '--type-modem' },
    { key: 'ap',             label: 'Access Point',             icon: '📶', color: '--type-ap' },
    { key: 'printer',        label: 'Impresora de red',         icon: '🖨️', color: '--type-printer' },
    { key: 'camera',         label: 'Cámara IP',                icon: '📷', color: '--type-camera' },
    { key: 'server',         label: 'Servidor',                 icon: '🖥️', color: '--type-server' },
    { key: 'access_control', label: 'Control de acceso',        icon: '🪪', color: '--type-access_control' },
    { key: 'ip_phone',       label: 'Teléfono IP',               icon: '☎️', color: '--type-ip_phone' },
    { key: 'internet',       label: 'Internet / Enlace externo', icon: '🌐', color: '--type-internet' },
    { key: 'video_equipment', label: 'Equipo de video',          icon: '🎥', color: '--type-video_equipment' },
    { key: 'audio_equipment', label: 'Equipo de audio',          icon: '🎚️', color: '--type-audio_equipment' },
    { key: 'tv',             label: 'Televisor',                 icon: '📺', color: '--type-tv' },
    { key: 'mobile',         label: 'Celular / Smartphone',      icon: '📱', color: '--type-mobile' },
    { key: 'other',          label: 'Otro',                      icon: '❔', color: '--type-other' },
];
const TYPE_MAP = Object.fromEntries(DEVICE_TYPES.map(t => [t.key, t]));

const STATUS_LABEL = { green: 'Activa / OK', yellow: 'Advertencia', red: 'Caída / inactivo', gray: 'Sin verificar' };
const WIFI_CABLE_TYPES = ['Inalámbrico', 'inalambrico', 'wifi', 'WiFi', 'Wi-Fi'];
function isWifiConn(c) { return !!(c.cable_type && WIFI_CABLE_TYPES.some((w) => w.toLowerCase() === c.cable_type.toLowerCase())); }

// ---------------------------------------------------------------- state
const state = {
    devices: [],
    devicesById: {},
    connections: [],
    connById: {},
    selectedDeviceId: null,
    pan: { x: 90, y: 50 },
    zoom: 1,
    search: '',
    typeFilter: '',
    vlanFilter: '',
    connectMode: false,
    connectSource: null,
    pollTimer: null,
    pollIntervalSec: 30,
    anchorOffsets: {},
};

let pendingNewPos = null;
let dragState = { active: false };
let panState = { active: false };
let dragRAF = null;

// ------------------------------------------------------------ DOM refs
const $ = (id) => document.getElementById(id);
let el = {}; // populated in init()

// ============================================================ helpers
function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
function clamp(v, min, max) { return Math.max(min, Math.min(max, v)); }

function formatDate(raw) {
    if (!raw) return '—';
    try {
        const d = new Date(String(raw).replace(' ', 'T'));
        if (isNaN(d.getTime())) return raw;
        return d.toLocaleString('es-AR', { day: '2-digit', month: '2-digit', year: '2-digit', hour: '2-digit', minute: '2-digit' });
    } catch (e) { return raw; }
}

let toastTimer = null;
function toast(msg, isError) {
    const t = el.toast;
    t.textContent = msg;
    t.classList.toggle('error', !!isError);
    t.classList.remove('hidden');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => t.classList.add('hidden'), 3200);
}

async function apiFetch(url, method, body) {
    const opts = { method: method || 'GET', headers: {} };
    if (body !== undefined && body !== null) {
        opts.headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
    }
    const res = await fetch(url, opts);
    let data = null;
    try { data = await res.json(); } catch (e) { /* no body */ }
    if (!res.ok) {
        throw new Error((data && data.error) ? data.error : ('Error HTTP ' + res.status));
    }
    return data;
}

// ============================================================ data load
async function loadAll() {
    try {
        const [devRes, connRes] = await Promise.all([apiFetch(API.devices), apiFetch(API.connections)]);
        state.devices = devRes.devices || [];
        state.devicesById = Object.fromEntries(state.devices.map((d) => [String(d.id), d]));
        state.connections = connRes.connections || [];
        state.connById = Object.fromEntries(state.connections.map((c) => [String(c.id), c]));

        renderWorld();
        measureAnchors();
        renderLinks();
        populateVlanFilter();
        applyFilters();
        refreshDetailPanelIfOpen();
    } catch (e) {
        toast('Error cargando datos: ' + e.message, true);
    }
}

async function loadStats() {
    try {
        const s = await apiFetch(API.stats);
        renderDashboard(s);
    } catch (e) { /* silencioso: el panel de monitoreo no es crítico */ }
}

// ============================================================ rendering: world/cards
function renderWorld() {
    el.world.innerHTML = '';
    el.world.appendChild(el.mapBackgroundImg); // el.world.innerHTML='' lo desprende; se vuelve a poner primero
    state.devices.forEach((d) => {
        const card = createCardEl(d);
        if (String(d.id) === String(state.selectedDeviceId)) card.classList.add('selected');
        el.world.appendChild(card);
    });
}

function createCardEl(device) {
    const t = TYPE_MAP[device.type] || TYPE_MAP.other;
    const card = document.createElement('div');
    card.className = 'device-card' + (device.maintenance_enabled ? ' maintenance' : '');
    card.dataset.id = device.id;
    card.style.left = device.pos_x + 'px';
    card.style.top = device.pos_y + 'px';

    const header = document.createElement('div');
    header.className = 'dc-header';
    const icon = document.createElement('div');
    icon.className = 'dc-icon';
    icon.style.background = `var(${t.color})`;
    icon.textContent = t.icon;
    const name = document.createElement('div');
    name.className = 'dc-name';
    name.textContent = device.name;
    name.title = device.name;
    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.className = 'dc-edit';
    editBtn.textContent = '✏️';
    editBtn.title = 'Editar dispositivo';
    editBtn.addEventListener('click', (e) => { e.stopPropagation(); openDeviceModal(device); });
    header.append(icon, name);
    if (device.maintenance_enabled) {
        const badge = document.createElement('span');
        badge.className = 'dc-maint-badge';
        badge.textContent = '🛠';
        badge.title = 'En mantenimiento' + (device.maintenance_until
            ? (' hasta ' + formatDate(device.maintenance_until))
            : ' (sin límite)') + (device.maintenance_note ? (' — ' + device.maintenance_note) : '');
        header.appendChild(badge);
    }
    header.appendChild(editBtn);

    const meta = document.createElement('div');
    meta.className = 'dc-meta';
    const line1 = device.workgroup || device.model || t.label;
    let line2 = '';
    if (device.ip_address) line2 = 'IP: ' + device.ip_address;
    else if (device.location) line2 = 'Ubicación: ' + device.location;
    else if (device.notes) line2 = device.notes;
    meta.innerHTML = `<div>${escapeHtml(line1)}</div><div>${escapeHtml(line2)}</div>`;

    card.append(header, meta);

    if (device.port_count && device.port_count > 0) {
        const ports = document.createElement('div');
        ports.className = 'dc-ports';
        (device.ports || []).forEach((p) => {
            const dot = document.createElement('div');
            dot.className = 'port-dot ' + (p.connected ? ('st-' + p.status) : 'free');
            dot.dataset.portId = p.id;
            dot.textContent = p.port_number;
            dot.title = 'Puerto ' + p.port_number + (p.label ? (' — ' + p.label) : '') + (p.connected ? ' (conectado)' : ' (libre — clic para conectar, doble clic para etiquetar)');
            dot.addEventListener('click', (e) => { e.stopPropagation(); onPortClick(device, p); });
            dot.addEventListener('dblclick', (e) => { e.stopPropagation(); renamePort(p); });
            ports.appendChild(dot);
        });
        card.appendChild(ports);
    } else {
        const footer = document.createElement('div');
        footer.className = 'dc-single-footer';
        const dot = document.createElement('div');
        dot.className = 'status-dot ' + (device.connections_count > 0 ? ('st-' + device.endpoint_status) : 'st-free');
        dot.title = device.connections_count > 0 ? 'Puerto conectado' : 'Puerto libre';
        dot.addEventListener('click', (e) => { e.stopPropagation(); onSingleDotClick(device); });
        const label = document.createElement('span');
        label.textContent = device.connections_count > 0 ? 'Conectado' : 'Sin conectar';
        footer.append(dot, label);
        card.appendChild(footer);
    }

    card.addEventListener('mousedown', (e) => {
        if (e.button !== 0) return;
        if (e.target.closest('.dc-edit') || e.target.closest('.port-dot') || e.target.closest('.status-dot')) return;
        e.stopPropagation();
        startCardDrag(device, card, e);
    });

    return card;
}

async function renamePort(port) {
    const val = prompt('Etiqueta para el puerto ' + port.port_number + ':', port.label || '');
    if (val === null) return;
    try {
        await apiFetch(API.ports + '?id=' + port.id, 'PUT', { label: val.trim() || null });
        toast('Puerto actualizado');
        await loadAll();
    } catch (e) { toast(e.message, true); }
}

function onPortClick(device, port) {
    if (state.connectMode) {
        handleConnectClick(device, port.id);
    } else if (port.connected && port.connection_id) {
        openConnModal(state.connById[port.connection_id]);
    }
}

function onSingleDotClick(device) {
    if (state.connectMode) {
        handleConnectClick(device, null);
        return;
    }
    if (device.connections_count > 0) {
        const myConns = state.connections.filter((c) => String(c.source_device_id) === String(device.id) || String(c.dest_device_id) === String(device.id));
        if (myConns.length === 1) { openConnModal(myConns[0]); return; }
    }
    openDeviceDetail(device);
}

function onCardClick(device) {
    if (state.connectMode) {
        // Clic en el cuerpo de la tarjeta (no en un puerto puntual): conecta sin
        // asignar puerto físico. Sirve tanto para equipos de un solo puerto como
        // para switches/routers/módems cuando la conexión es por WiFi u otro
        // medio que no ocupa uno de sus puertos Ethernet. Para asignar un puerto
        // concreto, hay que hacer clic en su número dentro de la grilla.
        handleConnectClick(device, null);
        return;
    }
    openDeviceDetail(device);
}

// ============================================================ anchors + links (SVG)
function measureAnchors() {
    state.anchorOffsets = {};
    el.world.querySelectorAll('.device-card').forEach((card) => {
        const id = card.dataset.id;
        const off = {};
        const singleDot = card.querySelector('.dc-single-footer .status-dot');
        if (singleDot) {
            off.single = { dx: singleDot.offsetLeft + singleDot.offsetWidth / 2, dy: singleDot.offsetTop + singleDot.offsetHeight / 2 };
        }
        const portDots = card.querySelectorAll('.port-dot');
        if (portDots.length) {
            off.ports = {};
            portDots.forEach((dot) => {
                off.ports[dot.dataset.portId] = { dx: dot.offsetLeft + dot.offsetWidth / 2, dy: dot.offsetTop + dot.offsetHeight / 2 };
            });
        }
        state.anchorOffsets[id] = off;
    });
}

function getAnchorWorld(deviceId, portId) {
    const d = state.devicesById[deviceId];
    if (!d) return { x: 0, y: 0 };
    const off = state.anchorOffsets[deviceId] || {};
    let local;
    if (portId && off.ports && off.ports[portId]) local = off.ports[portId];
    else if (off.single) local = off.single;
    else local = { dx: 10, dy: 20 };
    return { x: d.pos_x + local.dx, y: d.pos_y + local.dy };
}

function renderLinks() {
    const svg = el.linksSvg;
    svg.innerHTML = '';
    state.connections.forEach((c) => {
        const a = getAnchorWorld(c.source_device_id, c.source_port_id);
        const b = getAnchorWorld(c.dest_device_id, c.dest_port_id);
        const d = `M ${a.x} ${a.y} L ${b.x} ${b.y}`;

        const wifi = isWifiConn(c);

        const line = document.createElementNS(SVG_NS, 'path');
        line.setAttribute('d', d);
        line.setAttribute('class', 'link-line st-' + c.status + (wifi ? ' wifi' : ''));
        line.dataset.connId = c.id;

        const hit = document.createElementNS(SVG_NS, 'path');
        hit.setAttribute('d', d);
        hit.setAttribute('class', 'link-hit');
        hit.dataset.connId = c.id;

        const title = document.createElementNS(SVG_NS, 'title');
        const sp = c.source_port_number ? (' P' + c.source_port_number) : '';
        const dp = c.dest_port_number ? (' P' + c.dest_port_number) : '';
        title.textContent = `${wifi ? '📶 ' : ''}${c.source_name}${sp} → ${c.dest_name}${dp}` +
            (c.vlan ? ` · VLAN ${c.vlan}` : '') + (c.speed ? ` · ${c.speed}` : '') +
            (wifi ? ' · WiFi' : '') + ` · ${STATUS_LABEL[c.status] || c.status}`;
        hit.appendChild(title);

        hit.addEventListener('click', (e) => { e.stopPropagation(); openConnModal(c); });
        hit.addEventListener('mouseenter', (e) => {
            line.classList.add('highlight');
            showConnTooltip(c, e);
            highlightConnEndpoints(c);
        });
        hit.addEventListener('mousemove', (e) => moveConnTooltip(e));
        hit.addEventListener('mouseleave', () => {
            line.classList.remove('highlight');
            hideConnTooltip();
            clearConnEndpointHighlight();
        });

        svg.appendChild(line);
        svg.appendChild(hit);
    });
}

/**
 * Al pasar el mouse sobre una línea de conexión, marca con un efecto visual
 * el puerto exacto (o el "puntito" único) de cada extremo, para ubicarlo de
 * un vistazo en la tarjeta. Si el extremo es un equipo multipuerto pero la
 * conexión no tiene un puerto físico asignado (típico de WiFi), resalta la
 * tarjeta completa en lugar de un puerto puntual, ya que no corresponde a uno.
 */
function highlightConnEndpoints(c) {
    highlightEndpoint(c.source_device_id, c.source_port_id);
    highlightEndpoint(c.dest_device_id, c.dest_port_id);
}

function highlightEndpoint(deviceId, portId) {
    const card = el.world.querySelector('.device-card[data-id="' + deviceId + '"]');
    if (!card) return;
    // Remarca la tarjeta completa además del puerto puntual: en un switch o
    // router con muchos puertos, el puntito solo puede perderse en la
    // grilla — el borde de la tarjeta ayuda a ubicar de un vistazo cuál de
    // los dos extremos es, incluso mirando el mapa completo.
    card.classList.add('endpoint-hover');
    if (portId) {
        const dot = card.querySelector('.port-dot[data-port-id="' + portId + '"]');
        if (dot) { dot.classList.add('port-hover'); return; }
    }
    const singleDot = card.querySelector('.dc-single-footer .status-dot');
    if (singleDot) { singleDot.classList.add('port-hover'); return; }
    card.classList.add('conn-hover-card');
}

function clearConnEndpointHighlight() {
    el.world.querySelectorAll('.port-dot.port-hover, .status-dot.port-hover').forEach((n) => n.classList.remove('port-hover'));
    el.world.querySelectorAll('.device-card.conn-hover-card, .device-card.endpoint-hover')
        .forEach((n) => n.classList.remove('conn-hover-card', 'endpoint-hover'));
}

/** Texto de "puerto" de un extremo de la conexión, para el tooltip al pasar el mouse. */
function portInfoHtml(portNumber, deviceHasPorts, wifi) {
    if (portNumber) return `Puerto ${escapeHtml(portNumber)}`;
    if (wifi) return '📶 WiFi (sin puerto físico)';
    if (deviceHasPorts) return '<span class="ct-noport">sin puerto asignado</span>';
    return 'puerto único';
}

function connTooltipHtml(c) {
    const wifi = isWifiConn(c);
    const srcDevice = state.devicesById[c.source_device_id];
    const dstDevice = state.devicesById[c.dest_device_id];
    let html = `<div class="ct-title">${escapeHtml(c.source_name)} → ${escapeHtml(c.dest_name)}</div>`;
    html += `<div class="ct-row"><b>${escapeHtml(c.source_name)}:</b> ${portInfoHtml(c.source_port_number, !!(srcDevice && srcDevice.port_count), wifi)}</div>`;
    html += `<div class="ct-row"><b>${escapeHtml(c.dest_name)}:</b> ${portInfoHtml(c.dest_port_number, !!(dstDevice && dstDevice.port_count), wifi)}</div>`;
    const meta = [];
    if (c.vlan) meta.push('VLAN ' + escapeHtml(c.vlan));
    if (c.speed) meta.push(escapeHtml(c.speed));
    meta.push(wifi ? '📶 WiFi' : (c.cable_type ? escapeHtml(c.cable_type) : 'Cableado'));
    meta.push(STATUS_LABEL[c.status] || c.status);
    html += `<div class="ct-row">${meta.join(' · ')}</div>`;
    return html;
}

function showConnTooltip(c, e) {
    el.connTooltip.innerHTML = connTooltipHtml(c);
    el.connTooltip.classList.remove('hidden');
    moveConnTooltip(e);
}
function moveConnTooltip(e) {
    if (el.connTooltip.classList.contains('hidden')) return;
    const pad = 14;
    let x = e.clientX + pad;
    let y = e.clientY + pad;
    const rect = el.connTooltip.getBoundingClientRect();
    if (x + rect.width > window.innerWidth - 8) x = e.clientX - rect.width - pad;
    if (y + rect.height > window.innerHeight - 8) y = e.clientY - rect.height - pad;
    el.connTooltip.style.left = x + 'px';
    el.connTooltip.style.top = y + 'px';
}
function hideConnTooltip() {
    el.connTooltip.classList.add('hidden');
}

// ============================================================ pan / zoom
function applyTransform() {
    const t = `translate(${state.pan.x}px, ${state.pan.y}px) scale(${state.zoom})`;
    el.world.style.transform = t;
    el.linksSvg.style.transform = t;
}

function zoomBy(factor) {
    const rect = el.canvas.getBoundingClientRect();
    zoomAt(rect.width / 2, rect.height / 2, factor);
}
function zoomAt(px, py, factor) {
    const newZoom = clamp(state.zoom * factor, 0.3, 2.5);
    const worldX = (px - state.pan.x) / state.zoom;
    const worldY = (py - state.pan.y) / state.zoom;
    state.pan.x = px - worldX * newZoom;
    state.pan.y = py - worldY * newZoom;
    state.zoom = newZoom;
    applyTransform();
}

function focusDevice(id) {
    const d = state.devicesById[id];
    if (!d) return;
    const rect = el.canvas.getBoundingClientRect();
    const cardCenterX = d.pos_x + 110, cardCenterY = d.pos_y + 55;
    state.pan.x = rect.width / 2 - cardCenterX * state.zoom;
    state.pan.y = rect.height / 2 - cardCenterY * state.zoom;
    applyTransform();
    openDeviceDetail(d);
}

// ============================================================ drag: cards + canvas pan
function startCardDrag(device, card, e) {
    dragState = {
        active: true, device, card, moved: false,
        startClientX: e.clientX, startClientY: e.clientY,
        startPosX: device.pos_x, startPosY: device.pos_y,
    };
    card.classList.add('dragging');
}
function handleCardDragMove(e) {
    const dx = (e.clientX - dragState.startClientX) / state.zoom;
    const dy = (e.clientY - dragState.startClientY) / state.zoom;
    if (Math.abs(dx) > 3 || Math.abs(dy) > 3) dragState.moved = true;
    const nx = Math.round(dragState.startPosX + dx);
    const ny = Math.round(dragState.startPosY + dy);
    dragState.device.pos_x = nx;
    dragState.device.pos_y = ny;
    dragState.card.style.left = nx + 'px';
    dragState.card.style.top = ny + 'px';
    if (!dragRAF) dragRAF = requestAnimationFrame(() => { renderLinks(); dragRAF = null; });
}
function handleCardDragEnd() {
    const wasMoved = dragState.moved;
    const device = dragState.device;
    dragState.card.classList.remove('dragging');
    dragState = { active: false };
    if (wasMoved) {
        apiFetch(API.devices + '?id=' + device.id, 'PUT', { pos_x: device.pos_x, pos_y: device.pos_y })
            .catch((e) => toast('No se pudo guardar la posición: ' + e.message, true));
    } else {
        onCardClick(device);
    }
}

function initPanZoom() {
    el.canvas.addEventListener('mousedown', (e) => {
        if (e.button !== 0) return;
        if (e.target.closest('.device-card')) return;
        panState = { active: true, startX: e.clientX, startY: e.clientY, startPanX: state.pan.x, startPanY: state.pan.y };
        el.canvas.classList.add('panning');
    });

    window.addEventListener('mousemove', (e) => {
        if (panState.active) {
            state.pan.x = panState.startPanX + (e.clientX - panState.startX);
            state.pan.y = panState.startPanY + (e.clientY - panState.startY);
            applyTransform();
        } else if (dragState.active) {
            handleCardDragMove(e);
        }
    });

    window.addEventListener('mouseup', () => {
        if (panState.active) { panState = { active: false }; el.canvas.classList.remove('panning'); }
        if (dragState.active) handleCardDragEnd();
    });

    el.canvas.addEventListener('wheel', (e) => {
        e.preventDefault();
        const rect = el.canvas.getBoundingClientRect();
        zoomAt(e.clientX - rect.left, e.clientY - rect.top, e.deltaY < 0 ? 1.12 : 1 / 1.12);
    }, { passive: false });

    $('zoomIn').addEventListener('click', () => zoomBy(1.25));
    $('zoomOut').addEventListener('click', () => zoomBy(1 / 1.25));
    $('zoomReset').addEventListener('click', () => { state.zoom = 1; state.pan = { x: 90, y: 50 }; applyTransform(); });
}

function nextDropPosition() {
    const rect = el.canvas.getBoundingClientRect();
    const cx = (rect.width / 2 - state.pan.x) / state.zoom;
    const cy = (rect.height / 2 - state.pan.y) / state.zoom;
    const jitter = (Math.random() - 0.5) * 90;
    return { x: Math.round(cx - 110 + jitter), y: Math.round(cy - 45 + jitter) };
}

// ============================================================ filters
function populateVlanFilter() {
    const vlans = Array.from(new Set(state.connections.map((c) => (c.vlan || '').trim()).filter(Boolean)))
        .sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));
    const prev = state.vlanFilter;
    el.vlanFilter.innerHTML = '<option value="">Todas las VLAN</option>' +
        vlans.map((v) => `<option value="${escapeHtml(v)}">VLAN ${escapeHtml(v)}</option>`).join('');
    if (prev && vlans.includes(prev)) {
        el.vlanFilter.value = prev;
    } else {
        state.vlanFilter = '';
    }
}

function applyFilters() {
    const q = state.search.trim().toLowerCase();
    const type = state.typeFilter;
    const vlan = state.vlanFilter;
    const active = !!(q || type || vlan);
    const matched = new Set();

    let vlanDeviceIds = null;
    if (vlan) {
        vlanDeviceIds = new Set();
        state.connections.forEach((c) => {
            if ((c.vlan || '') === vlan) {
                vlanDeviceIds.add(String(c.source_device_id));
                vlanDeviceIds.add(String(c.dest_device_id));
            }
        });
    }

    el.world.querySelectorAll('.device-card').forEach((card) => {
        const d = state.devicesById[card.dataset.id];
        if (!d) return;
        let match = true;
        if (type && d.type !== type) match = false;
        if (q) {
            const hay = [d.name, d.ip_address, d.mac_address, d.workgroup, d.location, d.model].filter(Boolean).join(' ').toLowerCase();
            if (!hay.includes(q)) match = false;
        }
        if (vlan && !vlanDeviceIds.has(String(d.id))) match = false;
        card.classList.toggle('dim', active && !match);
        if (match) matched.add(String(d.id));
    });

    el.linksSvg.querySelectorAll('.link-line').forEach((line) => {
        const c = state.connById[line.dataset.connId];
        if (!c) return;
        let bothMatch = matched.has(String(c.source_device_id)) && matched.has(String(c.dest_device_id));
        if (vlan && (c.vlan || '') !== vlan) bothMatch = false;
        line.classList.toggle('dim', active && !bothMatch);
    });
}

// ============================================================ connect mode
function enterConnectMode() {
    state.connectMode = true;
    state.connectSource = null;
    el.btnConnectMode.classList.add('active');
    el.canvas.style.cursor = 'crosshair';
    updateConnectBanner('Modo conexión: hacé clic en el dispositivo/puerto de <b>origen</b>.');
}
function exitConnectMode(showToast) {
    state.connectMode = false;
    state.connectSource = null;
    el.btnConnectMode.classList.remove('active');
    el.canvas.style.cursor = '';
    el.connectBanner.classList.add('hidden');
    clearPickHighlight();
    if (showToast) toast('Modo conexión cancelado');
}
function updateConnectBanner(html) {
    el.connectBanner.innerHTML = html + ' <button id="btnCancelConnect" class="btn btn-small">Cancelar</button>';
    el.connectBanner.classList.remove('hidden');
    $('btnCancelConnect').addEventListener('click', () => exitConnectMode(true));
}
function highlightPick(deviceId, portId) {
    clearPickHighlight();
    const card = el.world.querySelector('.device-card[data-id="' + deviceId + '"]');
    if (card) card.classList.add('connect-pick');
    if (portId) {
        const dot = card && card.querySelector('.port-dot[data-port-id="' + portId + '"]');
        if (dot) dot.classList.add('pick');
    }
}
function clearPickHighlight() {
    el.world.querySelectorAll('.connect-pick').forEach((e) => e.classList.remove('connect-pick'));
    el.world.querySelectorAll('.port-dot.pick').forEach((e) => e.classList.remove('pick'));
}

function handleConnectClick(device, portId) {
    if (portId) {
        const port = (device.ports || []).find((p) => String(p.id) === String(portId));
        if (port && port.connected) { toast('Ese puerto ya está en uso.', true); return; }
    }
    if (!state.connectSource) {
        state.connectSource = { deviceId: device.id, portId: portId || null };
        highlightPick(device.id, portId);
        let portTxt = '';
        if (portId) portTxt = ' (puerto ' + ((device.ports || []).find((p) => String(p.id) === String(portId)) || {}).port_number + ')';
        else if (device.port_count) portTxt = ' (sin puerto físico — ideal para WiFi)';
        updateConnectBanner('Origen: <b>' + escapeHtml(device.name) + portTxt + '</b>. Ahora hacé clic en el <b>destino</b>.');
    } else {
        if (String(state.connectSource.deviceId) === String(device.id)) {
            toast('Elegí un dispositivo distinto para el destino.', true);
            return;
        }
        const prefill = {
            source_device_id: state.connectSource.deviceId,
            source_port_id: state.connectSource.portId,
            dest_device_id: device.id,
            dest_port_id: portId || null,
        };
        exitConnectMode(false);
        openConnModal(null, prefill);
    }
}

// ============================================================ detail panel
function closeDetailPanel() {
    el.detailPanel.classList.add('hidden');
    state.selectedDeviceId = null;
    el.world.querySelectorAll('.device-card.selected').forEach((c) => c.classList.remove('selected'));
}
function refreshDetailPanelIfOpen() {
    if (state.selectedDeviceId && state.devicesById[state.selectedDeviceId]) {
        openDeviceDetail(state.devicesById[state.selectedDeviceId], true);
    } else if (state.selectedDeviceId) {
        closeDetailPanel();
    }
}

function field(label, value) {
    return `<div class="detail-field"><div class="df-label">${escapeHtml(label)}</div><div class="df-value">${value}</div></div>`;
}
function statusBadge(s) {
    return `<span class="status-dot st-${s}" style="display:inline-block;vertical-align:middle;margin-right:5px;"></span>${STATUS_LABEL[s] || s}`;
}
function connItemHtml(c, fromDeviceId) {
    const otherIsSource = String(c.dest_device_id) === String(fromDeviceId);
    const otherName = otherIsSource ? c.source_name : c.dest_name;
    const otherPort = otherIsSource ? c.source_port_number : c.dest_port_number;
    const myPort = otherIsSource ? c.dest_port_number : c.source_port_number;
    return `<div class="conn-item" data-conn-id="${c.id}">
        <div class="conn-item-top"><span class="status-dot st-${c.status}"></span> ${escapeHtml(otherName)}</div>
        <div class="conn-item-meta">
            ${myPort ? '<span>Puerto propio: ' + escapeHtml(myPort) + '</span>' : ''}
            ${otherPort ? '<span>Puerto remoto: ' + escapeHtml(otherPort) + '</span>' : ''}
            ${c.vlan ? '<span>VLAN ' + escapeHtml(c.vlan) + '</span>' : ''}
            ${c.speed ? '<span>' + escapeHtml(c.speed) + '</span>' : ''}
        </div>
    </div>`;
}

function openDeviceDetail(device, silent) {
    el.world.querySelectorAll('.device-card.selected').forEach((c) => c.classList.remove('selected'));
    const card = el.world.querySelector('.device-card[data-id="' + device.id + '"]');
    if (card) card.classList.add('selected');
    state.selectedDeviceId = device.id;

    const t = TYPE_MAP[device.type] || TYPE_MAP.other;
    const myConns = state.connections.filter((c) => String(c.source_device_id) === String(device.id) || String(c.dest_device_id) === String(device.id));

    el.detailTitle.textContent = device.name;

    let html = '';
    html += field('Tipo', t.icon + ' ' + escapeHtml(t.label));
    if (device.ip_address) html += field('IP', escapeHtml(device.ip_address));
    if (device.mac_address) html += field('MAC', escapeHtml(device.mac_address));
    if (device.workgroup) html += field('Grupo de trabajo / dominio', escapeHtml(device.workgroup));
    if (device.location) html += field('Ubicación', escapeHtml(device.location));
    if (device.model) html += field('Modelo', escapeHtml(device.model));
    if (device.port_count) html += field('Puertos', `${device.connections_count} usados de ${device.port_count}`);
    html += field('Estado', statusBadge(device.status) + (device.ping_enabled ? '' : ' <span class="muted">(ping deshabilitado)</span>'));
    html += field('Última verificación', formatDate(device.last_checked));
    if (device.last_seen) html += field('Últ. vez activo', formatDate(device.last_seen));
    if (device.notes) html += field('Notas', escapeHtml(device.notes).replace(/\n/g, '<br>'));

    if (device.maintenance_enabled) {
        const until = device.maintenance_until ? ('hasta ' + formatDate(device.maintenance_until)) : 'sin límite';
        html += field('🛠 Mantenimiento', `<span class="maint-active-label">Activo (${until})</span>` +
            (device.maintenance_note ? ('<br><span class="muted">' + escapeHtml(device.maintenance_note) + '</span>') : ''));
    }

    html += `<div class="detail-actions">
        <button class="btn btn-primary" id="btnEditFromDetail">✏️ Editar</button>
        <button class="btn" id="btnConnectFromDetail">🔗 Conectar desde acá</button>
        ${device.ip_address ? '<button class="btn" id="btnTraceroute">🛰️ Verificar ruta</button>' : ''}
        <button class="btn" id="btnMaintenance">${device.maintenance_enabled ? '🛠 Editar mantenimiento' : '🛠 Activar mantenimiento'}</button>
    </div>`;
    if (device.ip_address) {
        html += `<div id="tracerouteBox" class="traceroute-box hidden"></div>`;
    }

    html += `<h3 style="font-size:11.5px;text-transform:uppercase;color:var(--text-muted);margin:14px 0 8px;">Conexiones (${myConns.length})</h3>`;
    html += myConns.length ? myConns.map((c) => connItemHtml(c, device.id)).join('') : '<p class="muted">Sin conexiones registradas.</p>';

    if (device.ip_address) {
        html += `<h3 style="font-size:11.5px;text-transform:uppercase;color:var(--text-muted);margin:14px 0 8px;">Latencia y disponibilidad</h3>`;
        html += `<div id="deviceStatsBox"><p class="muted">Cargando…</p></div>`;
    }

    html += `<h3 style="font-size:11.5px;text-transform:uppercase;color:var(--text-muted);margin:14px 0 8px;">Historial reciente</h3>`;
    html += `<div id="deviceHistoryBox"><p class="muted">Cargando…</p></div>`;

    el.detailBody.innerHTML = html;
    el.detailPanel.classList.remove('hidden');

    loadEntityHistory($('deviceHistoryBox'), 'device', device.id);
    if (device.ip_address) {
        loadDeviceStats($('deviceStatsBox'), device.id);
    }

    $('btnEditFromDetail').addEventListener('click', () => openDeviceModal(device));
    $('btnConnectFromDetail').addEventListener('click', () => {
        enterConnectMode();
        state.connectSource = { deviceId: device.id, portId: null };
        highlightPick(device.id, null);
        const portNote = device.port_count
            ? ' (sin puerto físico — ideal para WiFi; para un puerto concreto cancelá y hacé clic en su número en la tarjeta)'
            : '';
        updateConnectBanner('Origen: <b>' + escapeHtml(device.name) + portNote + '</b>. Ahora hacé clic en el <b>destino</b>.');
    });
    if (device.ip_address) {
        $('btnTraceroute').addEventListener('click', () => runTracerouteFor(device));
    }
    $('btnMaintenance').addEventListener('click', () => openMaintenanceModal(device));
    el.detailBody.querySelectorAll('.conn-item').forEach((item) => {
        item.addEventListener('click', () => openConnModal(state.connById[item.dataset.connId]));
    });
}

// ============================================================ historial
async function loadEntityHistory(containerEl, entityType, entityId) {
    if (!containerEl) return;
    containerEl.innerHTML = '<p class="muted">Cargando…</p>';
    try {
        const r = await apiFetch(API.events + '?entity_type=' + entityType + '&entity_id=' + entityId + '&days=30&limit=25');
        renderHistoryBox(containerEl, r);
    } catch (e) {
        containerEl.innerHTML = '<p class="muted">No se pudo cargar el historial.</p>';
    }
}

function renderHistoryBox(containerEl, r) {
    const summary = `<div class="history-summary">${r.down_count} caída${r.down_count === 1 ? '' : 's'} en los últimos ${r.days} días</div>`;
    if (!r.events.length) {
        containerEl.innerHTML = summary + '<p class="muted">Sin eventos registrados en este período.</p>';
        return;
    }
    const rows = r.events.map((ev) => {
        let label;
        if (ev.to_status === 'red') label = '🔴 Cayó';
        else if (ev.from_status === 'red') label = '🟢 Se recuperó';
        else label = `${STATUS_LABEL[ev.from_status] || ev.from_status || '—'} → ${STATUS_LABEL[ev.to_status] || ev.to_status}`;
        return `<div class="history-row"><span>${escapeHtml(label)}</span><span class="muted">${formatDate(ev.occurred_at)}</span></div>`;
    }).join('');
    containerEl.innerHTML = summary + '<div class="history-list">' + rows + '</div>';
}

// ============================================================ latencia / uptime
async function loadDeviceStats(containerEl, deviceId) {
    if (!containerEl) return;
    try {
        const r = await apiFetch(API.deviceStats + '?device_id=' + deviceId + '&days=7');
        containerEl.innerHTML = deviceStatsHtml(r);
    } catch (e) {
        containerEl.innerHTML = '<p class="muted">No se pudo cargar.</p>';
    }
}

function deviceStatsHtml(r) {
    let uptimeClass = 'up-unknown';
    let uptimeLabel = 'Sin datos suficientes todavía';
    if (r.uptime_pct !== null && r.uptime_pct !== undefined) {
        uptimeClass = r.uptime_pct >= 99 ? 'up-good' : (r.uptime_pct >= 95 ? 'up-warn' : 'up-bad');
        uptimeLabel = r.uptime_pct + '% en los últimos ' + r.days + ' días';
    }
    let html = `<div class="uptime-badge ${uptimeClass}">📈 ${escapeHtml(uptimeLabel)}</div>`;

    const samples = r.samples || [];
    const withMs = samples.filter((s) => s.avg_ms !== null && s.avg_ms !== undefined);
    if (!samples.length) {
        html += '<p class="muted" style="margin:6px 0 0;">Sin muestras todavía — se van juntando con cada ping automático.</p>';
        return html;
    }
    if (withMs.length >= 2) {
        html += latencySparklineSvg(samples);
    }
    html += latencyStripHtml(samples);
    return html;
}

/** Línea de latencia (ms) en el tiempo, uniendo solo las muestras que tienen avg_ms. */
function latencySparklineSvg(samples) {
    const W = 300, H = 46;
    const vals = samples.map((s) => s.avg_ms).filter((v) => v !== null && v !== undefined);
    const max = Math.max(...vals, 1);
    const n = samples.length;
    const stepX = n > 1 ? W / (n - 1) : W;
    const points = [];
    samples.forEach((s, i) => {
        if (s.avg_ms === null || s.avg_ms === undefined) return;
        const x = i * stepX;
        const y = H - 3 - (s.avg_ms / max) * (H - 6);
        points.push(x.toFixed(1) + ',' + y.toFixed(1));
    });
    return `<svg class="lat-sparkline" viewBox="0 0 ${W} ${H}" preserveAspectRatio="none">
        <polyline points="${points.join(' ')}" class="lat-line"></polyline>
    </svg>
    <div class="lat-sparkline-caption muted">latencia (ms) · máx ${Math.round(max)} ms</div>`;
}

/** Franja de puntitos de color por estado, una por muestra — para ver caídas de un vistazo. */
function latencyStripHtml(samples) {
    const dots = samples.map((s) => {
        const label = formatDate(s.checked_at) + ' · ' + (STATUS_LABEL[s.status] || s.status) +
            (s.avg_ms !== null && s.avg_ms !== undefined ? (' · ' + s.avg_ms + ' ms') : '');
        return `<span class="lat-strip-dot st-${s.status}" title="${escapeHtml(label)}"></span>`;
    }).join('');
    return `<div class="lat-strip">${dots}</div>`;
}

// ============================================================ traceroute
async function runTracerouteFor(device) {
    const box = $('tracerouteBox');
    if (!box) return;
    box.classList.remove('hidden');
    box.innerHTML = '<p class="muted">Verificando ruta a ' + escapeHtml(device.ip_address) + '… (puede tardar unos segundos)</p>';
    try {
        const r = await apiFetch(API.traceroute + '?ip=' + encodeURIComponent(device.ip_address));
        box.innerHTML = tracerouteResultHtml(r);
    } catch (e) {
        box.innerHTML = '<p class="muted">No se pudo verificar la ruta.</p>';
    }
}

function tracerouteResultHtml(r) {
    if (r.error) {
        return `<div class="traceroute-result tr-error">⚠ ${escapeHtml(r.error)}</div>`;
    }
    const hopsHtml = r.hops.map((h) => {
        const label = h.ip ? escapeHtml(h.ip) : '<span class="muted">sin respuesta</span>';
        return `<div class="tr-hop"><span class="tr-hop-num">${h.hop}</span><span>${label}</span></div>`;
    }).join('');

    let summary;
    if (!r.reached) {
        summary = '⚠ No se obtuvo respuesta del destino. Puede estar caído, filtrando ICMP, o la ruta no se pudo completar.';
    } else if (r.direct) {
        summary = '✅ Mismo segmento local: respondió en 1 salto (no hay routers de por medio hasta acá).';
    } else {
        const n = r.hop_count - 1;
        summary = `↪ Ruteado a través de ${n} salto${n === 1 ? '' : 's'} intermedio${n === 1 ? '' : 's'} antes de llegar. Esto NO indica switch ni puerto — solo saltos de ruteo (capa 3).`;
    }

    return `<div class="traceroute-result">
        <div class="tr-summary">${summary}</div>
        <div class="tr-hops">${hopsHtml}</div>
    </div>`;
}

// ============================================================ mantenimiento
function openMaintenanceModal(device) {
    $('maintenanceDeviceId').value = device.id;
    $('maintenanceNote').value = device.maintenance_note || '';
    $('maintenanceDuration').value = '60';
    $('btnEndMaintenance').classList.toggle('hidden', !device.maintenance_enabled);
    openModal(el.maintenanceModal);
}

async function saveMaintenance(e) {
    e.preventDefault();
    const id = $('maintenanceDeviceId').value;
    const minutes = parseInt($('maintenanceDuration').value, 10);
    let until = null;
    if (minutes > 0) {
        const d = new Date(Date.now() + minutes * 60000);
        until = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' +
            String(d.getDate()).padStart(2, '0') + ' ' + String(d.getHours()).padStart(2, '0') + ':' +
            String(d.getMinutes()).padStart(2, '0') + ':00';
    }
    try {
        await apiFetch(API.devices + '?id=' + id, 'PUT', {
            maintenance_enabled: true,
            maintenance_until: until,
            maintenance_note: $('maintenanceNote').value.trim() || null,
        });
        toast('Mantenimiento activado.');
        closeModal(el.maintenanceModal);
        await loadAll();
        const d = state.devicesById[id];
        if (d) openDeviceDetail(d, true);
    } catch (err) { toast(err.message, true); }
}

async function endMaintenance() {
    const id = $('maintenanceDeviceId').value;
    try {
        await apiFetch(API.devices + '?id=' + id, 'PUT', {
            maintenance_enabled: false,
            maintenance_until: null,
            maintenance_note: null,
        });
        toast('Mantenimiento desactivado.');
        closeModal(el.maintenanceModal);
        await loadAll();
        const d = state.devicesById[id];
        if (d) openDeviceDetail(d, true);
    } catch (err) { toast(err.message, true); }
}

function initMaintenanceModal() {
    el.maintenanceForm.addEventListener('submit', saveMaintenance);
    $('btnEndMaintenance').addEventListener('click', endMaintenance);
}

// ============================================================ dashboard
function renderStatusBars(containerId, byStatus, total) {
    const container = $(containerId);
    container.innerHTML = '';
    ['green', 'yellow', 'red', 'gray'].forEach((s) => {
        const count = byStatus[s] || 0;
        const pct = total ? Math.round((count / total) * 100) : 0;
        const row = document.createElement('div');
        row.className = 'status-bar-row';
        row.innerHTML = `<span class="status-dot st-${s}"></span>
            <span style="width:76px">${STATUS_LABEL[s]}</span>
            <span class="status-bar-track"><span class="status-bar-fill st-${s}" style="width:${pct}%"></span></span>
            <span class="status-bar-count">${count}</span>`;
        container.appendChild(row);
    });
}

function renderDashboard(s) {
    $('statTotalDevices').textContent = s.devices.total;
    $('statTotalConns').textContent = s.connections.total;
    $('statPortsUsed').textContent = s.ports.used;
    $('statPortsFree').textContent = s.ports.free;

    renderStatusBars('deviceStatusBars', s.devices.by_status, s.devices.total);
    renderStatusBars('connStatusBars', s.connections.by_status, s.connections.total);

    const typeEl = $('typeBreakdown');
    typeEl.innerHTML = '';
    DEVICE_TYPES.forEach((t) => {
        const count = s.devices.by_type[t.key] || 0;
        if (!count) return;
        const row = document.createElement('div');
        row.className = 'type-breakdown-row';
        row.innerHTML = `<span class="legend-swatch" style="background:var(${t.color})"></span><span>${t.icon} ${escapeHtml(t.label)}</span><span>${count}</span>`;
        typeEl.appendChild(row);
    });

    const items = [];
    (s.problems.devices || []).forEach((d) => {
        items.push(`<div class="problem-item" data-focus-device="${d.id}"><span class="status-dot st-${d.status}"></span> ${escapeHtml(d.name)}${d.ip_address ? ' (' + escapeHtml(d.ip_address) + ')' : ''} — ${d.status === 'red' ? 'sin respuesta' : 'advertencia'}</div>`);
    });
    (s.problems.connections || []).forEach((c) => {
        items.push(`<div class="problem-item" data-focus-conn="${c.id}"><span class="status-dot st-${c.status}"></span> ${escapeHtml(c.source_name)} → ${escapeHtml(c.dest_name)} — conexión ${c.status === 'red' ? 'caída' : 'con advertencia'}</div>`);
    });
    const probEl = $('problemsList');
    probEl.innerHTML = items.length ? items.join('') : '<p class="muted">Sin problemas detectados.</p>';
    probEl.querySelectorAll('[data-focus-device]').forEach((e) => e.addEventListener('click', () => focusDevice(e.dataset.focusDevice)));
    probEl.querySelectorAll('[data-focus-conn]').forEach((e) => e.addEventListener('click', () => {
        const c = state.connById[e.dataset.focusConn];
        if (c) openConnModal(c);
    }));

    $('lastCheckLabel').textContent = s.last_check ? ('Última verificación: ' + formatDate(s.last_check)) : 'Sin verificaciones aún';
}

// ============================================================ legend
function renderLegend() {
    // La leyenda muestra solo colores/significado de las conexiones (a pedido
    // del usuario) — los tipos de dispositivo y el estado de puertos ya se ven
    // directamente en cada tarjeta, así que no hace falta repetirlos acá.
    $('legendStatus').innerHTML =
        `<span class="legend-item"><span class="legend-dot" style="background:var(--status-green);border-color:var(--status-green)"></span>🟢 Activa</span>
         <span class="legend-item"><span class="legend-dot" style="background:var(--status-yellow);border-color:var(--status-yellow)"></span>🟡 Advertencia</span>
         <span class="legend-item"><span class="legend-dot" style="background:var(--status-red);border-color:var(--status-red)"></span>🔴 Caída</span>
         <span class="legend-item"><span class="legend-dot" style="background:var(--status-gray);border-color:var(--status-gray)"></span>⚪ Sin verificar</span>
         <span class="legend-item"><span class="legend-wifi-swatch"></span>📶 Conexión WiFi</span>`;
}

function populateTypeSelects() {
    DEVICE_TYPES.forEach((t) => {
        const o1 = document.createElement('option'); o1.value = t.key; o1.textContent = t.icon + ' ' + t.label;
        el.typeFilter.appendChild(o1);
        const o2 = document.createElement('option'); o2.value = t.key; o2.textContent = t.icon + ' ' + t.label;
        el.deviceType.appendChild(o2);
    });
    el.deviceType.value = 'pc';
}

// ============================================================ modals: generic
function openModal(m) { m.classList.remove('hidden'); }
function closeModal(m) { m.classList.add('hidden'); }

function initModalChrome() {
    document.querySelectorAll('.js-close-modal').forEach((btn) => {
        btn.addEventListener('click', () => closeModal(btn.closest('.modal-overlay')));
    });
    [el.deviceModal, el.connModal, el.discoverModal, el.settingsModal, el.maintenanceModal].forEach((m) => {
        m.addEventListener('click', (e) => { if (e.target === m) closeModal(m); });
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (!el.deviceModal.classList.contains('hidden')) closeModal(el.deviceModal);
        if (!el.connModal.classList.contains('hidden')) closeModal(el.connModal);
        if (!el.discoverModal.classList.contains('hidden')) closeModal(el.discoverModal);
        if (!el.settingsModal.classList.contains('hidden')) closeModal(el.settingsModal);
        if (!el.maintenanceModal.classList.contains('hidden')) closeModal(el.maintenanceModal);
        if (state.connectMode) exitConnectMode(true);
    });
}

// ============================================================ device modal
function openDeviceModal(device) {
    el.deviceForm.reset();
    const editing = !!device;
    el.deviceModalTitle.textContent = editing ? 'Editar dispositivo' : 'Nuevo dispositivo';
    el.btnDeleteDevice.classList.toggle('hidden', !editing);

    $('deviceId').value = editing ? device.id : '';
    $('deviceName').value = editing ? device.name : '';
    el.deviceType.value = editing ? device.type : 'pc';
    $('deviceIp').value = editing ? (device.ip_address || '') : '';
    $('deviceMac').value = editing ? (device.mac_address || '') : '';
    $('deviceWorkgroup').value = editing ? (device.workgroup || '') : '';
    $('deviceLocation').value = editing ? (device.location || '') : '';
    $('deviceModel').value = editing ? (device.model || '') : '';
    $('devicePortCount').value = (editing && device.port_count) ? device.port_count : '';
    $('deviceNotes').value = editing ? (device.notes || '') : '';
    $('devicePingEnabled').checked = editing ? !!device.ping_enabled : true;

    pendingNewPos = editing ? null : nextDropPosition();
    openModal(el.deviceModal);
}

function initDeviceModal() {
    el.deviceForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const id = $('deviceId').value;
        const payload = {
            name: $('deviceName').value.trim(),
            type: el.deviceType.value,
            ip_address: $('deviceIp').value.trim() || null,
            mac_address: $('deviceMac').value.trim() || null,
            workgroup: $('deviceWorkgroup').value.trim() || null,
            location: $('deviceLocation').value.trim() || null,
            model: $('deviceModel').value.trim() || null,
            notes: $('deviceNotes').value.trim() || null,
            port_count: $('devicePortCount').value ? parseInt($('devicePortCount').value, 10) : null,
            ping_enabled: $('devicePingEnabled').checked,
        };
        try {
            if (id) {
                await apiFetch(API.devices + '?id=' + id, 'PUT', payload);
                toast('Dispositivo actualizado.');
            } else {
                const pos = pendingNewPos || nextDropPosition();
                payload.pos_x = pos.x;
                payload.pos_y = pos.y;
                await apiFetch(API.devices, 'POST', payload);
                toast('Dispositivo creado.');
            }
            closeModal(el.deviceModal);
            await loadAll();
            await loadStats();
        } catch (err) { toast(err.message, true); }
    });

    el.btnDeleteDevice.addEventListener('click', async () => {
        const id = $('deviceId').value;
        if (!id) return;
        if (!confirm('¿Eliminar este dispositivo y todas sus conexiones asociadas? Esta acción no se puede deshacer.')) return;
        try {
            await apiFetch(API.devices + '?id=' + id, 'DELETE');
            toast('Dispositivo eliminado.');
            closeModal(el.deviceModal);
            if (String(state.selectedDeviceId) === String(id)) closeDetailPanel();
            await loadAll();
            await loadStats();
        } catch (err) { toast(err.message, true); }
    });

    el.btnAddDevice.addEventListener('click', () => openDeviceModal(null));
}

// ============================================================ connection modal
function populatePortSelect(selectEl, device, currentPortId, editingConnId) {
    selectEl.innerHTML = '';
    if (!device || !device.port_count) {
        const opt = document.createElement('option');
        opt.value = ''; opt.textContent = '— (único puerto) —';
        selectEl.appendChild(opt);
        selectEl.disabled = true;
        return;
    }
    selectEl.disabled = false;
    const optEmpty = document.createElement('option');
    optEmpty.value = ''; optEmpty.textContent = '— elegir puerto —';
    selectEl.appendChild(optEmpty);
    (device.ports || []).forEach((p) => {
        const occupied = p.connected && String(p.connection_id) !== String(editingConnId || '');
        const opt = document.createElement('option');
        opt.value = p.id;
        opt.textContent = 'Puerto ' + p.port_number + (p.label ? (' (' + p.label + ')') : '') + (occupied ? ' — ocupado' : '');
        if (occupied) opt.disabled = true;
        selectEl.appendChild(opt);
    });
    if (currentPortId) selectEl.value = String(currentPortId);
}

function openConnModal(conn, prefill) {
    el.connForm.reset();
    const editing = !!conn;
    el.connModalTitle.textContent = editing ? 'Editar conexión' : 'Nueva conexión';
    el.btnDeleteConn.classList.toggle('hidden', !editing);

    const sourceDeviceId = editing ? conn.source_device_id : prefill.source_device_id;
    const destDeviceId = editing ? conn.dest_device_id : prefill.dest_device_id;
    const sourcePortId = editing ? conn.source_port_id : prefill.source_port_id;
    const destPortId = editing ? conn.dest_port_id : prefill.dest_port_id;
    const editingId = editing ? conn.id : null;

    const sourceDevice = state.devicesById[sourceDeviceId];
    const destDevice = state.devicesById[destDeviceId];
    if (!sourceDevice || !destDevice) { toast('No se encontró alguno de los dispositivos.', true); return; }

    $('connId').value = editing ? conn.id : '';
    el.connForm.dataset.sourceDevice = sourceDeviceId;
    el.connForm.dataset.destDevice = destDeviceId;

    populatePortSelect($('connSourcePort'), sourceDevice, sourcePortId, editingId);
    populatePortSelect($('connDestPort'), destDevice, destPortId, editingId);

    $('connEndpointSummary').innerHTML =
        `<div>🔌 <b>${escapeHtml(sourceDevice.name)}</b> &nbsp;→&nbsp; <b>${escapeHtml(destDevice.name)}</b></div>`;

    // Si algún extremo es un equipo con puertos físicos pero se conectó sin
    // asignar uno (típico de WiFi: el router/switch tiene puertos, pero este
    // enlace en particular no usa ninguno), se sugiere "Inalámbrico" de entrada.
    const looksWireless = !editing && (
        (sourceDevice.port_count && !sourcePortId) || (destDevice.port_count && !destPortId)
    );

    $('connVlan').value = editing ? (conn.vlan || '') : '';
    $('connSpeed').value = editing ? (conn.speed || '') : '';
    $('connCableType').value = editing ? (conn.cable_type || '') : (looksWireless ? 'Inalámbrico' : '');
    $('connStatusMode').value = editing ? conn.status_mode : 'auto';
    $('connManualStatus').value = editing ? (conn.manual_status || 'gray') : 'gray';
    $('connNotes').value = editing ? (conn.notes || '') : '';
    toggleManualStatusVisibility();
    updateConnPortHint();

    el.connHistorySection.classList.toggle('hidden', !editing);
    if (editing) loadEntityHistory(el.connHistoryBox, 'connection', conn.id);

    openModal(el.connModal);
}

/** Avisa si la conexión no es WiFi pero le falta asignar un puerto físico en algún extremo con puertos. */
function updateConnPortHint() {
    const cableType = $('connCableType').value;
    if (cableType === 'Inalámbrico') { el.connPortHint.classList.add('hidden'); return; }
    const sourceDevice = state.devicesById[el.connForm.dataset.sourceDevice];
    const destDevice = state.devicesById[el.connForm.dataset.destDevice];
    const missing = [];
    if (sourceDevice && sourceDevice.port_count && !$('connSourcePort').value) missing.push(sourceDevice.name);
    if (destDevice && destDevice.port_count && !$('connDestPort').value) missing.push(destDevice.name);
    if (missing.length) {
        el.connPortHint.textContent = '⚠ Esta conexión no está marcada como WiFi, pero no tiene puerto asignado en: ' +
            missing.join(' y ') + '. Si sabés a qué puerto físico está enchufada, elegilo arriba.';
        el.connPortHint.classList.remove('hidden');
    } else {
        el.connPortHint.classList.add('hidden');
    }
}

function toggleManualStatusVisibility() {
    $('connManualStatusWrap').classList.toggle('hidden', $('connStatusMode').value !== 'manual');
}

function initConnModal() {
    $('connStatusMode').addEventListener('change', toggleManualStatusVisibility);
    $('connCableType').addEventListener('change', updateConnPortHint);
    $('connSourcePort').addEventListener('change', updateConnPortHint);
    $('connDestPort').addEventListener('change', updateConnPortHint);

    el.connForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const id = $('connId').value;
        const payload = {
            source_device_id: parseInt(el.connForm.dataset.sourceDevice, 10),
            dest_device_id: parseInt(el.connForm.dataset.destDevice, 10),
            source_port_id: $('connSourcePort').value ? parseInt($('connSourcePort').value, 10) : null,
            dest_port_id: $('connDestPort').value ? parseInt($('connDestPort').value, 10) : null,
            vlan: $('connVlan').value.trim() || null,
            speed: $('connSpeed').value || null,
            cable_type: $('connCableType').value || null,
            status_mode: $('connStatusMode').value,
            manual_status: $('connStatusMode').value === 'manual' ? $('connManualStatus').value : null,
            notes: $('connNotes').value.trim() || null,
        };
        try {
            if (id) {
                await apiFetch(API.connections + '?id=' + id, 'PUT', payload);
                toast('Conexión actualizada.');
            } else {
                await apiFetch(API.connections, 'POST', payload);
                toast('Conexión creada.');
            }
            closeModal(el.connModal);
            await loadAll();
            await loadStats();
        } catch (err) { toast(err.message, true); }
    });

    el.btnDeleteConn.addEventListener('click', async () => {
        const id = $('connId').value;
        if (!id) return;
        if (!confirm('¿Eliminar esta conexión?')) return;
        try {
            await apiFetch(API.connections + '?id=' + id, 'DELETE');
            toast('Conexión eliminada.');
            closeModal(el.connModal);
            await loadAll();
            await loadStats();
        } catch (err) { toast(err.message, true); }
    });
}

// ============================================================ ping polling
async function doPingSweep(manual) {
    try {
        if (manual) toast('Verificando estado de la red…');
        await apiFetch(API.ping, 'POST');
        await loadAll();
        await loadStats();
        if (manual) toast('Verificación completa.');
    } catch (e) { toast('Error al verificar: ' + e.message, true); }
}
function startPolling() {
    stopPolling();
    if (!$('autoPollToggle').checked) return;
    state.pollTimer = setInterval(() => doPingSweep(false), state.pollIntervalSec * 1000);
}
function stopPolling() {
    if (state.pollTimer) clearInterval(state.pollTimer);
    state.pollTimer = null;
}

// ============================================================ discover (ping + ARP, sin SNMP)
let lastScanResults = [];

function populateDiscoverAnchorSelect() {
    const ANCHOR_TYPES = ['router', 'ap', 'switch'];
    const candidates = state.devices
        .filter((d) => ANCHOR_TYPES.includes(d.type))
        .sort((a, b) => ANCHOR_TYPES.indexOf(a.type) - ANCHOR_TYPES.indexOf(b.type) || a.name.localeCompare(b.name));

    el.discoverAnchorDevice.innerHTML = '<option value="">— sin conexión automática —</option>' +
        candidates.map((d) => {
            const t = TYPE_MAP[d.type] || TYPE_MAP.other;
            return `<option value="${d.id}">${t.icon} ${escapeHtml(d.name)}</option>`;
        }).join('');

    // Sugerencia automática: si hay un único router (o, si no, un único AP/switch), preseleccionarlo.
    if (candidates.length) el.discoverAnchorDevice.value = String(candidates[0].id);
}

async function openDiscoverModal() {
    el.discoverResults.innerHTML = '';
    el.discoverStatus.textContent = '';
    el.discoverSelectedCount.textContent = '';
    el.btnAddDiscovered.disabled = true;
    el.discoverMarkWifi.checked = false;
    lastScanResults = [];
    populateDiscoverAnchorSelect();
    openModal(el.discoverModal);
    try {
        const r = await apiFetch(API.discover);
        el.discoverSubnet.value = r.subnet || '192.168.0.0/24';
    } catch (e) {
        el.discoverSubnet.value = '192.168.0.0/24';
    }
}

async function runScan() {
    const subnet = el.discoverSubnet.value.trim();
    if (!subnet) { toast('Ingresá una subred, por ejemplo 192.168.0.0/24', true); return; }
    el.btnRunScan.disabled = true;
    el.btnRunScan.textContent = 'Escaneando…';
    el.discoverStatus.textContent = 'Escaneando ' + subnet + '… puede tardar unos segundos.';
    el.discoverResults.innerHTML = '';
    el.btnAddDiscovered.disabled = true;
    try {
        const r = await apiFetch(API.discover, 'POST', { subnet });
        if (r.error) {
            el.discoverStatus.textContent = r.error;
        } else {
            lastScanResults = r.found || [];
            el.discoverStatus.textContent = `Encontrados ${r.found_count} de ${r.scanned} direcciones revisadas (${(r.duration_ms / 1000).toFixed(1)}s).`;
            renderDiscoverResults(lastScanResults);
        }
    } catch (e) {
        el.discoverStatus.textContent = 'Error al escanear: ' + e.message;
    } finally {
        el.btnRunScan.disabled = false;
        el.btnRunScan.textContent = 'Escanear';
    }
}

function renderDiscoverResults(found) {
    el.discoverResults.innerHTML = '';
    if (!found.length) {
        el.discoverResults.innerHTML = '<div class="discover-empty">No se encontró ningún dispositivo en esa subred.</div>';
        updateDiscoverSelectedCount();
        return;
    }
    found.forEach((f, idx) => {
        const row = document.createElement('div');
        row.className = 'discover-row' + (f.existing_device_id ? ' existing' : '');
        row.dataset.idx = idx;

        const check = document.createElement('input');
        check.type = 'checkbox';
        check.checked = !f.existing_device_id;
        check.disabled = !!f.existing_device_id;
        check.addEventListener('change', updateDiscoverSelectedCount);

        const ipEl = document.createElement('div');
        ipEl.className = 'dr-ip';
        ipEl.textContent = f.ip;

        const macEl = document.createElement('div');
        macEl.className = 'dr-mac';
        macEl.textContent = f.mac || 'MAC desconocida';

        const nameInput = document.createElement('input');
        nameInput.type = 'text';
        nameInput.className = 'dr-name';
        nameInput.value = f.existing_device_name || f.hostname || ('Dispositivo ' + f.ip);
        nameInput.disabled = !!f.existing_device_id;

        const right = document.createElement('div');
        if (f.existing_device_id) {
            const badge = document.createElement('span');
            badge.className = 'dr-badge';
            badge.textContent = 'Ya en el mapa';
            right.appendChild(badge);
        } else {
            const typeSelect = document.createElement('select');
            typeSelect.className = 'dr-type';
            DEVICE_TYPES.forEach((t) => {
                const o = document.createElement('option');
                o.value = t.key; o.textContent = t.icon + ' ' + t.label;
                typeSelect.appendChild(o);
            });
            typeSelect.value = 'pc';
            right.appendChild(typeSelect);
        }

        row.append(check, ipEl, macEl, nameInput, right);
        el.discoverResults.appendChild(row);
    });
    updateDiscoverSelectedCount();
}

function updateDiscoverSelectedCount() {
    let count = 0;
    el.discoverResults.querySelectorAll('.discover-row').forEach((row) => {
        const cb = row.querySelector('input[type="checkbox"]');
        if (cb && cb.checked && !cb.disabled) count++;
    });
    el.discoverSelectedCount.textContent = count ? `${count} seleccionado(s)` : '';
    el.btnAddDiscovered.disabled = count === 0;
}

async function addSelectedDiscovered() {
    const rows = Array.from(el.discoverResults.querySelectorAll('.discover-row'));
    const toAdd = [];
    rows.forEach((row) => {
        const cb = row.querySelector('input[type="checkbox"]');
        if (!cb || !cb.checked || cb.disabled) return;
        const f = lastScanResults[parseInt(row.dataset.idx, 10)];
        const name = row.querySelector('.dr-name').value.trim() || ('Dispositivo ' + f.ip);
        const type = row.querySelector('.dr-type').value;
        toAdd.push({ f, name, type });
    });
    if (!toAdd.length) return;

    const anchorId = el.discoverAnchorDevice.value || null;
    const markWifi = el.discoverMarkWifi.checked;

    el.btnAddDiscovered.disabled = true;
    el.btnAddDiscovered.textContent = 'Agregando…';
    let ok = 0, fail = 0, connOk = 0;
    for (const item of toAdd) {
        const pos = nextDropPosition();
        try {
            const r = await apiFetch(API.devices, 'POST', {
                name: item.name,
                type: item.type,
                ip_address: item.f.ip,
                mac_address: item.f.mac || null,
                pos_x: pos.x + Math.round((Math.random() - 0.5) * 60),
                pos_y: pos.y + Math.round((Math.random() - 0.5) * 60),
            });
            ok++;
            if (anchorId && r.device && r.device.id) {
                try {
                    await apiFetch(API.connections, 'POST', {
                        source_device_id: r.device.id,
                        dest_device_id: parseInt(anchorId, 10),
                        cable_type: markWifi ? 'Inalámbrico' : null,
                        status_mode: 'auto',
                    });
                    connOk++;
                } catch (e) { /* el dispositivo ya quedó agregado; solo falló la conexión automática */ }
            }
        } catch (e) { fail++; }
    }
    el.btnAddDiscovered.disabled = false;
    el.btnAddDiscovered.textContent = 'Agregar seleccionados';
    closeModal(el.discoverModal);
    let msg = fail ? `Se agregaron ${ok} dispositivos (${fail} con error).` : `Se agregaron ${ok} dispositivos.`;
    if (anchorId) msg += ` ${connOk} conectados automáticamente.`;
    toast(msg, fail > 0);
    await loadAll();
    await loadStats();
}

// ============================================================ configuración
async function openSettingsModal() {
    $('testTelegramResult').textContent = '';
    $('testTelegramResult').className = 'settings-test-result';
    $('testEmailResult').textContent = '';
    $('testEmailResult').className = 'settings-test-result';
    openModal(el.settingsModal);
    try {
        const r = await apiFetch(API.settings);
        const s = r.settings || {};
        $('setPingInterval').value = s.ping_interval_seconds || 30;
        $('setPingCount').value = s.ping_count || 2;
        $('setPingTimeout').value = s.ping_timeout_ms || 800;
        $('setTelegramEnabled').checked = s.notify_telegram_enabled === '1';
        $('setTelegramToken').value = s.notify_telegram_bot_token || '';
        $('setTelegramChat').value = s.notify_telegram_chat_id || '';
        $('setEmailEnabled').checked = s.notify_email_enabled === '1';
        $('setEmailTo').value = s.notify_email_to || '';
        $('setCooldown').value = s.notify_cooldown_minutes || 15;
        $('setEscalationEnabled').checked = s.notify_escalation_enabled === '1';
        $('setEscalationMinutes').value = s.notify_escalation_minutes || 30;
        $('setEscalationTelegramChat').value = s.notify_escalation_telegram_chat_id || '';
        $('setEscalationEmail').value = s.notify_escalation_email_to || '';
        $('setSamplesRetention').value = s.ping_samples_retention_hours || 72;
        $('mapBgOpacity').value = s.map_background_opacity || 35;
        $('backupResult').textContent = '';
        $('mapBgResult').textContent = '';
    } catch (e) {
        toast('No se pudo cargar la configuración: ' + e.message, true);
    }
    await refreshAuthStatus();
}

async function saveSettings() {
    const payload = {
        ping_interval_seconds: String(parseInt($('setPingInterval').value, 10) || 30),
        ping_count: String(parseInt($('setPingCount').value, 10) || 2),
        ping_timeout_ms: String(parseInt($('setPingTimeout').value, 10) || 800),
        notify_telegram_enabled: $('setTelegramEnabled').checked ? '1' : '0',
        notify_telegram_bot_token: $('setTelegramToken').value.trim(),
        notify_telegram_chat_id: $('setTelegramChat').value.trim(),
        notify_email_enabled: $('setEmailEnabled').checked ? '1' : '0',
        notify_email_to: $('setEmailTo').value.trim(),
        notify_cooldown_minutes: String(parseInt($('setCooldown').value, 10) || 0),
        notify_escalation_enabled: $('setEscalationEnabled').checked ? '1' : '0',
        notify_escalation_minutes: String(parseInt($('setEscalationMinutes').value, 10) || 30),
        notify_escalation_telegram_chat_id: $('setEscalationTelegramChat').value.trim(),
        notify_escalation_email_to: $('setEscalationEmail').value.trim(),
        ping_samples_retention_hours: String(parseInt($('setSamplesRetention').value, 10) || 72),
        map_background_opacity: String(parseInt($('mapBgOpacity').value, 10) || 35),
    };
    try {
        await apiFetch(API.settings, 'PUT', payload);
        toast('Configuración guardada.');
        closeModal(el.settingsModal);
        startPolling(); // por si cambió el intervalo, aunque el timer del navegador no lo usa directamente
    } catch (e) { toast(e.message, true); }
}

function showTestResult(elId, result) {
    const box = $(elId);
    box.textContent = result.ok ? '✅ Enviado correctamente.' : ('❌ ' + result.error);
    box.className = 'settings-test-result ' + (result.ok ? 'ok' : 'error');
}

async function testTelegram(kind) {
    const btn = kind === 'down' ? $('btnTestTelegramDown') : $('btnTestTelegram');
    btn.disabled = true;
    try {
        const r = await apiFetch(API.settings + '?action=test', 'POST', {
            kind: kind || 'up',
            telegram: { bot_token: $('setTelegramToken').value.trim(), chat_id: $('setTelegramChat').value.trim() },
        });
        showTestResult('testTelegramResult', r.results.telegram || { ok: false, error: 'Sin respuesta.' });
    } catch (e) {
        showTestResult('testTelegramResult', { ok: false, error: e.message });
    } finally { btn.disabled = false; }
}

async function testEmail() {
    const btn = $('btnTestEmail');
    btn.disabled = true;
    try {
        const r = await apiFetch(API.settings + '?action=test', 'POST', {
            kind: 'up',
            email: { to: $('setEmailTo').value.trim() },
        });
        showTestResult('testEmailResult', r.results.email || { ok: false, error: 'Sin respuesta.' });
    } catch (e) {
        showTestResult('testEmailResult', { ok: false, error: e.message });
    } finally { btn.disabled = false; }
}

// ============================================================ backup / restore
function exportBackup() {
    window.open(API.backup + '?action=export', '_blank');
}

function importBackupFile(file) {
    const resultEl = $('backupResult');
    const sure = confirm(
        'Esto va a REEMPLAZAR todos los dispositivos, conexiones e historial actuales por ' +
        'los del archivo "' + file.name + '". ¿Confirmás que querés restaurar este backup?'
    );
    if (!sure) return;

    const reader = new FileReader();
    reader.onload = async () => {
        let parsed;
        try {
            parsed = JSON.parse(reader.result);
        } catch (e) {
            resultEl.textContent = '❌ El archivo no es un JSON válido.';
            return;
        }
        resultEl.textContent = 'Restaurando…';
        try {
            const r = await apiFetch(API.backup + '?action=import', 'POST', parsed);
            resultEl.textContent = `✅ Restaurado: ${r.restored.devices} dispositivos, ${r.restored.connections} conexiones.`;
            toast('Backup restaurado.');
            await loadAll();
            await loadStats();
        } catch (e) {
            resultEl.textContent = '❌ ' + e.message;
        }
    };
    reader.onerror = () => { resultEl.textContent = '❌ No se pudo leer el archivo.'; };
    reader.readAsText(file);
}

// ============================================================ login / seguridad
async function refreshAuthStatus() {
    $('authResult').textContent = '';
    $('authCurrentPassword').value = '';
    $('authNewPassword').value = '';
    try {
        const r = await apiFetch(API.auth + '?action=status');
        $('authStatusLabel').textContent = r.enabled
            ? '🔒 El login está activado: hace falta contraseña para entrar al mapa.'
            : '🔓 El login está desactivado: cualquiera con la URL puede entrar y editar.';
        $('authCurrentRow').classList.toggle('hidden', !r.enabled);
    } catch (e) {
        $('authStatusLabel').textContent = 'No se pudo consultar el estado del login.';
    }
}

async function saveAuthPassword() {
    const btn = $('btnSetPassword');
    const resultEl = $('authResult');
    const newPassword = $('authNewPassword').value;
    if (newPassword && newPassword.length < 4 &&
        !confirm('La contraseña tiene menos de 4 caracteres y el servidor la va a rechazar. ¿Igual intentar?')) {
        return;
    }
    btn.disabled = true;
    try {
        const r = await apiFetch(API.auth + '?action=set_password', 'POST', {
            current_password: $('authCurrentPassword').value,
            new_password: newPassword,
        });
        resultEl.className = 'settings-test-result ok';
        resultEl.textContent = r.enabled ? '✅ Contraseña guardada.' : '✅ Login desactivado.';
        await refreshAuthStatus();
        await renderTopbarLogoutButton();
    } catch (e) {
        resultEl.className = 'settings-test-result error';
        resultEl.textContent = '❌ ' + e.message;
    } finally { btn.disabled = false; }
}

async function renderTopbarLogoutButton() {
    // btnLogout solo existe en el HTML si el login ya estaba activado al cargar
    // la página; si se acaba de activar/desactivar ahora, esto lo agrega/saca
    // sin necesidad de recargar toda la página.
    try {
        const r = await apiFetch(API.auth + '?action=status');
        let btn = document.getElementById('btnLogout');
        if (r.enabled && !btn) {
            btn = document.createElement('button');
            btn.id = 'btnLogout';
            btn.className = 'btn';
            btn.title = 'Cerrar sesión';
            btn.textContent = '🚪 Salir';
            btn.addEventListener('click', doLogout);
            $('btnSettings').insertAdjacentElement('afterend', btn);
        } else if (!r.enabled && btn) {
            btn.remove();
        }
    } catch (e) { /* silencioso */ }
}

async function doLogout() {
    try { await apiFetch(API.auth + '?action=logout', 'POST', {}); } catch (e) { /* igual redirige */ }
    window.location.href = 'login.php';
}

// ============================================================ fondo del mapa
function applyMapBackground(url, opacityPct) {
    if (url) {
        el.mapBackgroundImg.src = url;
        el.mapBackgroundImg.classList.remove('hidden');
    } else {
        el.mapBackgroundImg.removeAttribute('src');
        el.mapBackgroundImg.classList.add('hidden');
    }
    el.mapBackgroundImg.style.opacity = String((opacityPct || 35) / 100);
}

async function loadMapBackground() {
    try {
        const r = await apiFetch(API.settings);
        const s = r.settings || {};
        applyMapBackground(s.map_background_image || '', parseInt(s.map_background_opacity, 10) || 35);
    } catch (e) { /* silencioso: el fondo es solo estético */ }
}

async function uploadMapBackground(file) {
    const resultEl = $('mapBgResult');
    resultEl.className = 'settings-test-result';
    resultEl.textContent = 'Subiendo…';
    const form = new FormData();
    form.append('image', file);
    try {
        const res = await fetch(API.mapBackground, { method: 'POST', body: form });
        const data = await res.json().catch(() => null);
        if (!res.ok) throw new Error((data && data.error) || 'Error al subir la imagen.');
        resultEl.className = 'settings-test-result ok';
        resultEl.textContent = '✅ Fondo actualizado.';
        applyMapBackground(data.url, parseInt($('mapBgOpacity').value, 10) || 35);
    } catch (e) {
        resultEl.className = 'settings-test-result error';
        resultEl.textContent = '❌ ' + e.message;
    }
}

async function removeMapBackground() {
    const resultEl = $('mapBgResult');
    try {
        await fetch(API.mapBackground, { method: 'DELETE' });
        applyMapBackground('', 35);
        resultEl.className = 'settings-test-result ok';
        resultEl.textContent = '✅ Fondo quitado.';
    } catch (e) {
        resultEl.className = 'settings-test-result error';
        resultEl.textContent = '❌ No se pudo quitar el fondo.';
    }
}

// ============================================================ init
function cacheEls() {
    el = {
        canvas: $('canvas'), world: $('world'), linksSvg: $('linksSvg'),
        dashboard: $('dashboard'), detailPanel: $('detailPanel'), detailTitle: $('detailTitle'), detailBody: $('detailBody'),
        deviceModal: $('deviceModal'), deviceModalTitle: $('deviceModalTitle'), deviceForm: $('deviceForm'),
        deviceType: $('deviceType'), btnDeleteDevice: $('btnDeleteDevice'), btnAddDevice: $('btnAddDevice'),
        connModal: $('connModal'), connModalTitle: $('connModalTitle'), connForm: $('connForm'), btnDeleteConn: $('btnDeleteConn'),
        connHistorySection: $('connHistorySection'), connHistoryBox: $('connHistoryBox'), connPortHint: $('connPortHint'),
        typeFilter: $('typeFilter'), vlanFilter: $('vlanFilter'), searchInput: $('searchInput'),
        btnConnectMode: $('btnConnectMode'), connectBanner: $('connectBanner'),
        discoverModal: $('discoverModal'), discoverSubnet: $('discoverSubnet'), discoverStatus: $('discoverStatus'),
        discoverResults: $('discoverResults'), discoverSelectedCount: $('discoverSelectedCount'),
        btnRunScan: $('btnRunScan'), btnAddDiscovered: $('btnAddDiscovered'),
        discoverAnchorDevice: $('discoverAnchorDevice'), discoverMarkWifi: $('discoverMarkWifi'),
        settingsModal: $('settingsModal'),
        legend: $('legend'), connTooltip: $('connTooltip'),
        maintenanceModal: $('maintenanceModal'), maintenanceForm: $('maintenanceForm'),
        mapBackgroundImg: $('mapBackgroundImg'),
        toast: $('toast'),
    };
}

function init() {
    cacheEls();
    populateTypeSelects();
    renderLegend();
    initPanZoom();
    initModalChrome();
    initDeviceModal();
    initConnModal();
    initMaintenanceModal();
    applyTransform();

    el.searchInput.addEventListener('input', (e) => { state.search = e.target.value; applyFilters(); });
    el.typeFilter.addEventListener('change', (e) => { state.typeFilter = e.target.value; applyFilters(); });
    el.vlanFilter.addEventListener('change', (e) => { state.vlanFilter = e.target.value; applyFilters(); });

    el.btnConnectMode.addEventListener('click', () => {
        if (state.connectMode) exitConnectMode(true); else enterConnectMode();
    });

    $('btnPingNow').addEventListener('click', () => doPingSweep(true));
    $('autoPollToggle').addEventListener('change', startPolling);

    $('btnDiscover').addEventListener('click', openDiscoverModal);
    el.btnRunScan.addEventListener('click', runScan);
    el.btnAddDiscovered.addEventListener('click', addSelectedDiscovered);

    $('btnToggleDash').addEventListener('click', () => el.dashboard.classList.toggle('collapsed'));
    $('btnCloseDash').addEventListener('click', () => el.dashboard.classList.add('collapsed'));
    $('btnCloseDetail').addEventListener('click', closeDetailPanel);

    $('btnToggleLegend').addEventListener('click', () => el.legend.classList.toggle('collapsed'));

    $('btnSettings').addEventListener('click', openSettingsModal);
    $('btnSaveSettings').addEventListener('click', saveSettings);
    $('btnTestTelegram').addEventListener('click', () => testTelegram('up'));
    $('btnTestTelegramDown').addEventListener('click', () => testTelegram('down'));
    $('btnTestEmail').addEventListener('click', testEmail);
    $('btnBackupExport').addEventListener('click', exportBackup);
    $('backupImportFile').addEventListener('change', (e) => {
        const file = e.target.files && e.target.files[0];
        if (file) importBackupFile(file);
        e.target.value = '';
    });
    $('btnSetPassword').addEventListener('click', saveAuthPassword);
    if ($('btnLogout')) $('btnLogout').addEventListener('click', doLogout);
    $('mapBgFile').addEventListener('change', (e) => {
        const file = e.target.files && e.target.files[0];
        if (file) uploadMapBackground(file);
        e.target.value = '';
    });
    $('btnMapBgRemove').addEventListener('click', removeMapBackground);
    $('mapBgOpacity').addEventListener('input', (e) => {
        el.mapBackgroundImg.style.opacity = String((parseInt(e.target.value, 10) || 35) / 100);
    });

    loadAll();
    loadStats();
    loadMapBackground();
    startPolling();
}

document.addEventListener('DOMContentLoaded', init);
})();
