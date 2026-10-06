<?php
/**
 * Revisión de Operaciones — Reunión de turno · Export a PDF (mPDF).
 *
 * Genera el mismo contenido que la pestaña "Reunión de turno" del módulo oculto (clic en
 * "Rango"): resumen del turno con media de 7 días, Top 5 PNP + causas, Top 5 rendimiento +
 * producto causante, y las acciones acordadas ya guardadas. Mismo patrón que
 * api/oee_informe_turno_export_pdf.php (mPDF, HTML inline, Output DOWNLOAD).
 *
 * GET: fecha (req, YYYY-MM-DD), turno (req, M|T|N) o turnos (lista CSV, p.ej. M,T,N para
 *      "Todo el día"), grupo (req, PLANTA|DOBLADO_CNC|SOLDADURA|TERMOCONFORMADO).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../vendor/autoload.php';

const GRUPOS_TURNO_VALIDOS_PDF = ['PLANTA', 'DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO'];

function _rtpH(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** Llama a un endpoint JSON propio por HTTP y devuelve su campo "data" decodificado. */
function _rtpLlamarJson(string $url): array {
    $ctx = stream_context_create(['http' => ['timeout' => 5]]);
    $resp = file_get_contents($url, false, $ctx);
    if ($resp === false) throw new Exception("No se pudo consultar $url");
    $j = json_decode($resp, true);
    if (!is_array($j) || ($j['ok'] ?? null) === false) throw new Exception($j['error'] ?? "Respuesta inválida de $url");
    return $j['data'] ?? [];
}

try {
    $fecha = (string) getParam('fecha', '');
    $turnosParam = (string) getParam('turnos', (string) getParam('turno', ''));
    $turnos = array_values(array_unique(array_filter(
        array_map(fn($t) => strtoupper(trim($t)), explode(',', $turnosParam)),
        fn($t) => in_array($t, ['M', 'T', 'N'], true)
    )));
    $grupo = strtoupper((string) getParam('grupo', ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida (YYYY-MM-DD)');
    if (empty($turnos)) jsonError('turno inválido (M, T o N)');
    if (!in_array($grupo, GRUPOS_TURNO_VALIDOS_PDF, true)) jsonError('grupo inválido');

    $base = 'http://127.0.0.1:' . ($_SERVER['SERVER_PORT'] ?? '8091') . '/api/';
    $turnosQs = implode(',', $turnos);
    $qs = "fecha=$fecha&turnos=$turnosQs&grupo=$grupo";

    $resumen = _rtpLlamarJson($base . "oee_revision_turno.php?mode=resumen&$qs");
    $topPnp = _rtpLlamarJson($base . "oee_revision_turno.php?mode=top_pnp_causas&$qs");
    $topRend = _rtpLlamarJson($base . "oee_revision_turno.php?mode=top_rendimiento_causas&$qs");
    $acciones = _rtpLlamarJson($base . "oee_revision_acciones.php?$qs");

    $turnoNombre = count($turnos) > 1
        ? 'Todo el día'
        : (['M' => 'Mañana', 'T' => 'Tarde', 'N' => 'Noche'][$turnos[0]] ?? $turnos[0]);
    $grupoNombre = ['PLANTA' => 'Planta', 'DOBLADO_CNC' => 'Doblado CNC', 'SOLDADURA' => 'Soldadura',
                    'TERMOCONFORMADO' => 'Termoconformado'][$grupo] ?? $grupo;
    $fechaFmt = date('d/m/Y', strtotime($fecha));
    $fmtPct = fn($v) => number_format(($v ?? 0) * 100, 1) . '%';
    $fmtH = fn($v) => number_format($v ?? 0, 1) . 'h';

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
    .kpi-row span { display: inline-block; margin-right: 14pt; }
    .kpi-row b { color: #8c181a; }
    .empty { padding: 10pt; color: #6b7280; }
</style></head>
<body>
<h1>Revisión de Operaciones — Reunión de turno</h1>
<div class="filter-bar">
    <b>Jornada:</b> <?= _rtpH($fechaFmt) ?> &nbsp;·&nbsp;
    <b>Turno:</b> <?= _rtpH($turnoNombre) ?> &nbsp;·&nbsp;
    <b>Grupo:</b> <?= _rtpH($grupoNombre) ?>
</div>

<h2>Resultado del turno</h2>
<div class="kpi-row">
    <span><b>PNP</b> <?= _rtpH($fmtH($resumen['turno']['pnp'] ?? 0)) ?> (media 7d: <?= _rtpH($fmtH($resumen['media_7d']['pnp'] ?? 0)) ?>)</span>
    <span><b>D</b> <?= _rtpH($fmtPct($resumen['turno']['d'] ?? 0)) ?> (media 7d: <?= _rtpH($fmtPct($resumen['media_7d']['d'] ?? 0)) ?>)</span>
    <span><b>Q</b> <?= _rtpH($fmtPct($resumen['turno']['q'] ?? 0)) ?></span>
    <span><b>R</b> <?= _rtpH($fmtPct($resumen['turno']['r'] ?? 0)) ?> (media 7d: <?= _rtpH($fmtPct($resumen['media_7d']['r'] ?? 0)) ?>)</span>
    <span><b>OEE</b> <?= _rtpH($fmtPct($resumen['turno']['oee'] ?? 0)) ?> (media 7d: <?= _rtpH($fmtPct($resumen['media_7d']['oee'] ?? 0)) ?>)</span>
</div>

<h2>Pérdidas de disponibilidad — Top máquinas con más PNP</h2>
<?php if (empty($topPnp['maquinas'])): ?>
    <div class="empty">Sin máquinas con paro no planificado en este turno.</div>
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
    <div class="empty">Sin máquinas con rendimiento bajo en este turno.</div>
<?php else: ?>
<table class="data">
    <thead><tr><th>Máquina</th><th class="r">Rendimiento</th><th>Producto que más penaliza</th></tr></thead>
    <tbody>
    <?php foreach ($topRend['maquinas'] as $m): $p = $m['producto_causante']; ?>
        <tr>
            <td><?= _rtpH($m['maquina']) ?></td>
            <td class="r"><?= _rtpH($fmtPct($m['r'])) ?></td>
            <td><?= $p ? _rtpH(($p['desc_producto'] ?: $p['cod_producto']) . ' · ' . $p['uds_hora_real'] . '/h real vs ' . $p['uds_hora_teo'] . '/h teórico (−' . $p['brecha'] . '/h)') : '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<h2>Acciones acordadas</h2>
<?php if (empty($acciones['acciones'])): ?>
    <div class="empty">Sin acciones acordadas registradas para esta reunión.</div>
<?php else: ?>
<table class="data">
    <thead><tr><th>Acción</th><th>Máquina</th><th>Responsable</th><th>Plazo</th><th>Estado</th></tr></thead>
    <tbody>
    <?php foreach ($acciones['acciones'] as $a): ?>
        <tr>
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
    $nombreArchivo = "Revision_Operaciones_{$fecha}_{$turnosQs}_{$grupo}_{$stamp}.pdf";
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
