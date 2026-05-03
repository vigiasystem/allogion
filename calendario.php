<?php
session_start();
date_default_timezone_set('America/Bogota');

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// ── DB connection ─────────────────────────────────────────────────────────────
$conn = new mysqli("localhost", "allogionsc", "allogion86CCTV@", "AllogionBD");
if ($conn->connect_error) {
    die("Error de conexión: " . htmlspecialchars($conn->connect_error));
}
$conn->set_charset("utf8");

// ── Month / year from URL ──────────────────────────────────────────────────────
$hoy   = new DateTime('now');
$anio  = (int)($_GET['anio']  ?? $hoy->format('Y'));
$mes   = (int)($_GET['mes']   ?? $hoy->format('n'));
if ($mes < 1)  { $mes = 12; $anio--; }
if ($mes > 12) { $mes = 1;  $anio++; }

$primerDia  = new DateTime("$anio-$mes-01");
$ultimoDia  = (int)$primerDia->format('t');
$meses = ['','Enero','Febrero','Marzo','Abril','Mayo','Junio',
          'Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
$mesNombre = $meses[$mes] . ' ' . $anio;

$mesPrevN   = $mes - 1; $anioPrevN = $anio;
if ($mesPrevN < 1)  { $mesPrevN = 12; $anioPrevN--; }
$mesSigN    = $mes + 1; $anioSigN  = $anio;
if ($mesSigN > 12) { $mesSigN = 1;  $anioSigN++; }

// ── Colombia holidays (fixed + moveable) ──────────────────────────────────────
function colombiaHolidays(int $y): array {
    // Easter Sunday (Gregorian algorithm)
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100;
    $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3); $h = (19*$a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2*$e + 2*$i - $h - $k) % 7;
    $m = intdiv($a + 11*$h + 22*$l, 451);
    $mm = intdiv($h + $l - 7*$m + 114, 31);
    $dd = (($h + $l - 7*$m + 114) % 31) + 1;
    $easter = new DateTime("$y-$mm-$dd");

    // Emiliani Law: if holiday not on Mon, move to next Mon
    $nextMon = function(DateTime $d): DateTime {
        $w = (int)$d->format('N'); // 1=Mon…7=Sun
        if ($w !== 1) $d->modify('+' . ((8 - $w) % 7) . ' days');
        return $d;
    };

    $fixed = [
        "$y-01-01", // Año Nuevo
        "$y-05-01", // Día del Trabajo
        "$y-07-20", // Independencia
        "$y-08-07", // Batalla de Boyacá
        "$y-12-08", // Inmaculada Concepción
        "$y-12-25", // Navidad
    ];

    // Moveable to next Monday
    $moveableDates = [
        (clone $nextMon(new DateTime("$y-01-06")))->format('Y-m-d'), // Reyes
        (clone $nextMon(new DateTime("$y-03-19")))->format('Y-m-d'), // San José
        (clone $nextMon(new DateTime("$y-06-29")))->format('Y-m-d'), // San Pedro/Pablo
        (clone $nextMon(new DateTime("$y-08-15")))->format('Y-m-d'), // Asunción
        (clone $nextMon(new DateTime("$y-10-12")))->format('Y-m-d'), // Raza
        (clone $nextMon(new DateTime("$y-11-01")))->format('Y-m-d'), // Santos
        (clone $nextMon(new DateTime("$y-11-11")))->format('Y-m-d'), // Independencia Cartagena
    ];

    // Easter-relative
    $jueves = (clone $easter)->modify('-3 days');
    $viernes = (clone $easter)->modify('-2 days');
    $ascension = (clone $nextMon((clone $easter)->modify('+39 days')));
    $corpusChristi = (clone $nextMon((clone $easter)->modify('+60 days')));
    $sagradoCorazon = (clone $nextMon((clone $easter)->modify('+68 days')));

    $easterRel = [
        $jueves->format('Y-m-d'),
        $viernes->format('Y-m-d'),
        $ascension->format('Y-m-d'),
        $corpusChristi->format('Y-m-d'),
        $sagradoCorazon->format('Y-m-d'),
    ];

    return array_unique(array_merge($fixed, $moveableDates, $easterRel));
}

$holidays = array_flip(colombiaHolidays($anio));
// also include next year's if December to cover edge (not needed here, just current year)

// ── Property filter ────────────────────────────────────────────────────────────
$propiedadFiltro = $_GET['propiedad'] ?? '';

// Build property list for dropdown
$propiedades = [];
$rProp = $conn->query("SELECT DISTINCT propiedad FROM habitaciones ORDER BY propiedad");
while ($row = $rProp->fetch_assoc()) {
    $propiedades[] = $row['propiedad'];
}

// ── Load reservations for this month ──────────────────────────────────────────
// Ignore outoforder / bloqueo / mantenimiento
$fechaInicio = sprintf('%04d-%02d-01', $anio, $mes);
$fechaFin    = sprintf('%04d-%02d-%02d', $anio, $mes, $ultimoDia);

$filtroWhere = "";
$bindParams = [$fechaInicio, $fechaFin,
               $fechaInicio, $fechaFin,
               $fechaInicio, $fechaFin];
$bindTypes  = "ssssss";
if ($propiedadFiltro !== '') {
    $filtroWhere = " AND h.propiedad = ?";
    $bindParams[] = $propiedadFiltro;
    $bindTypes   .= "s";
}

$sql = "
    SELECT r.codigo, r.nombre, r.checkin, r.checkout, r.noches,
           r.personas, r.total, r.pagado, r.metodo_pago, r.estado,
           r.plataforma, r.habitacion_id,
           h.nombre AS habitacion, h.propiedad
    FROM reservas r
    JOIN habitaciones h ON h.id = r.habitacion_id
    WHERE r.estado NOT IN ('outoforder','bloqueo','mantenimiento')
      AND (
            (r.checkin  BETWEEN ? AND ?)
         OR (r.checkout BETWEEN ? AND ?)
         OR (r.checkin < ? AND r.checkout > ?)
      )
      $filtroWhere
    ORDER BY h.propiedad, h.nombre, r.checkin
";

$stmt = $conn->prepare($sql);
$stmt->bind_param($bindTypes, ...$bindParams);
$stmt->execute();
$result = $stmt->get_result();

$reservas = [];
while ($row = $result->fetch_assoc()) {
    $reservas[] = $row;
}
$stmt->close();

// ── Build room list (for calendar rows) ───────────────────────────────────────
$sqlHab = "SELECT h.id, h.nombre AS habitacion, h.propiedad
           FROM habitaciones h";
if ($propiedadFiltro !== '') {
    $sqlHab .= " WHERE h.propiedad = ?";
    $stmtH = $conn->prepare($sqlHab);
    $stmtH->bind_param("s", $propiedadFiltro);
} else {
    $stmtH = $conn->prepare($sqlHab);
}
$stmtH->execute();
$resH = $stmtH->get_result();

$habitaciones  = [];  // id => [nombre, propiedad]
$propiedadHabs = [];  // propiedad => [hab_id, ...]
while ($h = $resH->fetch_assoc()) {
    $habitaciones[$h['id']] = ['nombre' => $h['habitacion'], 'propiedad' => $h['propiedad']];
    $propiedadHabs[$h['propiedad']][] = $h['id'];
}
$stmtH->close();

// ── Index reservations by habitacion_id and day ────────────────────────────────
// For each room, collect reservation spans (as [startCol, endCol, data])
// startCol and endCol are 1-based day numbers within the month (clamped)
$reservasPorHab = [];  // hab_id => [ [col1, col2, data], ... ]
$reservasPorDia = [];  // day => [ci=>n, co=>n, list=>[]]  for stats
for ($d = 1; $d <= $ultimoDia; $d++) {
    $reservasPorDia[$d] = ['ci' => 0, 'co' => 0, 'ocupadas' => [], 'list' => []];
}

// Stats totals
$totalReservas = 0;
$totalNoches   = 0;
$totalIngresos = 0.0;
$totalPendiente= 0.0;

foreach ($reservas as $r) {
    $ci = new DateTime($r['checkin']);
    $co = new DateTime($r['checkout']);

    // Stats
    $totalReservas++;
    $totalNoches   += (int)$r['noches'];
    $totalIngresos += (float)$r['total'];
    $totalPendiente+= max(0, (float)$r['total'] - (float)$r['pagado']);

    // Column range within the month (1-based)
    $colStart = max(1, (int)$ci->format('j') ); // day of month
    $colEnd   = min($ultimoDia, (int)(clone $co)->modify('-1 day')->format('j'));

    // If checkin is in a previous month, colStart = 1 and mark as "from previous month"
    $fromPrevMonth = ($ci->format('Y-m') < "$anio-" . sprintf('%02d', $mes));

    // If checkout is beyond this month
    if ($co->format('Y-m') > "$anio-" . sprintf('%02d', $mes)) {
        $colEnd = $ultimoDia;
    }

    if ($colEnd < $colStart) continue; // sanity

    $habId = $r['habitacion_id'];
    $reservasPorHab[$habId][] = [
        'col1'          => $colStart,
        'col2'          => $colEnd,
        'fromPrevMonth' => $fromPrevMonth,
        'data'          => $r,
    ];

    // CI / CO per day
    $ciDay = (int)$ci->format('j');
    $coDay = (int)$co->format('j');
    if ($ci->format('Y-m') === "$anio-" . sprintf('%02d', $mes) && $ciDay >= 1 && $ciDay <= $ultimoDia) {
        $reservasPorDia[$ciDay]['ci']++;
    }
    if ($co->format('Y-m') === "$anio-" . sprintf('%02d', $mes) && $coDay >= 1 && $coDay <= $ultimoDia) {
        $reservasPorDia[$coDay]['co']++;
    }
    // occupied rooms per day (for day panel)
    for ($d = $colStart; $d <= $colEnd; $d++) {
        if (!in_array($habId, $reservasPorDia[$d]['ocupadas'])) {
            $reservasPorDia[$d]['ocupadas'][] = $habId;
        }
    }
}

$totalHabitaciones = count($habitaciones);

$conn->close();

// ── Helper: JSON for day panel ─────────────────────────────────────────────────
$diasInfo = [];
for ($d = 1; $d <= $ultimoDia; $d++) {
    $diasInfo[$d] = [
        'ci'         => $reservasPorDia[$d]['ci'],
        'co'         => $reservasPorDia[$d]['co'],
        'ocupadas'   => count($reservasPorDia[$d]['ocupadas']),
        'total'      => $totalHabitaciones,
        'disponibles'=> $totalHabitaciones - count($reservasPorDia[$d]['ocupadas']),
    ];
}
$diasInfoJson = json_encode($diasInfo, JSON_UNESCAPED_UNICODE);

// ── Build nav URLs ─────────────────────────────────────────────────────────────
function navUrl(int $m, int $y, string $prop = ''): string {
    $q = http_build_query(array_filter(['mes' => $m, 'anio' => $y, 'propiedad' => $prop]));
    return '?' . $q;
}
$urlPrev  = navUrl($mesPrevN, $anioPrevN, $propiedadFiltro);
$urlSig   = navUrl($mesSigN,  $anioSigN,  $propiedadFiltro);
$urlHoy   = navUrl((int)$hoy->format('n'), (int)$hoy->format('Y'), $propiedadFiltro);

?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Calendario · <?= htmlspecialchars($mesNombre) ?></title>
<style>
/* ── Reset / base ─────────────────────────────────────── */
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',Arial,sans-serif;background:#f0f2f5;color:#222;font-size:13px}
a{color:inherit;text-decoration:none}

/* ── Top bar ──────────────────────────────────────────── */
.topbar{display:flex;align-items:center;gap:10px;padding:8px 14px;
        background:#1a2233;color:#fff;flex-wrap:wrap;position:sticky;top:0;z-index:100}
.topbar h1{font-size:16px;font-weight:700;white-space:nowrap}
.nav-btn{background:#2e3f5c;border:none;color:#fff;padding:5px 12px;border-radius:4px;
         cursor:pointer;font-size:13px;white-space:nowrap}
.nav-btn:hover{background:#3d5280}
.nav-btn.today{background:#1e8a5e}
.mes-titulo{font-size:15px;font-weight:600;min-width:160px;text-align:center}
select.filter{background:#2e3f5c;border:1px solid #4a5c7a;color:#fff;
              padding:4px 8px;border-radius:4px;font-size:13px;cursor:pointer}
select.filter option{background:#1a2233}

/* ── Stats bar ────────────────────────────────────────── */
.stats{display:flex;gap:14px;padding:8px 14px;background:#fff;
       border-bottom:1px solid #dde;flex-wrap:wrap}
.stat{display:flex;flex-direction:column;align-items:center;min-width:90px}
.stat .val{font-size:20px;font-weight:700;color:#1a2233}
.stat .lbl{font-size:11px;color:#777;text-transform:uppercase}

/* ── Calendar wrapper ─────────────────────────────────── */
.cal-wrap{overflow-x:auto;overflow-y:visible;padding:0 4px 30px}

/* ── Calendar table ───────────────────────────────────── */
table.cal{border-collapse:separate;border-spacing:0;
          table-layout:fixed;min-width:max-content}
table.cal th,
table.cal td{border-right:1px solid #e0e0e8;border-bottom:1px solid #e0e0e8;
             padding:0;vertical-align:middle;white-space:nowrap}

/* ── Sticky left columns ──────────────────────────────── */
.col-prop,
.col-hab{position:sticky;left:0;z-index:30;background:#fff;
         min-width:160px;max-width:160px;padding:4px 6px;
         overflow:hidden;text-overflow:ellipsis;font-size:12px}
.col-prop{font-weight:700;background:#e8ecf5;font-size:13px}
.col-hab{background:#f7f8fc;padding-left:14px;color:#444}

/* ── Sticky header row ────────────────────────────────── */
thead tr th{position:sticky;top:53px;z-index:20;background:#1a2233;color:#fff}
thead tr.tr-dias th{top:53px}

/* header label cell */
th.th-label{position:sticky;left:0;z-index:40 !important;
            background:#1a2233;color:#fff;font-weight:700;
            min-width:160px;max-width:160px;padding:4px 6px;font-size:13px}

/* Day number cells */
th.th-day{min-width:36px;max-width:36px;width:36px;
          text-align:center;font-size:12px;cursor:pointer;
          padding:4px 2px;line-height:1.1}
th.th-day:hover .dnum{background:#3d5280;color:#fff;border-radius:50%}
.dnum{display:inline-block;width:22px;height:22px;line-height:22px;
      text-align:center;border-radius:50%}
th.th-dom   .dnum{color:#e55}
th.th-hoy   .dnum{background:#1e8a5e;color:#fff !important;border-radius:50%}
th.th-festivo .dnum{color:#e55}
.dia-dow{font-size:10px;color:#aaa;display:block}
th.th-dom   .dia-dow{color:#e99}
th.th-festivo .dia-dow{color:#e99}

/* CI/CO row */
tr.tr-cico td{background:#f7f8fc;font-size:10px;text-align:center;
              height:18px;padding:0}
tr.tr-cico td.col-prop{font-size:11px;font-weight:600;color:#555;text-align:left}
.ci{color:#1e8a5e;font-weight:600}
.co{color:#c0392b;font-weight:600}

/* Property separator row */
tr.tr-propiedad td{background:#e8ecf5;font-weight:700;font-size:13px;
                   padding:5px 6px;border-bottom:2px solid #c8d0e0}

/* Room rows */
tr.tr-hab td.col-hab{background:#f7f8fc}
tr.tr-hab td.td-day{min-width:36px;max-width:36px;width:36px;
                    height:34px;padding:0;position:relative;background:#fff}

/* Reservation bar cell: spans multiple columns */
td.res-bar{padding:0;height:34px;position:relative;overflow:visible}
.bar{position:absolute;top:6px;bottom:6px;left:2px;right:2px;
     border-radius:4px;display:flex;align-items:center;
     padding:0 4px;gap:3px;cursor:pointer;overflow:hidden;
     font-size:11px;font-weight:600;color:#fff;
     box-shadow:0 1px 3px rgba(0,0,0,.25)}
.bar:hover{filter:brightness(1.12)}
.bar.airbnb{background:#ff5a5f}
.bar.booking{background:#003580}
.bar.otro{background:#8e44ad}
.bar-prev::before{content:'«';margin-right:3px;opacity:.8}
.bar-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1}

/* Platform icons */
.ico-airbnb{width:14px;height:14px;flex-shrink:0}
.ico-booking{width:14px;height:14px;background:#003580;color:#fff;
             border-radius:2px;font-size:9px;font-weight:900;
             display:inline-flex;align-items:center;justify-content:center;
             flex-shrink:0}
.ico-otro{flex-shrink:0;font-size:12px}

/* ── Tooltip ──────────────────────────────────────────── */
.tooltip{position:fixed;background:#1a2233;color:#fff;
         padding:10px 13px;border-radius:8px;font-size:12px;line-height:1.7;
         z-index:9000;pointer-events:none;max-width:280px;
         box-shadow:0 4px 16px rgba(0,0,0,.4);display:none}
.tooltip .tt-head{font-size:13px;font-weight:700;border-bottom:1px solid #3d5280;
                  padding-bottom:5px;margin-bottom:6px;display:flex;align-items:center;gap:6px}
.tooltip .tt-row{display:flex;gap:6px}
.tooltip .tt-lbl{color:#90a8c8;min-width:90px}

/* ── Popup iframe overlay ─────────────────────────────── */
#popup-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);
               z-index:10000;align-items:center;justify-content:center}
#popup-overlay.open{display:flex}
#popup-box{background:#fff;border-radius:10px;overflow:hidden;
           width:min(900px,95vw);height:min(700px,90vh);
           display:flex;flex-direction:column;box-shadow:0 8px 40px rgba(0,0,0,.5)}
#popup-header{display:flex;align-items:center;justify-content:space-between;
              padding:8px 14px;background:#1a2233;color:#fff;font-weight:600}
#popup-close{background:none;border:none;color:#fff;font-size:22px;
             cursor:pointer;line-height:1}
#popup-iframe{flex:1;border:none;width:100%}

/* ── Day panel ────────────────────────────────────────── */
#dia-panel{display:none;position:fixed;top:80px;right:20px;
           background:#fff;border-radius:10px;padding:16px 20px;
           box-shadow:0 4px 24px rgba(0,0,0,.2);z-index:8000;min-width:200px}
#dia-panel h3{font-size:14px;font-weight:700;color:#1a2233;margin-bottom:10px}
#dia-panel table{width:100%;border-collapse:collapse;font-size:13px}
#dia-panel td{padding:4px 6px;border-bottom:1px solid #eee}
#dia-panel td:first-child{color:#777;font-size:11px;text-transform:uppercase}
#dia-panel td:last-child{font-weight:700;text-align:right}
#dp-close{position:absolute;top:8px;right:10px;background:none;border:none;
          font-size:18px;cursor:pointer;color:#888}
</style>
</head>
<body>

<!-- ── Top navigation bar ─────────────────────────────────── -->
<div class="topbar">
  <h1>📅 Calendario</h1>
  <a href="<?= $urlPrev ?>"><button class="nav-btn">&#8249; Anterior</button></a>
  <span class="mes-titulo"><?= htmlspecialchars($mesNombre) ?></span>
  <a href="<?= $urlSig ?>"><button class="nav-btn">Siguiente &#8250;</button></a>
  <a href="<?= $urlHoy ?>"><button class="nav-btn today">Hoy</button></a>

  <form method="get" style="display:flex;align-items:center;gap:6px;margin-left:auto">
    <input type="hidden" name="mes"  value="<?= $mes ?>">
    <input type="hidden" name="anio" value="<?= $anio ?>">
    <select name="propiedad" class="filter" onchange="this.form.submit()">
      <option value="">Todas las propiedades</option>
      <?php foreach ($propiedades as $p): ?>
        <option value="<?= htmlspecialchars($p) ?>"
          <?= ($propiedadFiltro === $p) ? 'selected' : '' ?>>
          <?= htmlspecialchars($p) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </form>
</div>

<!-- ── Stats bar ──────────────────────────────────────────── -->
<div class="stats">
  <div class="stat">
    <span class="val"><?= $totalReservas ?></span>
    <span class="lbl">Reservas</span>
  </div>
  <div class="stat">
    <span class="val"><?= $totalNoches ?></span>
    <span class="lbl">Noches</span>
  </div>
  <div class="stat">
    <span class="val">$<?= number_format($totalIngresos, 0, ',', '.') ?></span>
    <span class="lbl">Ingresos</span>
  </div>
  <div class="stat">
    <span class="val" style="color:#c0392b">$<?= number_format($totalPendiente, 0, ',', '.') ?></span>
    <span class="lbl">Pendiente</span>
  </div>
</div>

<!-- ── Calendar ───────────────────────────────────────────── -->
<div class="cal-wrap">
<table class="cal">

<!-- thead: day numbers + day-of-week -->
<thead>
<tr class="tr-dias">
  <th class="th-label"><?= htmlspecialchars($mesNombre) ?></th>
  <?php
  $dias = ['L','M','X','J','V','S','D'];
  for ($d = 1; $d <= $ultimoDia; $d++):
      $fecha  = sprintf('%04d-%02d-%02d', $anio, $mes, $d);
      $dow    = (int)(new DateTime($fecha))->format('N'); // 1=Mon 7=Sun
      $esDom  = ($dow === 7);
      $esFest = isset($holidays[$fecha]);
      $esHoy  = ($fecha === $hoy->format('Y-m-d'));
      $cls = 'th-day';
      if ($esHoy)  $cls .= ' th-hoy';
      elseif ($esDom || $esFest) $cls .= ($esDom ? ' th-dom' : ' th-festivo');
  ?>
  <th class="<?= $cls ?>"
      onclick="showDiaPanel(<?= $d ?>, '<?= $fecha ?>')"
      data-dia="<?= $d ?>">
    <span class="dnum"><?= $d ?></span>
    <span class="dia-dow"><?= $dias[$dow - 1] ?></span>
  </th>
  <?php endfor; ?>
</tr>
</thead>

<tbody>
<!-- CI/CO global row -->
<tr class="tr-cico">
  <td class="col-prop">CI / CO</td>
  <?php for ($d = 1; $d <= $ultimoDia; $d++): ?>
  <td>
    <?php if ($reservasPorDia[$d]['ci'] > 0): ?><span class="ci">+<?= $reservasPorDia[$d]['ci'] ?></span><?php endif; ?>
    <?php if ($reservasPorDia[$d]['co'] > 0): ?><span class="co">-<?= $reservasPorDia[$d]['co'] ?></span><?php endif; ?>
  </td>
  <?php endfor; ?>
</tr>

<?php
// ── Render property groups and rooms ──────────────────────
foreach ($propiedadHabs as $propNombre => $habIds):
?>
<!-- Property separator row -->
<tr class="tr-propiedad">
  <td class="col-prop" colspan="<?= 1 + $ultimoDia ?>"><?= htmlspecialchars($propNombre) ?></td>
</tr>
<?php
  foreach ($habIds as $habId):
      $habNombre = $habitaciones[$habId]['nombre'];
      $resDeHab  = $reservasPorHab[$habId] ?? [];

      // Sort by col1
      usort($resDeHab, fn($a, $b) => $a['col1'] - $b['col1']);

      // Build a grid: for each column (day), is it free or part of a reservation?
      // We'll render the row as <td>s, merging cells for reservations (colspan)
      // Algorithm: walk columns left to right
      $schedule = []; // col => 'free' | ['res', colSpan, data, fromPrevMonth]
      $col = 1;
      $rIdx = 0;
      $nRes = count($resDeHab);

      while ($col <= $ultimoDia) {
          // Find a reservation starting at or containing this column
          $found = false;
          for ($ri = 0; $ri < $nRes; $ri++) {
              $r = $resDeHab[$ri];
              if ($r['col1'] <= $col && $r['col2'] >= $col) {
                  // This reservation covers this column
                  // If col1 < col, the bar started before; start from here
                  $barStart = $col;
                  $barEnd   = $r['col2'];
                  $span     = $barEnd - $barStart + 1;
                  // truncatedLeft: bar starts before this visible column (reservation began earlier in the month)
                  $schedule[$col] = ['res', $span, $r['data'], $r['fromPrevMonth'], $r['col1'] < $col];
                  $col = $barEnd + 1;
                  $found = true;
                  break;
              }
          }
          if (!$found) {
              $schedule[$col] = 'free';
              $col++;
          }
      }
?>
<tr class="tr-hab">
  <td class="col-hab"><?= htmlspecialchars($habNombre) ?></td>
  <?php
  $col = 1;
  while ($col <= $ultimoDia):
      $cell = $schedule[$col] ?? 'free';
      if ($cell === 'free'):
  ?>
      <td class="td-day"></td>
  <?php
          $col++;
      else:
          [$tag, $span, $rData, $fromPrevMonth, $truncatedLeft] = $cell;
          $plat = strtolower($rData['plataforma'] ?? '');
          $barClass = 'bar ';
          if ($plat === 'airbnb') $barClass .= 'airbnb';
          elseif ($plat === 'booking') $barClass .= 'booking';
          else $barClass .= 'otro';
          if ($fromPrevMonth || $truncatedLeft) $barClass .= ' bar-prev';

          $balance = (float)$rData['total'] - (float)$rData['pagado'];
          // JSON for tooltip
          $tt = json_encode([
              'plat'   => $rData['plataforma'] ?? '',
              'codigo' => $rData['codigo'] ?? '',
              'nombre' => $rData['nombre'] ?? '',
              'prop'   => $rData['propiedad'] ?? '',
              'hab'    => $rData['habitacion'] ?? '',
              'ci'     => $rData['checkin'] ?? '',
              'co'     => $rData['checkout'] ?? '',
              'noches' => $rData['noches'] ?? '',
              'pers'   => $rData['personas'] ?? '',
              'total'  => number_format((float)$rData['total'], 0, ',', '.'),
              'pagado' => number_format((float)$rData['pagado'], 0, ',', '.'),
              'saldo'  => number_format($balance, 0, ',', '.'),
              'metodo' => $rData['metodo_pago'] ?? '',
              'estado' => $rData['estado'] ?? '',
          ], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT);
  ?>
      <td class="res-bar" colspan="<?= $span ?>">
        <div class="<?= htmlspecialchars($barClass) ?>"
             data-tt='<?= htmlspecialchars($tt, ENT_QUOTES) ?>'
             onclick="openPopup('<?= htmlspecialchars($rData['codigo'] ?? '', ENT_QUOTES) ?>')">
          <?php if ($plat === 'airbnb'): ?>
            <svg class="ico-airbnb" viewBox="0 0 24 24" fill="#fff" xmlns="http://www.w3.org/2000/svg">
              <path d="M12 2C9.6 2 7.7 4.2 7.7 6.9c0 1.4.5 2.7 1.3 3.7L12 14.4l3-3.8c.8-1 1.3-2.3 1.3-3.7C16.3 4.2 14.4 2 12 2zm0 7.5c-1 0-1.8-.9-1.8-2s.8-2 1.8-2 1.8.9 1.8 2-.8 2-1.8 2zm6.5 5.5c-.4-.8-1-1.5-1.7-2l-1.8 2.3c.7.6 1.1 1.5 1.1 2.4 0 1.8-1.4 3.3-3.1 3.3S9.9 19.5 9.9 17.7c0-.9.4-1.8 1.1-2.4L9.2 13c-.7.5-1.3 1.2-1.7 2-.5.9-.8 2-.8 3.1C6.7 20.8 9.1 22 12 22s5.3-1.2 5.3-3.9c0-1.1-.3-2.2-.8-3.1z"/>
            </svg>
          <?php elseif ($plat === 'booking'): ?>
            <span class="ico-booking">B</span>
          <?php else: ?>
            <span class="ico-otro">★</span>
          <?php endif; ?>
          <span class="bar-name"><?= htmlspecialchars($rData['nombre'] ?? '') ?></span>
        </div>
      </td>
  <?php
          $col += $span;
      endif;
  endwhile;
  ?>
</tr>
<?php
  endforeach; // rooms
endforeach;   // properties
?>
</tbody>
</table>
</div>

<!-- ── Tooltip ────────────────────────────────────────────── -->
<div class="tooltip" id="tooltip"></div>

<!-- ── Popup iframe overlay ───────────────────────────────── -->
<div id="popup-overlay">
  <div id="popup-box">
    <div id="popup-header">
      <span id="popup-title">Reserva</span>
      <button id="popup-close" onclick="closePopup()">&#x2715;</button>
    </div>
    <iframe id="popup-iframe" src="" allowfullscreen></iframe>
  </div>
</div>

<!-- ── Day availability panel ─────────────────────────────── -->
<div id="dia-panel">
  <button id="dp-close" onclick="document.getElementById('dia-panel').style.display='none'">&#x2715;</button>
  <h3 id="dp-fecha">Disponibilidad</h3>
  <table>
    <tr><td>Check-in</td><td id="dp-ci">—</td></tr>
    <tr><td>Check-out</td><td id="dp-co">—</td></tr>
    <tr><td>Ocupadas</td><td id="dp-ocupadas">—</td></tr>
    <tr><td>Disponibles</td><td id="dp-disponibles">—</td></tr>
    <tr><td>Total</td><td id="dp-total">—</td></tr>
  </table>
</div>

<script>
// ── Tooltip logic ──────────────────────────────────────────
const tooltip = document.getElementById('tooltip');

function platIcon(plat) {
    const p = (plat||'').toLowerCase();
    if (p === 'airbnb')
        return '<svg style="width:14px;height:14px;vertical-align:middle;fill:#ff5a5f" viewBox="0 0 24 24"><path d="M12 2C9.6 2 7.7 4.2 7.7 6.9c0 1.4.5 2.7 1.3 3.7L12 14.4l3-3.8c.8-1 1.3-2.3 1.3-3.7C16.3 4.2 14.4 2 12 2zm0 7.5c-1 0-1.8-.9-1.8-2s.8-2 1.8-2 1.8.9 1.8 2-.8 2-1.8 2zm6.5 5.5c-.4-.8-1-1.5-1.7-2l-1.8 2.3c.7.6 1.1 1.5 1.1 2.4 0 1.8-1.4 3.3-3.1 3.3S9.9 19.5 9.9 17.7c0-.9.4-1.8 1.1-2.4L9.2 13c-.7.5-1.3 1.2-1.7 2-.5.9-.8 2-.8 3.1C6.7 20.8 9.1 22 12 22s5.3-1.2 5.3-3.9c0-1.1-.3-2.2-.8-3.1z"/></svg>';
    if (p === 'booking')
        return '<span style="background:#003580;color:#fff;border-radius:2px;font-size:9px;font-weight:900;padding:0 3px">B</span>';
    return '<span style="color:#8e44ad">★</span>';
}

document.addEventListener('mousemove', function(e) {
    const bar = e.target.closest('[data-tt]');
    if (!bar) { tooltip.style.display='none'; return; }
    let d;
    try { d = JSON.parse(bar.getAttribute('data-tt')); } catch(x) { return; }
    tooltip.innerHTML =
        '<div class="tt-head">' + platIcon(d.plat) + ' ' + esc(d.codigo) + '</div>' +
        '<div class="tt-row"><span class="tt-lbl">Huésped</span><span>' + esc(d.nombre) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Propiedad</span><span>' + esc(d.prop) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Habitación</span><span>' + esc(d.hab) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Check-in</span><span>' + esc(d.ci) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Check-out</span><span>' + esc(d.co) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Noches</span><span>' + esc(d.noches) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Personas</span><span>' + esc(d.pers) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Total</span><span>$' + esc(d.total) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Pagado</span><span>$' + esc(d.pagado) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Saldo</span><span>$' + esc(d.saldo) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Método pago</span><span>' + esc(d.metodo) + '</span></div>' +
        '<div class="tt-row"><span class="tt-lbl">Estado</span><span>' + esc(d.estado) + '</span></div>';
    tooltip.style.display = 'block';
    posTooltip(e);
});

document.addEventListener('mouseover', function(e) {
    if (!e.target.closest('[data-tt]')) tooltip.style.display='none';
});

document.addEventListener('mousemove', posTooltip);

function posTooltip(e) {
    if (tooltip.style.display === 'none') return;
    const tw = tooltip.offsetWidth, th = tooltip.offsetHeight;
    let x = e.clientX + 14, y = e.clientY + 14;
    if (x + tw > window.innerWidth - 10) x = e.clientX - tw - 14;
    if (y + th > window.innerHeight - 10) y = e.clientY - th - 14;
    tooltip.style.left = x + 'px';
    tooltip.style.top  = y + 'px';
}

// ── Popup logic ────────────────────────────────────────────
function openPopup(codigo) {
    if (!codigo) return;
    document.getElementById('popup-title').textContent = 'Reserva ' + codigo;
    document.getElementById('popup-iframe').src = 'https://www.allogion.com/r/' + encodeURIComponent(codigo);
    document.getElementById('popup-overlay').classList.add('open');
}

function closePopup() {
    document.getElementById('popup-overlay').classList.remove('open');
    document.getElementById('popup-iframe').src = '';
}

document.getElementById('popup-overlay').addEventListener('click', function(e) {
    if (e.target === this) closePopup();
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closePopup();
});

// ── Day availability panel ─────────────────────────────────
const diasInfo = <?= $diasInfoJson ?>;

function showDiaPanel(dia, fecha) {
    const info = diasInfo[dia];
    if (!info) return;
    document.getElementById('dp-fecha').textContent = 'Día ' + dia + ' — ' + fecha;
    document.getElementById('dp-ci').textContent = info.ci;
    document.getElementById('dp-co').textContent = info.co;
    document.getElementById('dp-ocupadas').textContent = info.ocupadas;
    document.getElementById('dp-disponibles').textContent = info.disponibles;
    document.getElementById('dp-total').textContent= info.total;
    document.getElementById('dia-panel').style.display='block';
}

function esc(s){ return String(s||'').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

window.addEventListener('load',()=>{
    const hoy=document.querySelector('th.th-hoy');
    if(hoy) hoy.scrollIntoView({inline:'center',behavior:'smooth'});
});
</script>
</body>
</html>
