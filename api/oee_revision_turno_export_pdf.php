<?php
/**
 * Revisión de Operaciones — Reunión de turno · Export a PDF (mPDF).
 *
 * Genera el mismo contenido que la pestaña "Reunión de turno" del módulo oculto (clic en
 * "Rango"): resumen del turno con media de 7 días, Top 5 PNP + causas, Top 5 rendimiento +
 * producto causante, y las acciones acordadas ya guardadas. Mismo patrón que
 * api/oee_informe_turno_export_pdf.php (mPDF, HTML inline, Output DOWNLOAD).
 *
 * GET: fecha_desde/fecha_hasta (periodo de jornadas, filtros rápidos 2026-11-30) o fecha (una
 *      sola jornada, compatibilidad), turno (req, M|T|N) o turnos (lista CSV, p.ej. M,T,N para
 *      "Todo el día"), grupo (req, PLANTA|DOBLADO_CNC|SOLDADURA|TERMOCONFORMADO|TROQUELADOS|AUXILIARES).
 *      TROQUELADOS/AUXILIARES añaden la tabla "Producción Whales" (U05 − mermas); AUXILIARES
 *      no tiene máquinas MAPEX, así que omite los bloques de OEE/PNP/rendimiento.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../vendor/autoload.php';
date_default_timezone_set('Europe/Madrid'); // fecha del PDF y nombre del fichero en hora de planta

const GRUPOS_TURNO_VALIDOS_PDF = ['PLANTA', 'DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO', 'TROQUELADOS', 'AUXILIARES'];
const GRUPOS_CON_WHALES_PDF = ['TROQUELADOS', 'AUXILIARES'];
const GRUPOS_SOLO_WHALES_PDF = ['AUXILIARES'];

function _rtpH(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
/** ' · propio: SOLD1 14,0 %, …' con los objetivos de coste MOD propios de máquina (texto plano, sin escapar). */
function _rtpObjMaq(array $o): string {
    if (!$o) return '';
    $t = [];
    foreach ($o as $m => $v) $t[] = $m . ' ' . number_format((float)$v * 100, 1, ',', '') . ' %';
    return ' · propio: ' . implode(', ', $t);
}

/** Llama a un endpoint JSON propio por HTTP y devuelve su campo "data" decodificado. */
function _rtpLlamarJson(string $url, int $timeout = 5): array {
    $ctx = stream_context_create(['http' => ['timeout' => $timeout]]);
    $resp = file_get_contents($url, false, $ctx);
    if ($resp === false) throw new Exception("No se pudo consultar $url");
    $j = json_decode($resp, true);
    if (!is_array($j) || ($j['ok'] ?? null) === false) throw new Exception($j['error'] ?? "Respuesta inválida de $url");
    return $j['data'] ?? [];
}

try {
    $fecha = (string) getParam('fecha', '');
    $desde = (string) getParam('fecha_desde', $fecha);
    $hasta = (string) getParam('fecha_hasta', $desde);
    $turnosParam = (string) getParam('turnos', (string) getParam('turno', ''));
    $turnos = array_values(array_unique(array_filter(
        array_map(fn($t) => strtoupper(trim($t)), explode(',', $turnosParam)),
        fn($t) => in_array($t, ['M', 'T', 'N'], true)
    )));
    $grupo = strtoupper((string) getParam('grupo', ''));

    $fechaOk = fn($f) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f, $mm) && checkdate((int)$mm[2], (int)$mm[3], (int)$mm[1]);
    if (!$fechaOk($desde) || !$fechaOk($hasta)) jsonError('fecha inválida (YYYY-MM-DD)');
    if ($desde > $hasta) jsonError('fecha_desde posterior a fecha_hasta');
    // Mismo tope que oee_revision_turno.php (RANGO_MAX_DIAS): se rechaza aquí con el motivo real.
    if ((strtotime($hasta) - strtotime($desde)) / 86400 + 1 > 93) jsonError('periodo demasiado largo (máximo 93 jornadas)');
    $esRango = $desde !== $hasta;
    if (empty($turnos)) jsonError('turno inválido (M, T o N)');
    if (!in_array($grupo, GRUPOS_TURNO_VALIDOS_PDF, true)) jsonError('grupo inválido');

    $base = 'http://127.0.0.1:' . ($_SERVER['SERVER_PORT'] ?? '8091') . '/api/';
    $turnosQs = implode(',', $turnos);
    $qs = "fecha_desde=$desde&fecha_hasta=$hasta&turnos=$turnosQs&grupo=$grupo";
    // Un periodo (semana/mes) agrega muchas jornadas: más margen que para un turno suelto
    // (el Plan Attainment de la comparativa puede calcularse en frío la primera vez).
    $tMapex = $esRango ? 280 : 5; $tLento = $esRango ? 280 : 30; $tWhales = $esRango ? 280 : 20;

    $soloWhales = in_array($grupo, GRUPOS_SOLO_WHALES_PDF, true);
    $resumen = $soloWhales ? [] : _rtpLlamarJson($base . "oee_revision_turno.php?mode=resumen&$qs", $tMapex);
    $topPnp = $soloWhales ? [] : _rtpLlamarJson($base . "oee_revision_turno.php?mode=top_pnp_causas&$qs", $tMapex);
    $topRend = $soloWhales ? [] : _rtpLlamarJson($base . "oee_revision_turno.php?mode=top_rendimiento_causas&$qs", $tMapex);
    $matriz = null; $matrizError = null;
    if ($grupo === 'PLANTA') {
        try { $matriz = _rtpLlamarJson($base . "oee_revision_turno.php?mode=matriz_planta&$qs", $tLento); /* Plan Attainment + Logicclass */ }
        catch (Throwable $e) { $matrizError = $e->getMessage(); }
    }
    $whales = null; $whalesError = null;
    if (in_array($grupo, GRUPOS_CON_WHALES_PDF, true)) {
        try { $whales = _rtpLlamarJson($base . "oee_revision_turno.php?mode=whales&$qs", $tWhales); /* = QUERY_TIMEOUT 15 s + margen */ }
        catch (Throwable $e) { $whalesError = $e->getMessage(); }
    }
    $acciones = _rtpLlamarJson($base . "oee_revision_acciones.php?$qs");

    $turnoNombre = count($turnos) > 1
        ? 'Todo el día'
        : (['M' => 'Mañana', 'T' => 'Tarde', 'N' => 'Noche'][$turnos[0]] ?? $turnos[0]);
    $grupoNombre = ['PLANTA' => 'Planta', 'DOBLADO_CNC' => 'Doblado CNC', 'SOLDADURA' => 'Soldadura',
                    'TERMOCONFORMADO' => 'Termoconformado', 'TROQUELADOS' => 'Troquelados',
                    'AUXILIARES' => 'Auxiliares'][$grupo] ?? $grupo;
    $fechaFmt = $esRango
        ? date('d/m/Y', strtotime($desde)) . ' – ' . date('d/m/Y', strtotime($hasta))
        : date('d/m/Y', strtotime($desde));
    $cmpEtq = $resumen['comparativa']['etiqueta'] ?? 'media 7 días';
    $cmpCorta = $cmpEtq === 'media 7 días' ? 'media 7d' : $cmpEtq;
    $fmtPct = fn($v) => number_format(($v ?? 0) * 100, 1) . '%';
    $fmtH = fn($v) => number_format($v ?? 0, 1) . 'h';
    $fmtU = fn($v) => number_format((float)($v ?? 0), 0, ',', '.');

    ob_start();
    ?>
<!DOCTYPE html>
<html lang="es">
<head><meta charset="UTF-8"><style>
    body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 9pt; color: #1a2d4a; }
    h1 { color: #8c181a; font-size: 16pt; margin: 0 0 4pt; }
    h2 { color: #8c181a; font-size: 12pt; margin: 14pt 0 6pt; }
    .filter-bar { background: #faf5f5; border: 1px solid #d4a0a1; padding: 6pt 8pt; font-size: 9pt; margin-bottom: 12pt; border-radius: 3pt; }
    .filter-bar b { color: #8c181a; }
    table.data { width: 100%; border-collapse: collapse; margin-bottom: 10pt; }
    table.data th { background: #8c181a; color: #fff; padding: 4pt 6pt; font-weight: bold; font-size: 8.5pt; text-align: left; border: 1px solid #6e1213; }
    table.data th.r { text-align: right; }
    table.data td { padding: 4pt 6pt; border: 1px solid #d8d8d8; font-size: 8.5pt; vertical-align: top; }
    table.data td.r { text-align: right; }
    .sem-verde { color: #1f7a3a; font-weight: 700; } .sem-amarillo { color: #b58900; font-weight: 700; } .sem-rojo { color: #c0392b; font-weight: 700; }
    .kpi-row span { display: inline-block; margin-right: 14pt; }
    .kpi-row b { color: #8c181a; }
    .empty { padding: 10pt; color: #6b7280; }
</style></head>
<body>
<h1>Revisión de Operaciones — Reunión de turno</h1>
<div class="filter-bar">
    <b><?= $esRango ? 'Periodo' : 'Jornada' ?>:</b> <?= _rtpH($fechaFmt) ?> &nbsp;·&nbsp;
    <b>Turno:</b> <?= _rtpH($turnoNombre) ?> &nbsp;·&nbsp;
    <b>Grupo:</b> <?= _rtpH($grupoNombre) ?>
</div>

<?php if ($matriz !== null || $matrizError !== null): ?>
<h2>Resumen por tipo de máquina</h2>
<?php if ($matrizError !== null): ?>
    <div class="empty">No se pudo calcular el resumen por tipo de máquina: <?= _rtpH($matrizError) ?></div>
<?php else: $pctN = fn($v) => $v === null ? '—' : $fmtPct($v);
    // Semáforo calculado por mode=matriz_planta (SEMAFORO_MATRIZ).
    $semCls = fn($f, $k) => ($s = $f['semaforo'][$k] ?? null) ? 'sem-' . $s : ''; ?>
<table class="data">
    <thead><tr><th>Tipo de máquina</th><th class="r">1. Plan Attainment</th><th class="r">2. OEE</th><th class="r">3. % Coste MOD</th><th class="r">4. PNP</th></tr></thead>
    <tbody>
    <?php foreach (array_merge($matriz['filas'], [$matriz['total']]) as $f): $tot = $f['grupo'] === 'TOTAL'; ?>
        <tr>
            <td><?= $tot ? '<b>' . _rtpH($f['etiqueta']) . '</b>' : _rtpH($f['etiqueta']) ?></td>
            <td class="r <?= $semCls($f, 'plan_attainment') ?>"><?= _rtpH($pctN($f['plan_attainment'])) ?></td>
            <td class="r <?= $semCls($f, 'oee') ?>"><?= _rtpH($pctN($f['oee'])) ?></td>
            <td class="r <?= $semCls($f, 'pct_mod') ?>"><?= _rtpH($pctN($f['pct_mod'] ?? null)) ?></td>
            <td class="r <?= $semCls($f, 'pnp_pct') ?>"><?= _rtpH(!empty($f['pnp_oculto']) || $f['pnp'] === null ? '—' : $fmtH($f['pnp'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php $exCtm = array_filter($matriz['excluidas'] ?? [], fn($x) => empty($x['motivo']));
      $exDup = array_filter($matriz['excluidas'] ?? [], fn($x) => !empty($x['motivo'])); ?>
<?php if ($exCtm): ?>
<div style="font-size:9px;color:#6b7280;margin-top:4px">Excluidas temporalmente de todos los resultados: <?= _rtpH(implode(', ', array_column($exCtm, 'cod'))) ?> (Centro de trabajo manual).</div>
<?php endif; ?>
<?php if ($exDup): ?>
<div style="font-size:9px;color:#6b7280;margin-top:4px">Fuera de la tabla y del Total planta: <?= _rtpH(implode(', ', array_column($exDup, 'cod'))) ?> (<?= _rtpH(implode('; ', array_unique(array_column($exDup, 'motivo')))) ?>).</div>
<?php endif; ?>
<?php $objM = $matriz['mod']['objetivo'] ?? null; ?>
<div style="font-size:9px;color:#6b7280;margin-top:4px">Verde / amarillo / rojo — Plan Attainment ≥90 / 80–89,9 / &lt;80 % · OEE ≥80 / 70–79,9 / &lt;70 % · % coste MOD ≤ objetivo / hasta +<?= _rtpH((string)round(($matriz['mod']['tolerancia_amarillo'] ?? 0.02) * 100)) ?> puntos / más<?= $objM ? _rtpH(' (objetivo SEC09 ' . number_format($objM['SEC09'] * 100, 1, ',', '') . ' % · SEC02 ' . number_format($objM['SEC02'] * 100, 1, ',', '') . ' %' . _rtpObjMaq($matriz['mod']['objetivo_maquina'] ?? []) . ')') : '' ?> · PNP ≤5 / 5–10 / &gt;10 % del tiempo de turno</div>
<div style="font-size:9px;color:#6b7280;margin-top:2px">Solo máquinas planificadas en el periodo. Cada valor de sección y del Total planta es la media de sus máquinas planificadas (las que no tienen ese indicador no entran en su media); el PNP es el medio por máquina.</div>
<div style="font-size:9px;color:#6b7280;margin-top:2px">Plan Attainment de Troquelados y Auxiliares con las estaciones manuales de Whales (uds fabricadas OK ÷ planificadas, máx. 100 % por referencia). % coste MOD de Control coste M. Obra<?= !empty($matriz['mod']['por_jornada']) ? ', por jornada completa' : '' ?>. PNP de Auxiliares oculto: no conectado a MAPEX.</div>
<?php if (!empty($matriz['whales_error'])): ?>
<div style="font-size:9px;color:#b45309;margin-top:2px"><?= _rtpH($matriz['whales_error']) ?></div>
<?php endif; ?>
<?php if (!empty($matriz['mod']['error'])): ?>
<div style="font-size:9px;color:#b45309;margin-top:2px">% coste MOD no disponible: <?= _rtpH($matriz['mod']['error']) ?></div>
<?php elseif (!empty($matriz['mod']['faltan'])): ?>
<div style="font-size:9px;color:#b45309;margin-top:2px">% coste MOD incompleto: faltan <?= count($matriz['mod']['faltan']) ?> jornada(s) sin descargar de MAPEX (ábrelas en Control coste M. Obra).</div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>


<?php if (!$soloWhales): ?>
<h2><?= $esRango ? 'Resultado del periodo' : 'Resultado del turno' ?></h2>
<?php
    // Mismo orden y semáforo que las pastillas de la pantalla (SEMAFORO_MATRIZ, mode=resumen).
    $rT = $resumen['turno'] ?? []; $rM = $resumen['media_7d'] ?? [];
    $kpiR = function (string $lbl, string $k, callable $fmt, string $extra = '') use ($rT, $rM, $cmpCorta): string {
        $v = $rT[$k] ?? null; $vm = $rM[$k] ?? null;
        $sk = $k === 'pnp' ? 'pnp_pct' : $k;
        $cls = ($s = $rT['semaforo'][$sk] ?? null) ? 'sem-' . $s : '';
        $clsM = ($s = $rM['semaforo'][$sk] ?? null) ? 'sem-' . $s : '';
        return '<span><b>' . _rtpH($lbl) . '</b> <span class="' . $cls . '">' . _rtpH($v === null ? '—' : $fmt($v)) . '</span>'
             . ' (' . _rtpH($cmpCorta) . ': <span class="' . $clsM . '">' . _rtpH($vm === null ? '—' : $fmt($vm)) . '</span>)' . _rtpH($extra) . '</span>';
    };
?>
<div class="kpi-row">
    <?= $kpiR('Plan Attainment', 'plan_attainment', $fmtPct) ?>
    <?= $kpiR('OEE', 'oee', $fmtPct) ?>
    <?= $kpiR('Disponibilidad', 'd', $fmtPct) ?>
    <?= $kpiR('Rendimiento', 'r', $fmtPct) ?>
    <?= $kpiR('Calidad', 'q', $fmtPct) ?>
 <?= $kpiR('PNP medio', 'pnp', $fmtH, ' · ' . (int)($rT['num_paros'] ?? 0) . ' paros') ?>
</div>

<h2>Pérdidas de disponibilidad — Top máquinas con más PNP</h2>
<?php if (empty($topPnp['maquinas'])): ?>
    <div class="empty">Sin máquinas con paro no planificado <?= $esRango ? "en este periodo" : "en este turno" ?>.</div>
<?php else: ?>
<table class="data">
    <thead><tr><th>Máquina</th><th class="r">PNP</th><th>Causas principales</th></tr></thead>
    <tbody>
    <?php foreach ($topPnp['maquinas'] as $m): ?>
        <tr>
            <td><?= _rtpH($m['maquina']) ?></td>
            <td class="r"><?= _rtpH($fmtH($m['pnp'])) ?></td>
            <td><?= _rtpH(implode(' · ', array_map(fn($c) => $c['motivo'] . ' (' . $fmtH($c['horas']) . ')', $m['causas']))) ?: '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<h2>Pérdidas de rendimiento — Top máquinas más lentas</h2>
<?php if (empty($topRend['maquinas'])): ?>
    <div class="empty">Sin máquinas con rendimiento bajo <?= $esRango ? "en este periodo" : "en este turno" ?>.</div>
<?php else: ?>
<table class="data">
    <thead><tr><th>Máquina</th><th class="r">Rendimiento</th><th>Producto que más penaliza</th></tr></thead>
    <tbody>
    <?php foreach ($topRend['maquinas'] as $m): $p = $m['producto_causante']; ?>
        <tr>
            <td><?= _rtpH($m['maquina']) ?></td>
            <td class="r"><?= _rtpH($fmtPct($m['r'])) ?></td>
            <td><?= $p ? _rtpH($p['cod_producto'] . (($p['cod_sage'] ?? '') !== '' && $p['cod_sage'] !== $p['cod_producto'] ? ' (ref. cliente ' . $p['cod_sage'] . ')' : '') . ' · ' . $p['uds_hora_real'] . '/h real vs ' . $p['uds_hora_teo'] . '/h teórico (−' . $p['brecha'] . '/h)') : '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?php endif; /* !$soloWhales */ ?>

<?php if ($whales !== null || $whalesError !== null): ?>
<h2>Producción Whales</h2>
<?php if ($whalesError !== null): ?>
    <div class="empty">No se pudo consultar Whales: <?= _rtpH($whalesError) ?></div>
<?php else: ?>
<table class="data">
    <thead><tr><th>Máquina / Referencia</th><th>Descripción</th><th class="r">Fabricación prevista</th><th class="r">Fabricado OK</th><th class="r">Fabricado NOK</th><th class="r">% cumpl.</th></tr></thead>
    <tbody>
    <?php foreach (($whales['maquinas']['filas'] ?? []) as $m): ?>
        <tr style="background:#f4eaea">
            <td colspan="2"><b><?= _rtpH($m['etiqueta']) ?></b><?= $m['con_plan'] ? '' : ' <span style="color:#6b7280">(sin plan de ' . _rtpH((string)$m['bloque']) . ' en el Excel)</span>' ?></td>
            <td class="r"><b><?= $m['con_plan'] ? _rtpH($fmtU($m['previsto'])) : '—' ?></b></td>
            <td class="r"><b><?= _rtpH($fmtU($m['ok'])) ?></b></td>
            <td class="r"><b><?= $m['nok'] ? _rtpH($fmtU($m['nok'])) : '—' ?></b></td>
            <td class="r <?= ($s = $m['semaforo_cumplimiento'] ?? null) ? 'sem-' . $s : '' ?>"><b><?= ($m['cumplimiento'] ?? null) === null ? '—' : _rtpH($fmtPct($m['cumplimiento'])) ?></b></td>
        </tr>
        <?php foreach ($m['referencias'] as $r): ?>
        <tr>
            <td style="padding-left:14px"><?= _rtpH((string)$r['referencia']) ?></td>
            <td><?= _rtpH($r['descripcion']) ?></td>
            <td class="r"><?= $r['previsto'] === null ? '—' : _rtpH($fmtU($r['previsto'])) ?></td>
            <td class="r"><?= _rtpH($fmtU($r['ok'])) ?></td>
            <td class="r"><?= $r['nok'] ? _rtpH($fmtU($r['nok'])) : '—' ?></td>
            <td class="r"><?= ($r['cumplimiento'] ?? null) !== null ? _rtpH($fmtPct($r['cumplimiento'])) : ($r['ok'] ? 'no plan.' : '—') ?></td>
        </tr>
        <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
</table>
<div style="font-size:9px;color:#6b7280;margin-top:4px">Fabricado OK = U05 − NOK · NOK = C11 material NOK · prevista = Gantt del Excel de planificación diaria en el bloque del turno (Auxiliares: puestos AUX1, AUX2…; sin Gantt: cantidad diaria × horas del turno / 24) · % cumpl. = Σ mín(OK, prevista) ÷ Σ prevista por referencia (máx. 100 %; lo no planificado no suma)</div>
<?php endif; ?>
<?php endif; ?>

<h2>Acciones acordadas</h2>
<?php if (empty($acciones['acciones'])): ?>
    <div class="empty">Sin acciones acordadas registradas para esta reunión.</div>
<?php else: ?>
<table class="data">
    <thead><tr><?= $esRango ? '<th>Fecha</th>' : '' ?><th>Acción</th><th>Máquina</th><th>Responsable</th><th>Plazo</th><th>Estado</th></tr></thead>
    <tbody>
    <?php foreach ($acciones['acciones'] as $a): ?>
        <tr>
            <?= $esRango ? '<td>' . _rtpH(date('d/m/Y', strtotime((string)$a['fecha']))) . '</td>' : '' ?>
            <td><?= _rtpH($a['accion']) ?></td>
            <td><?= _rtpH($a['maquina'] ?: '—') ?></td>
            <td><?= _rtpH($a['responsable'] ?: '—') ?></td>
            <td><?= _rtpH($a['plazo'] ?: '—') ?></td>
            <td><?= _rtpH($a['estado']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
</body>
</html>
    <?php
    $html = ob_get_clean();

    $mpdf = new \Mpdf\Mpdf([
        'mode' => 'utf-8', 'format' => 'A4',
        'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 12,
        'margin_header' => 0, 'margin_footer' => 6, 'tempDir' => sys_get_temp_dir(),
    ]);
    $mpdf->SetTitle('Revisión de Operaciones · ' . $fechaFmt . ' · ' . $turnoNombre . ' · ' . $grupoNombre);
    $mpdf->SetAuthor('KH Plan Attainment');
    $mpdf->SetFooter('{PAGENO} / {nbpg}');
    $mpdf->WriteHTML($html);

    $stamp = date('Ymd_His');
    $nombreArchivo = "Revision_Operaciones_" . ($esRango ? "{$desde}_{$hasta}" : $desde) . "_{$turnosQs}_{$grupo}_{$stamp}.pdf";
    while (ob_get_level() > 0) ob_end_clean();
    $mpdf->Output($nombreArchivo, \Mpdf\Output\Destination::DOWNLOAD);
    exit;

} catch (Throwable $e) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Error al exportar PDF: ' . $e->getMessage()]);
    }
    exit;
}
