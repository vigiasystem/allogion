<?php
// ─────────────────────────────────────────────
//  calendario.php  –  Allogion Calendar
// ─────────────────────────────────────────────
error_reporting(0);
session_start();

$conn = new mysqli("localhost", "allogionsc", "allogion86CCTV@", "AllogionBD");
if ($conn->connect_error) die("Error conexión: " . $conn->connect_error);
$conn->set_charset("utf8");

// ── Helper: extract apt number from room string (e.g. "Fati.102" → "102") ──
function room_to_apt($room) {
    $p = explode('.', $room);
    return count($p) > 1 ? trim($p[1]) : trim($room);
}

// ── Helper: extract property key from room (e.g. "Fati.102" → "fati") ──
function room_to_propk($room) {
    $p = explode('.', $room);
    return strtolower(trim($p[0]));
}

// ── Access check via claves table ─────────────────────────────────────────
$acceso_ok = false;
$acceso_clave = isset($_GET['clave']) ? trim($_GET['clave']) : (isset($_SESSION['clave']) ? $_SESSION['clave'] : '');
if ($acceso_clave !== '') {
    $stmt = $conn->prepare("SELECT propiedad FROM claves WHERE clave = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("s", $acceso_clave);
        $stmt->execute();
        $stmt->store_result();
        if ($stmt->num_rows > 0) {
            $acceso_ok = true;
            $_SESSION['clave'] = $acceso_clave;
        }
        $stmt->close();
    }
}

// ── Claves JS (para mostrar en popup y en programación) ───────────────────
$claves_js_arr = array();
$cq = $conn->query("SELECT propiedad, apt, clave, descripcion FROM claves ORDER BY propiedad, apt");
if ($cq) while ($row = $cq->fetch_assoc()) {
    $pk = strtolower(trim($row['propiedad']));
    $ak = strtolower(trim($row['apt']));
    $claves_js_arr[$pk.'|'.$ak] = array(
        'clave' => $row['clave'],
        'desc'  => $row['descripcion'] ?? '',
    );
}

// ── Date range: today ± days ──────────────────────────────────────────────
$today     = date('Y-m-d');
$dias_antes = isset($_GET['antes']) ? max(0, (int)$_GET['antes']) : 3;
$dias_desp  = isset($_GET['desp'])  ? max(1, (int)$_GET['desp'])  : 14;
$fecha_ini  = date('Y-m-d', strtotime("-{$dias_antes} days"));
$fecha_fin  = date('Y-m-d', strtotime("+{$dias_desp} days"));

// ── Fetch reservations ────────────────────────────────────────────────────
$reservas = [];
$sql = "SELECT codigo_reserva, nombres, apellidos, propiedad, room,
               check_in, check_out, plataforma, costo, valor_pagado,
               confirmado, tagColor, status
        FROM tra
        WHERE status='CONFIRMED'
          AND check_out >= ? AND check_in <= ?
        ORDER BY propiedad, room, check_in";
$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param("ss", $fecha_ini, $fecha_fin);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $reservas[] = $row;
    }
    $stmt->close();
}

// ── Build structure: properties → rooms ───────────────────────────────────
$propiedades = []; // ['PropName' => ['RoomCode' => [...reservas]]]
foreach ($reservas as $r) {
    $prop = $r['propiedad'];
    $room = $r['room'];
    if (!isset($propiedades[$prop])) $propiedades[$prop] = [];
    if (!isset($propiedades[$prop][$room])) $propiedades[$prop][$room] = [];
    $propiedades[$prop][$room][] = $r;
}
ksort($propiedades);
foreach ($propiedades as $p => &$rooms) ksort($rooms);
unset($rooms);

// ── Build full date array for columns ─────────────────────────────────────
$fechas = [];
$d = $fecha_ini;
while ($d <= $fecha_fin) {
    $fechas[] = $d;
    $d = date('Y-m-d', strtotime($d . ' +1 day'));
}

// ── Today's activity for popup cards ─────────────────────────────────────
$hoy_desocupan = [];
$hoy_ocupan    = [];
$amanecen      = [];
$quedan        = [];

foreach ($reservas as $r) {
    $pk = room_to_propk($r['room']);
    $ak = strtolower(room_to_apt($r['room']));
    $r['pk'] = $pk;
    $r['ak'] = $ak;
    if ($r['check_out'] === $today) $hoy_desocupan[] = $r;
    if ($r['check_in']  === $today) $hoy_ocupan[]    = $r;
    if ($r['check_in'] < $today && $r['check_out'] > $today) $amanecen[] = $r;
    if ($r['check_out'] > $today) $quedan[] = $r;
}

$mes_nombres = ['','Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];
$dia_nombres = ['Dom','Lun','Mar','Mié','Jue','Vie','Sáb'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Allogion – Calendario</title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
    background: #0f172a;
    color: #e2e8f0;
    font-family: 'Segoe UI', system-ui, sans-serif;
    font-size: 13px;
    min-height: 100vh;
}
h1 {
    color: #4ade80;
    font-size: 20px;
    padding: 16px 20px 8px;
    letter-spacing: 1px;
}
.subtitulo {
    color: #64748b;
    font-size: 11px;
    padding: 0 20px 12px;
}
/* ── Calendar wrapper ── */
.cal-wrap {
    overflow-x: auto;
    padding: 0 12px 40px;
}
table.cal {
    border-collapse: collapse;
    min-width: 100%;
    font-size: 12px;
}
table.cal th, table.cal td {
    border: 1px solid #1e293b;
    padding: 4px 6px;
    white-space: nowrap;
    vertical-align: middle;
}
/* Header rows */
table.cal .hdr-prop {
    background: #1e3a5f;
    color: #93c5fd;
    font-weight: 700;
    font-size: 12px;
    text-align: left;
}
table.cal .hdr-date {
    background: #0f172a;
    color: #64748b;
    text-align: center;
    min-width: 60px;
    font-size: 10px;
}
table.cal .hdr-date.today {
    background: #14532d;
    color: #4ade80;
    font-weight: 700;
}
/* Room label */
td.room-label {
    background: #1e293b;
    color: #94a3b8;
    font-weight: 600;
    min-width: 120px;
    max-width: 140px;
    cursor: pointer;
    user-select: none;
    transition: background 0.15s;
}
td.room-label:hover {
    background: #263548;
    color: #e2e8f0;
}
td.room-label .room-icon {
    opacity: 0.5;
    font-size: 10px;
    margin-left: 4px;
}
/* Day cells */
td.day-cell {
    min-width: 60px;
    max-width: 80px;
    height: 32px;
    vertical-align: middle;
    padding: 2px 4px;
}
td.day-cell.today-col {
    background: rgba(74,222,128,0.05);
}
/* Reservation block */
.res-block {
    background: #2563eb;
    color: #fff;
    border-radius: 4px;
    padding: 2px 5px;
    font-size: 10px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 100%;
    display: block;
    cursor: default;
    border-left: 3px solid #60a5fa;
}
.res-block.airbnb   { background: #be123c; border-left-color: #fb7185; }
.res-block.booking  { background: #0369a1; border-left-color: #38bdf8; }
.res-block.directo  { background: #065f46; border-left-color: #4ade80; }
.res-block.check-in  { border-left-color: #4ade80; }
.res-block.check-out { opacity: 0.6; }
/* Quick-action bar */
.action-bar {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    padding: 10px 16px 14px;
    align-items: center;
}
.btn-card {
    background: #1e293b;
    border: 1px solid #334155;
    color: #cbd5e1;
    padding: 7px 14px;
    border-radius: 8px;
    cursor: pointer;
    font-size: 12px;
    transition: background 0.15s, border-color 0.15s;
}
.btn-card:hover { background: #263548; border-color: #4ade80; color: #4ade80; }
.badge {
    display: inline-block;
    background: #4ade80;
    color: #0f172a;
    border-radius: 10px;
    font-size: 10px;
    font-weight: 700;
    padding: 1px 6px;
    margin-left: 5px;
}
/* ── Popup overlay ── */
.popup-ov {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,.75);
    z-index: 10000;
    align-items: flex-start;
    justify-content: center;
    padding-top: 60px;
    overflow-y: auto;
}
.popup-box {
    background: #1e293b;
    border: 1px solid #334155;
    border-radius: 14px;
    padding: 22px 24px;
    min-width: 340px;
    max-width: 700px;
    width: 95%;
    box-shadow: 0 20px 60px rgba(0,0,0,.9);
    position: relative;
    margin-bottom: 40px;
}
.popup-box h2 {
    color: #4ade80;
    font-size: 15px;
    margin-bottom: 14px;
    letter-spacing: 0.5px;
}
.popup-close {
    position: absolute;
    top: 10px; right: 14px;
    background: none;
    border: none;
    color: #64748b;
    font-size: 20px;
    cursor: pointer;
    line-height: 1;
}
.popup-close:hover { color: #e2e8f0; }
.popup-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
    margin-top: 6px;
}
.popup-table th {
    background: #0f172a;
    color: #64748b;
    padding: 6px 8px;
    text-align: left;
    font-size: 10px;
    text-transform: uppercase;
    border-bottom: 1px solid #1e293b;
}
.popup-table td {
    padding: 7px 8px;
    border-bottom: 1px solid #1a2535;
    vertical-align: middle;
    color: #cbd5e1;
}
.popup-table tr:last-child td { border-bottom: none; }
.popup-table tr:hover td { background: rgba(255,255,255,.03); }
/* ── CLAVE MODAL ── */
#clave-ov {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,.7);
    z-index: 10002;
    align-items: center;
    justify-content: center;
}
#clave-box {
    background: #1e293b;
    border: 1px solid #4ade80;
    border-radius: 13px;
    padding: 20px 22px;
    min-width: 260px;
    max-width: 340px;
    box-shadow: 0 12px 40px rgba(0,0,0,.8);
    position: relative;
}
/* ── Clave value cells in popup tables ── */
.clave-val { font-weight: 900; color: #fbbf24; letter-spacing: 2px; }
.clave-na  { color: #475569; }
</style>
</head>
<body>

<h1>📅 Calendario de Reservas</h1>
<div class="subtitulo">
    <?= htmlspecialchars($today) ?> &nbsp;·&nbsp;
    Mostrando <?= $dias_antes ?> días atrás y <?= $dias_desp ?> días adelante
</div>

<!-- ── Action bar ──────────────────────────────────────────────────────── -->
<div class="action-bar">
    <button class="btn-card" onclick="abrirCard('desocupan')">
        🚪 HOY DESOCUPAN <span class="badge"><?= count($hoy_desocupan) ?></span>
    </button>
    <button class="btn-card" onclick="abrirCard('ocupan')">
        🏨 HOY OCUPAN <span class="badge"><?= count($hoy_ocupan) ?></span>
    </button>
    <button class="btn-card" onclick="abrirCard('amanecen')">
        🌙 AMANECEN <span class="badge"><?= count($amanecen) ?></span>
    </button>
    <button class="btn-card" onclick="abrirCard('quedan')">
        📋 QUEDAN <span class="badge"><?= count($quedan) ?></span>
    </button>
</div>

<!-- ── Calendar table ─────────────────────────────────────────────────── -->
<div class="cal-wrap">
<table class="cal">
    <!-- Date header row -->
    <thead>
        <tr>
            <th style="background:#0f172a;min-width:120px;"></th>
            <?php foreach ($fechas as $f): ?>
            <?php
                $ts   = strtotime($f);
                $dom  = (int)date('j',$ts);
                $mon  = (int)date('n',$ts);
                $dow  = (int)date('w',$ts);
                $isT  = ($f === $today);
            ?>
            <th class="hdr-date<?= $isT?' today':'' ?>">
                <?= $dia_nombres[$dow] ?><br>
                <strong><?= $dom ?></strong>
                <?php if ($dom===1||$isT): ?>
                <br><span style="font-size:9px;opacity:.7"><?= $mes_nombres[$mon] ?></span>
                <?php endif; ?>
            </th>
            <?php endforeach; ?>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($propiedades as $propNombre => $rooms): ?>
        <!-- Property header row -->
        <tr>
            <td class="hdr-prop" colspan="<?= count($fechas)+1 ?>">
                🏠 <?= htmlspecialchars($propNombre) ?>
            </td>
        </tr>
        <?php foreach ($rooms as $roomCode => $roomReservas): ?>
        <?php
            $apt_k   = strtolower(room_to_apt($roomCode));
            $prop_k  = strtolower(room_to_propk($roomCode));
            // Display name: just the part after the dot, or full if no dot
            $parts   = explode('.', $roomCode);
            $roomDisp = count($parts)>1 ? trim($parts[1]) : $roomCode;
        ?>
        <tr>
            <td class="room-label"
                onclick="mostrarClave(<?= json_encode($prop_k,JSON_UNESCAPED_UNICODE) ?>, <?= json_encode($propNombre,JSON_UNESCAPED_UNICODE) ?>, <?= json_encode($apt_k,JSON_UNESCAPED_UNICODE) ?>, <?= json_encode($roomDisp,JSON_UNESCAPED_UNICODE) ?>)"
                title="Ver clave de acceso">
                <?= htmlspecialchars($roomDisp) ?>
                <span class="room-icon">🔑</span>
            </td>
            <?php foreach ($fechas as $f): ?>
            <td class="day-cell<?= ($f===$today)?' today-col':'' ?>">
                <?php
                foreach ($roomReservas as $rv) {
                    if ($rv['check_in'] <= $f && $rv['check_out'] > $f) {
                        $plat = strtolower($rv['plataforma'] ?? '');
                        $cls  = '';
                        if (strpos($plat,'airbnb')!==false)  $cls = 'airbnb';
                        elseif (strpos($plat,'booking')!==false) $cls = 'booking';
                        elseif (strpos($plat,'direct')!==false||$plat===''||$plat==='directo') $cls = 'directo';
                        if ($rv['check_in']===$f)  $cls .= ' check-in';
                        if ($rv['check_out']===$f) $cls .= ' check-out';
                        $nombre = $rv['nombres'].' '.$rv['apellidos'];
                        echo '<span class="res-block '.htmlspecialchars(trim($cls)).'" title="'.htmlspecialchars($nombre).'">'.htmlspecialchars(mb_substr($nombre,0,15)).'</span>';
                    }
                }
                ?>
            </td>
            <?php endforeach; ?>
        </tr>
        <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<!-- ── POPUP CARDS ────────────────────────────────────────────────────── -->
<div id="popup-ov" class="popup-ov" onclick="if(event.target===this)cerrarCard()">
    <div class="popup-box">
        <button class="popup-close" onclick="cerrarCard()">✕</button>
        <h2 id="popup-title"></h2>
        <div id="popup-content"></div>
    </div>
</div>

<!-- ── CLAVE MODAL ────────────────────────────────────────────────────── -->
<div id="clave-ov" onclick="if(event.target===this)cerrarClave()">
    <div id="clave-box">
        <button onclick="cerrarClave()" style="position:absolute;top:8px;right:12px;background:none;border:none;color:#64748b;font-size:18px;cursor:pointer;">✕</button>
        <div id="clave-content"></div>
    </div>
</div>

<script>
// ── Data from PHP ─────────────────────────────────────────────────────────
var CLAVES = <?= json_encode($claves_js_arr, JSON_UNESCAPED_UNICODE) ?>;

var HOY_DESOCUPAN = <?= json_encode($hoy_desocupan, JSON_UNESCAPED_UNICODE) ?>;
var HOY_OCUPAN    = <?= json_encode($hoy_ocupan,    JSON_UNESCAPED_UNICODE) ?>;
var AMANECEN      = <?= json_encode($amanecen,      JSON_UNESCAPED_UNICODE) ?>;
var QUEDAN        = <?= json_encode($quedan,         JSON_UNESCAPED_UNICODE) ?>;

// ── HTML escape helper ────────────────────────────────────────────────────
function x(s) {
    if (s == null) return '';
    return String(s)
        .replace(/&/g,'&amp;')
        .replace(/</g,'&lt;')
        .replace(/>/g,'&gt;')
        .replace(/"/g,'&quot;');
}

// ── Clave lookup ──────────────────────────────────────────────────────────
function getClave(propK, aptK) {
    var k1 = propK+'|'+aptK;
    if (CLAVES[k1]) return CLAVES[k1];
    // fallback: try matching just apt digits
    var keys = Object.keys(CLAVES);
    for (var i=0; i<keys.length; i++) {
        if (keys[i].indexOf(propK)===0 && keys[i].endsWith('|'+aptK))
            return CLAVES[keys[i]];
    }
    return null;
}

// ── Clave modal ───────────────────────────────────────────────────────────
function mostrarClave(propK, propNombre, aptK, roomNombre) {
    var calle = getClave(propK, '0');
    var apt   = getClave(propK, aptK);
    var html  = '<div style="font-size:11px;color:#64748b;margin-bottom:4px;">'+x(propNombre)+'</div>';
    html += '<div style="font-size:15px;font-weight:900;color:#4ade80;margin-bottom:14px;">'+x(roomNombre)+'</div>';
    html += '<div style="margin-bottom:10px;">';
    html += '<div style="font-size:10px;color:#64748b;text-transform:uppercase;margin-bottom:3px;">🚪 Clave puerta calle</div>';
    html += calle
        ? '<div style="font-size:28px;font-weight:900;color:#fff;letter-spacing:4px;">'+x(calle.clave)+'</div>'
          + (calle.desc ? '<div style="font-size:10px;color:#94a3b8;margin-top:2px;">'+x(calle.desc)+'</div>' : '')
        : '<div style="font-size:12px;color:#475569;">No disponible</div>';
    html += '</div><hr style="border:none;border-top:1px solid #334155;margin:10px 0;">';
    html += '<div style="margin-bottom:4px;">';
    html += '<div style="font-size:10px;color:#64748b;text-transform:uppercase;margin-bottom:3px;">🔑 Clave habitación</div>';
    html += apt
        ? '<div style="font-size:28px;font-weight:900;color:#fbbf24;letter-spacing:4px;">'+x(apt.clave)+'</div>'
          + (apt.desc ? '<div style="font-size:10px;color:#94a3b8;margin-top:2px;">'+x(apt.desc)+'</div>' : '')
        : '<div style="font-size:12px;color:#475569;">No disponible</div>';
    html += '</div>';
    document.getElementById('clave-content').innerHTML = html;
    var ov = document.getElementById('clave-ov');
    ov.style.display = 'flex';
}
function cerrarClave() {
    document.getElementById('clave-ov').style.display = 'none';
}

// ── Popup card builder – HOY DESOCUPAN / HOY OCUPAN ──────────────────────
function buildCard(rows, titulo) {
    var html = '<table class="popup-table">';
    html += '<thead><tr>'
          + '<th>Habitación</th>'
          + '<th>Huésped</th>'
          + '<th>Check-in</th>'
          + '<th>Check-out</th>'
          + '<th>Plataforma</th>'
          + '<th>Clave</th>'
          + '</tr></thead><tbody>';
    if (!rows || rows.length === 0) {
        html += '<tr><td colspan="6" style="color:#64748b;text-align:center;padding:14px;">Sin registros</td></tr>';
    } else {
        for (var i=0; i<rows.length; i++) {
            var r  = rows[i];
            var cl = getClave(r.pk, r.ak);
            var claveHtml = cl
                ? '<td class="clave-val">'+x(cl.clave)+'</td>'
                : '<td class="clave-na">—</td>';
            html += '<tr>'
                  + '<td style="color:#4ade80;font-weight:700;">'+x(r.room)+'</td>'
                  + '<td>'+x(r.nombres)+' '+x(r.apellidos)+'</td>'
                  + '<td>'+x(r.check_in)+'</td>'
                  + '<td>'+x(r.check_out)+'</td>'
                  + '<td>'+x(r.plataforma)+'</td>'
                  + claveHtml
                  + '</tr>';
        }
    }
    html += '</tbody></table>';
    return html;
}

// ── Popup card builder – AMANECEN / QUEDAN ───────────────────────────────
function buildCardSimple(rows, titulo) {
    var html = '<table class="popup-table">';
    html += '<thead><tr>'
          + '<th>Habitación</th>'
          + '<th>Huésped</th>'
          + '<th>Check-out</th>'
          + '<th>Plataforma</th>'
          + '<th>Clave</th>'
          + '</tr></thead><tbody>';
    if (!rows || rows.length === 0) {
        html += '<tr><td colspan="5" style="color:#64748b;text-align:center;padding:14px;">Sin registros</td></tr>';
    } else {
        for (var i=0; i<rows.length; i++) {
            var r  = rows[i];
            var cl = getClave(r.pk, r.ak);
            var claveHtml = cl
                ? '<td class="clave-val">'+x(cl.clave)+'</td>'
                : '<td class="clave-na">—</td>';
            html += '<tr>'
                  + '<td style="color:#4ade80;font-weight:700;">'+x(r.room)+'</td>'
                  + '<td>'+x(r.nombres)+' '+x(r.apellidos)+'</td>'
                  + '<td>'+x(r.check_out)+'</td>'
                  + '<td>'+x(r.plataforma)+'</td>'
                  + claveHtml
                  + '</tr>';
        }
    }
    html += '</tbody></table>';
    return html;
}

// ── Popup open / close ────────────────────────────────────────────────────
function abrirCard(tipo) {
    var titulo, html;
    if (tipo === 'desocupan') {
        titulo = '🚪 HOY DESOCUPAN';
        html   = buildCard(HOY_DESOCUPAN, titulo);
    } else if (tipo === 'ocupan') {
        titulo = '🏨 HOY OCUPAN';
        html   = buildCard(HOY_OCUPAN, titulo);
    } else if (tipo === 'amanecen') {
        titulo = '🌙 AMANECEN (en casa esta noche)';
        html   = buildCardSimple(AMANECEN, titulo);
    } else {
        titulo = '📋 QUEDAN (checkout pendiente)';
        html   = buildCardSimple(QUEDAN, titulo);
    }
    document.getElementById('popup-title').textContent   = titulo;
    document.getElementById('popup-content').innerHTML   = html;
    var ov = document.getElementById('popup-ov');
    ov.style.display = 'flex';
}
function cerrarCard() {
    document.getElementById('popup-ov').style.display = 'none';
}

// ── Keyboard close ────────────────────────────────────────────────────────
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        cerrarCard();
        cerrarClave();
    }
});
</script>
</body>
</html>
