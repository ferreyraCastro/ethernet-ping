# ethernet-ping — Mapa interactivo de la red

Sistema visual para documentar, administrar y diagnosticar la infraestructura
Ethernet de la empresa: un mapa interactivo donde cada PC, switch, router,
access point, impresora, cámara IP, teléfono IP, control de acceso, servidor
o equipo de audio/video (pensado para entornos de radio y TV) aparece como
una tarjeta arrastrable, conectada a los demás por líneas que cambian de
color según el estado de la conexión (🟢 activa, 🟡 advertencia, 🔴 caída,
⚪ sin verificar). Para los switches se muestra la grilla de puertos físicos
y en qué puerto está conectado cada equipo.

Además de la carga manual, el sistema puede **descubrir equipos solos en la
red** (ping + tabla ARP), **filtrar el mapa por VLAN**, avisar por
**Telegram o correo** cuando algo se cae o se recupera, y guardar un
**historial de caídas** por dispositivo y por conexión.

Stack: **PHP + MySQL/MariaDB** (el motor de XAMPP) en el backend, y
**HTML + CSS + JavaScript sin dependencias externas** en el frontend — no
hace falta Node, npm ni ningún paso de build. Se abre directamente desde
XAMPP.

---

## 1. Instalación

### 1.1. Crear la base de datos

1. Iniciá **Apache** y **MySQL** desde el Panel de Control de XAMPP.
2. Abrí **phpMyAdmin** (`http://localhost/phpmyadmin`).
3. Si ya existía una base `ethernet_ping` de una instalación anterior y
   querés arrancar de cero: seleccionala en el panel izquierdo → pestaña
   **Operaciones** → **Eliminar la base de datos (DROP)** (o pestaña
   **Estructura** → tildar todas las tablas → **Eliminar**).
4. Pestaña **Importar** → elegí el archivo `db/schema.sql` de esta carpeta →
   **Continuar**. Esto crea la base `ethernet_ping` y todas sus tablas
   (incluyendo historial de caídas y configuración de notificaciones).
5. *(Opcional, para ver el sistema funcionando de entrada con datos de
   ejemplo)* Importá también `db/seed.sql`: carga un mapa ficticio con
   switches, PCs, cámara, control de acceso, servidor, etc., ya conectados
   entre sí. Si vas a cargar vos mismo tus equipos reales, salteá este paso.

   > Si preferís hacerlo por línea de comandos:
   > `mysql -u root ethernet_ping < db/schema.sql`
   > `mysql -u root ethernet_ping < db/seed.sql`

### 1.2. Configurar la conexión

Esta carpeta ya está pensada para vivir en `C:\xampp\htdocs\ethernet-ping`.
Abrí `config.php` y revisá los datos de acceso a MySQL (por defecto XAMPP usa
usuario `root` sin contraseña, así que en general **no hay que tocar nada**):

```php
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'ethernet_ping');
define('DB_USER', 'root');
define('DB_PASS', '');
```

### 1.3. Abrir el sistema

Con Apache y MySQL corriendo, entrá a:

```
http://localhost/ethernet-ping/
```

---

## 2. Uso del mapa

- **Mover dispositivos**: arrastrá cualquier tarjeta; la posición se guarda
  sola.
- **Desplazarse / zoom**: arrastrá el fondo para paneear, rueda del mouse
  para acercar/alejar, o usá los botones ＋ / － / ⤢ (restablecer vista)
  abajo a la derecha.
- **Agregar un dispositivo**: botón **+ Dispositivo** arriba. Si es un
  switch (o cualquier equipo con varios puertos físicos), completá
  "Cantidad de puertos" y el sistema genera automáticamente la grilla
  numerada.
- **Editar / eliminar**: ✏️ en la tarjeta, o desde el panel de detalle al
  hacer clic en el dispositivo.
- **Crear una conexión**: botón **🔗 Conectar**, hacé clic en el dispositivo
  u puerto de origen y después en el de destino. Se abre un formulario para
  cargar VLAN, velocidad, tipo de cable y el estado (automático por ping, o
  manual).
- **Ver detalle de una conexión**: clic sobre la línea, o sobre un puerto ya
  conectado.
- **Renombrar un puerto** (por ejemplo "Gi0/1" en vez de "1"): doble clic
  sobre el puerto.
- **Buscar / filtrar**: barra de búsqueda (nombre, IP, MAC), filtro por tipo
  de dispositivo y filtro por **VLAN** (se completa solo con las VLAN que
  ya cargaste en tus conexiones) — útil para, por ejemplo, ver de un
  vistazo solo la VLAN de audio/video separada del resto de la red.
- **Descubrir dispositivos** (botón **🔍 Descubrir**): escanea una subred
  (por ejemplo `192.168.0.0/24`) por ping y tabla ARP, y te muestra qué
  equipos encontró (IP, MAC, nombre si se pudo resolver). Elegís cuáles
  agregar al mapa y con qué tipo/nombre. No usa SNMP, así que no puede
  saber a qué switch o puerto está enchufado cada uno — eso se conecta a
  mano con **🔗 Conectar**, igual que el resto.
- **Panel de monitoreo** (botón **📊 Monitoreo**): totales de dispositivos y
  conexiones, puertos usados/libres, desglose por tipo y estado, y una lista
  de problemas detectados (clic en un ítem para ir directo a ese
  dispositivo o conexión).
- **Historial reciente**: tanto el panel de detalle de un dispositivo como
  el formulario de una conexión existente muestran sus últimas caídas y
  recuperaciones (últimos 30 días), con la fecha y hora de cada cambio.

## 3. Estado automático por ping

Cada dispositivo con una IP cargada y "Verificar estado automáticamente por
ping" activado se chequea con ping ICMP real. Según el resultado:

| Resultado del ping        | Color   |
|----------------------------|---------|
| 0% de pérdida               | 🟢 Verde |
| Pérdida parcial (intermitente) | 🟡 Amarillo |
| 100% de pérdida / inalcanzable | 🔴 Rojo |
| Sin IP cargada / ping deshabilitado | ⚪ Gris |

El color de cada **conexión** se calcula a partir del estado de ping del
dispositivo en sus extremos (o puede fijarse en modo **manual** desde el
formulario de la conexión, para casos reportados a mano — por ejemplo "la
cámara no tiene imagen" aunque responda al ping).

Mientras la pestaña del navegador esté abierta, el sistema vuelve a verificar
todo automáticamente cada 30 segundos (podés desactivarlo con el check
"Auto" de la barra superior, o forzar una verificación inmediata con
**↻ Verificar ahora**).

### Ping en segundo plano (sin depender del navegador abierto)

Para que el estado se siga actualizando aunque nadie tenga el mapa abierto,
programá `bin/ping_cli.php` con el **Programador de tareas de Windows**:

1. Abrí **Programador de tareas** → **Crear tarea básica…**
2. Nombre: `ethernet-ping - verificación`. Desencadenador: **Diariamente**,
   repitiendo cada 1–5 minutos (en la pestaña "Desencadenadores" de la
   tarea, editá el disparador y activá "Repetir la tarea cada" 1 minuto,
   "durante" 1 día).
3. Acción: **Iniciar un programa**.
   - Programa/script: `C:\xampp\php\php.exe`
   - Argumentos: `C:\xampp\htdocs\ethernet-ping\bin\ping_cli.php`
4. Guardar. Podés probarla con clic derecho → **Ejecutar**, y revisar que
   los dispositivos cambien de estado en el mapa.

## 4. Notificaciones (Telegram / correo) e historial de caídas

Desde el botón **⚙ Configuración** (arriba a la derecha) podés:

- Ajustar el intervalo, cantidad y timeout del ping automático.
- Habilitar avisos por **Telegram** y/o **correo** cuando un dispositivo o
  conexión pasa a 🔴 caída, y cuando se recupera.
- Definir un tiempo mínimo entre avisos repetidos de la misma entidad
  ("cooldown", para no saturarte de mensajes si algo "parpadea").
- Probar cada canal con el botón **Probar** antes de guardar, para
  confirmar que las credenciales funcionan.

### 4.1. Configurar Telegram (recomendado — no requiere tocar XAMPP)

1. En Telegram, buscá **@BotFather** y mandale `/newbot`.
2. Elegí un nombre (el que quieras) y un *username* que **termine en
   "bot"** (por ejemplo `mi_radio_alertas_bot`).
3. BotFather te va a dar un **token** (algo como
   `123456789:AAH...`) — pegalo en "Token del bot".
4. Buscá a tu bot recién creado en Telegram y mandale cualquier mensaje
   (un bot no puede escribirte primero).
5. Abrí en el navegador `https://api.telegram.org/bot<TU_TOKEN>/getUpdates`
   (reemplazando `<TU_TOKEN>` por el token real) y buscá el número dentro
   de `"chat":{"id": ...}` — ese es tu **Chat ID**. Pegalo en el campo
   correspondiente del panel.
6. Habilitá el check de Telegram, tocá **Probar** y, si llega el mensaje de
   prueba, **Guardar**.

### 4.2. Configurar correo

XAMPP para Windows no trae configurado un servidor SMTP por defecto, así
que `mail()` de PHP suele fallar salvo que edites `php.ini` (sección
`[mail function]`) para apuntar a un relay SMTP real. Por eso, para este
tipo de avisos en tiempo real, **Telegram es la opción más simple** de
dejar funcionando en un XAMPP local; el correo queda disponible para quien
sí tenga un SMTP configurado.

### 4.3. Historial de caídas

Cada vez que un dispositivo o conexión cambia de estado (por ejemplo, de
🟢 a 🔴), el sistema guarda el evento en la base — con fecha, hora y si se
llegó a avisar. Se puede consultar desde el panel de detalle de un
dispositivo o desde el formulario de una conexión existente, y sirve para
responder preguntas como "¿esta cámara se cae seguido, o fue algo
puntual de hoy?".

## 5. Estructura del proyecto

```
ethernet-ping/
├─ index.php                  Página principal (el mapa)
├─ login.php                  Pantalla de login (solo si se configuró contraseña)
├─ config.php                 Datos de conexión a MySQL
├─ db/
│  ├─ schema.sql               Esquema completo de la base de datos
│  └─ seed.sql                  Datos de ejemplo (opcional)
├─ includes/                   Lógica compartida (PDO, ping, escaneo, notificaciones,
│                              login, backup, traceroute, helpers)
├─ api/                        Endpoints JSON: devices, ports, connections, ping, stats,
│                              discover, settings, events, auth, backup, device_stats,
│                              traceroute, map_background
├─ bin/ping_cli.php            Chequeo de ping por línea de comandos (Task Scheduler)
└─ assets/
   ├─ css/style.css
   ├─ js/app.js                Todo el frontend (sin dependencias externas)
   └─ uploads/                 Imagen de fondo del mapa (se crea sola al subir una)
```

## 6. Próximos pasos posibles (no incluidos en esta versión)

- **Descubrimiento automático vía SNMP**: consultar switches/routers que
  tengan SNMP habilitado para leer su tabla de direcciones MAC por puerto
  (`dot1dTpFdbTable` / `BRIDGE-MIB`) y completar solo, o sugerir, a qué
  puerto de qué switch está conectado cada equipo — hoy esa parte se carga
  a mano (el descubrimiento por ping+ARP solo detecta *qué* equipos están
  en la red, no *dónde* están enchufados).

La base de datos y la API ya están pensadas para poder incorporar esto más
adelante sin rehacer el sistema.

## 7. Funciones agregadas después del lanzamiento

Estas funciones se sumaron después de la versión inicial. **No hace falta
ningún paso especial de migración**: `db/schema.sql` sigue siendo el único
archivo de base de datos y sigue siendo seguro reimportarlo sobre una base
ya existente (agrega las columnas/tablas que falten con `ADD COLUMN IF NOT
EXISTS` y `CREATE TABLE IF NOT EXISTS`, sin tocar ni borrar nada de lo que
ya tenías cargado).

- **🛠 Modo mantenimiento**: desde el detalle de cualquier dispositivo,
  "Activar mantenimiento" silencia sus avisos de Telegram/correo (y los de
  sus conexiones) por un tiempo elegido o hasta que lo desactives a mano.
  El mapa y el historial siguen mostrando el estado real; solo se cortan
  las notificaciones.
- **📈 Latencia y % de disponibilidad**: el detalle de cada dispositivo con
  IP muestra un gráfico de latencia (ms) de los últimos pings y el % de
  tiempo activo en los últimos 7 días, calculado del historial de caídas.
  Las muestras de latencia se guardan por un tiempo configurable (⚙
  Configuración → "Historial de latencia", 72 horas por defecto) y se podan
  solas.
- **🚨 Escalamiento de alertas**: en ⚙ Configuración se puede activar un
  segundo aviso (a otro chat de Telegram o correo) si algo sigue caído
  después de N minutos — para lo que no se puede permitir que pase
  desapercibido.
- **💾 Backup / restore**: en ⚙ Configuración → "Copia de seguridad" se
  puede descargar un archivo con todo (dispositivos, conexiones,
  configuración, historial reciente) y restaurarlo después. Restaurar
  **reemplaza** los datos actuales, por eso pide confirmación explícita.
- **🔒 Login opcional**: en ⚙ Configuración → "Seguridad · Login" se puede
  poner una contraseña para todo el sitio. Mientras no se configure
  ninguna, el sitio queda abierto igual que antes (no rompe nada de lo que
  ya tenías andando). Con una contraseña puesta, `login.php` pide iniciar
  sesión y aparece un botón "🚪 Salir" en la barra superior.
- **🖼️ Fondo del mapa**: en ⚙ Configuración → "Fondo del mapa" se puede
  subir una foto o plano del estudio como fondo del canvas (con opacidad
  ajustable), para ubicar los equipos sobre el lugar físico real además de
  cómo están conectados entre sí.
- **🔍 Buscador de dispositivos**: el campo de búsqueda de la barra
  superior ya filtra por nombre, IP o MAC (además del filtro por tipo y por
  VLAN).
