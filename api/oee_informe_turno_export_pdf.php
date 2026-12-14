<?php
/**
 * Informe OEE Turno · Export a PDF (mPDF).
 *
 * Genera el mismo contenido que el panel "Informe OEE Turno" del frontend
 * (máquinas con OEE < umbral, sus referencias fabricadas, rendimiento e
 * incidencia ya guardada), para que el operario/responsable de mto. pueda
 * imprimirlo o archivarlo una vez cumplimentado. Como cada incidencia se
 * autoguarda al escribirla, este export simplemente relee el estado actual
 * (MAPEX + la tabla oee_incidencia_turno) — no hay un "cerrar informe" previo.
 *
 * GET: fecha (req, YYYY-MM-DD), turno (req, M|T|N), seccion (CSV, opcional),
 *      excl (CSV, opcional), umbral (opcional, default 75), operario (opcional,
 *      texto libre tecleado en el panel, solo para el encabezado del PDF).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/Db.php';
require_once __DIR__ . '/../lib/OeeNL.php';
require_once __DIR__ . '/../vendor/autoload.php';

function _itpSeccion(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

/** D/R/C/OEE de una máquina en % con las fórmulas de la Night Letter (lib/OeeNL.php). */
function _itpDrc(float $M, float $MT, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
                 float $MR = 0.0, ?float $DC = null): array {
    $p = OeeNL::calcPct($M, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC);
    return ['disponibilidad' => $p['disponibilidad'], 'rendimiento' => $p['rendimiento'], 'oee' => $p['oee']];
}

function _itpH(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

try {
    $fecha = (string) getParam('fecha', '');
    $turno = strtoupper((string) getParam('turno', ''));
    $umbral = (float) getParam('umbral', 75);
    $operario = trim((string) getParam('operario', ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida (YYYY-MM-DD)');
    if (!in_array($turno, ['M', 'T', 'N'], true)) jsonError('turno inválido (M, T o N)');

    $secciones_in = parseSecciones();
    $excl = getListParam('excl');

    // ───── 1) D/R/OEE por máquina (idéntico a oee_unificado_informe_turno.php) ─────
    $where  = [
        "CAST(oee.TimePeriod AS DATE) = ?",
        "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')",
        "oee.Cod_turno = ?",
    ];
    $params = [$fecha, $turno];
    if (!empty($excl)) {
        $ph = implode(',', array_fill(0, count($excl), '?'));
        $where[] = "oee.WorkGroup NOT IN ($ph)";
        $params = array_merge($params, $excl);
    }
    $whereSQL = implode(' AND ', $where);

    $sql = "
        SELECT
            oee.WorkGroup        AS cod_maquina,
            mq.Desc_maquina      AS maquina,
            SUM(oee.M)           AS M,
            SUM(oee.M_Teo)       AS M_Teo,
            SUM(oee.M_OKNOK_TEO) AS M_OKNOK_TEO,
            SUM(oee.M_OK_TEO)    AS M_OK_TEO,
            SUM(oee.PPERF)       AS PPERF,
            SUM(oee.PCALIDAD)    AS PCALIDAD,
            SUM(oee.PNP)         AS PNP,
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO,
            SUM(oee.DCALIDAD)    AS DCALIDAD
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE $whereSQL
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
    ";
    $rows = fetchAll('mapex', $sql, array_merge([$fecha, $fecha], $params));

    // F_his_ct ya excluye CERRADA (Cod_paro=11) del PNP: no se resta otra vez.

    $maquinasBajas = [];
    foreach ($rows as $r) {
        $sec = _itpSeccion($r['maquina']);
        if (!empty($secciones_in) && !in_array($sec ?: 'OTROS', $secciones_in, true)) continue;

        $pnpAjustado = (float)$r['PNP'];
        $drc = _itpDrc(
            (float)$r['M'], (float)$r['M_Teo'], (float)$r['M_OKNOK_TEO'],
            (float)$r['M_OK_TEO'], (float)$r['PPERF'], (float)$r['PCALIDAD'], $pnpAjustado,
            (float)$r['M_REPRO_TEO'], (float)$r['DCALIDAD']
        );
        if ($drc['oee'] >= $umbral) continue;

        $maquinasBajas[$r['cod_maquina']] = [
            'cod_maquina'    => $r['cod_maquina'],
            'maquina'        => $r['maquina'] ?: $r['cod_maquina'],
            'disponibilidad' => $drc['disponibilidad'],
            'rendimiento'    => $drc['rendimiento'],
            'oee'            => $drc['oee'],
            'referencias'    => [],
        ];
    }
    uasort($maquinasBajas, fn($a, $b) => $a['oee'] <=> $b['oee']);

    // ───── 2) Referencias fabricadas + rendimiento ─────
    if (!empty($maquinasBajas)) {
        $codsMaq = array_keys($maquinasBajas);
        $ph = implode(',', array_fill(0, count($codsMaq), '?'));
        $sqlRef = "
            SELECT
                oee.WorkGroup AS cod_maquina,
                LTRIM(RTRIM(oee.Cod_producto)) AS cod_ref, MAX(oee.Desc_producto) AS desc_ref,
                SUM(oee.Unidades_OK) AS ok, SUM(oee.Unidades_NOK) AS nok,
                SUM(oee.Unidades_Total) AS total, SUM(oee.M) AS mseg,
                SUM(oee.M_OKNOK_TEO) AS MOT, SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC,
                SUM(oee.M_REPRO_TEO) AS MR
            FROM F_his_ct('WORKCENTER','DAY','TURNOS, WO, PRODUCTOS',
                          ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
            WHERE CAST(oee.TimePeriod AS DATE) = ? AND oee.Cod_turno = ? AND oee.WorkGroup IN ($ph)
            GROUP BY oee.WorkGroup, LTRIM(RTRIM(oee.Cod_producto))
            HAVING SUM(oee.Unidades_Total) > 0
        ";
        $rowsRef = fetchAll('mapex', $sqlRef, array_merge([$fecha, $fecha, $fecha, $turno], $codsMaq));

        $codsRef = array_values(array_filter(array_map(fn($r) => (string)$r['cod_ref'], $rowsRef), fn($c) => $c !== ''));
        $sageNom = [];
        if (!empty($codsRef)) {
            try {
                foreach (array_chunk(array_unique($codsRef), 500) as $chunk) {
                    $phS = implode(',', array_fill(0, count($chunk), '?'));
                    foreach (fetchAll('sage',
                        "SELECT LTRIM(RTRIM(CodigoArticulo)) AS c, ReferenciaEdi_ AS edi
                         FROM Articulos WHERE LTRIM(RTRIM(CodigoArticulo)) IN ($phS)", $chunk) as $a)
                        $sageNom[(string)$a['c']] = trim((string)$a['edi']);
                }
            } catch (\Throwable $e) { /* SAGE no disponible */ }
        }

        // Incidencias ya guardadas (Postgres).
        $incPorClave = [];
        try {
            $phPg = implode(',', array_fill(0, count($codsMaq), '?'));
            $incRows = Db::pgFetchAll(
                "SELECT cod_maquina, cod_producto, incidencia
                   FROM oee_incidencia_turno
                  WHERE fecha = ? AND turno = ? AND cod_maquina IN ($phPg)",
                array_merge([$fecha, $turno], $codsMaq)
            );
            foreach ($incRows as $ir) {
                $incPorClave[$ir['cod_maquina'] . '|' . $ir['cod_producto']] = $ir['incidencia'];
            }
        } catch (\Throwable $e) {
            error_log('oee_informe_turno_export_pdf incidencias: ' . $e->getMessage());
        }

        foreach ($rowsRef as $r) {
            $cr = (string)$r['cod_ref'];
            $codMaq = $r['cod_maquina'];
            if (!isset($maquinasBajas[$codMaq])) continue;

            $M = (float)$r['mseg']; $MOT = (float)$r['MOT']; $PP = (float)$r['PP']; $PC = (float)$r['PC'];
            $MR = (float)$r['MR'];
            // Rendimiento de la referencia con la fórmula de la Night Letter (el retrabajo suma al numerador).
            $rend = OeeNL::calc($M, $MOT, 0.0, $PP, $PC, 0.0, $MR)['r'] * 100;

            $maquinasBajas[$codMaq]['referencias'][] = [
                'cod'        => $cr,
                'desc'       => trim((string)($r['desc_ref'] ?: $cr ?: '(sin referencia)')),
                'nom_sage'   => $sageNom[$cr] ?? '',
                'rend'       => round($rend, 1),
                'uds_ok'     => (int)$r['ok'],
                'uds_nok'    => (int)$r['nok'],
                'mseg'       => $M,
                'incidencia' => $incPorClave[$codMaq . '|' . $cr] ?? '',
            ];
        }
        foreach ($maquinasBajas as &$m) {
            usort($m['referencias'], fn($a, $b) => $b['mseg'] <=> $a['mseg']);
        }
        unset($m);
    }

    $turnoNombre = TURNOS_HORARIO[$turno]['nombre'] ?? $turno;
    $fechaFmt = date('d/m/Y', strtotime($fecha));

    // ───── Build HTML ─────
    ob_start();
    ?>
<!DOCTYPE html>
<html lang="es">
<head><meta charset="UTF-8"><style>
    body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 9pt; color: #1a2d4a; }
    h1 { color: #8c181a; font-size: 16pt; margin: 0 0 4pt; }
    .filter-bar { background: #faf5f5; border: 1px solid #d4a0a1; padding: 6pt 8pt; font-size: 9pt; margin-bottom: 12pt; border-radius: 3pt; }
    .filter-bar b { color: #8c181a; }
    .maq-block { margin-bottom: 14pt; page-break-inside: avoid; }
    .maq-head { background: #faf5f5; border: 1px solid #e5c5c6; border-bottom: none; padding: 5pt 8pt; font-size: 11pt; font-weight: bold; border-radius: 3pt 3pt 0 0; }
    .maq-head .oee { color: #c0392b; margin-left: 10pt; }
    .maq-head .kpi { color: #6b7280; font-weight: normal; font-size: 9pt; margin-left: 10pt; }
    table.data { width: 100%; border-collapse: collapse; }
    table.data th { background: #8c181a; color: #fff; padding: 4pt 6pt; font-weight: bold; font-size: 8.5pt; text-align: left; border: 1px solid #6e1213; }
    table.data th.r { text-align: right; }
    table.data td { padding: 4pt 6pt; border: 1px solid #d8d8d8; font-size: 8.5pt; vertical-align: top; }
    table.data td.r { text-align: right; }
    .empty { padding: 20pt; text-align: center; color: #6b7280; }
</style></head>
<body>
<h1>Informe OEE Turno</h1>
<div class="filter-bar">
    <b>Jornada:</b> <?= _itpH($fechaFmt) ?> &nbsp;·&nbsp;
    <b>Turno:</b> <?= _itpH($turnoNombre) ?> &nbsp;·&nbsp;
    <b>Umbral OEE:</b> &lt; <?= _itpH((string)$umbral) ?>%
    <?php if ($operario !== ''): ?> &nbsp;·&nbsp; <b>Operario/Responsable:</b> <?= _itpH($operario) ?><?php endif; ?>
</div>
<?php if (empty($maquinasBajas)): ?>
    <div class="empty">Ninguna máquina por debajo del <?= _itpH((string)$umbral) ?>% de OEE en este turno.</div>
<?php else: foreach ($maquinasBajas as $m): ?>
    <div class="maq-block">
        <div class="maq-head">
            <?= _itpH($m['maquina']) ?>
            <span class="oee">OEE <?= $m['oee'] ?>%</span>
            <span class="kpi">Disponibilidad <?= $m['disponibilidad'] ?>% · Rendimiento <?= $m['rendimiento'] ?>%</span>
        </div>
        <table class="data">
            <colgroup><col style="width:32%"><col style="width:11%"><col style="width:9%"><col style="width:9%"><col style="width:39%"></colgroup>
            <thead><tr><th>Referencia</th><th class="r">Rendimiento</th><th class="r">Pzas OK</th><th class="r">Pzas NOK</th><th>Incidencia / motivo a destacar</th></tr></thead>
            <tbody>
            <?php foreach ($m['referencias'] as $rf): $cod = $rf['nom_sage'] ?: $rf['cod']; ?>
                <tr>
                    <td><?= _itpH($rf['desc']) ?><?php if ($cod !== ''): ?> · <b><?= _itpH((string)$cod) ?></b><?php endif; ?></td>
                    <td class="r"><?= $rf['rend'] ?>%</td>
                    <td class="r"><?= number_format($rf['uds_ok'], 0, ',', '.') ?></td>
                    <td class="r"><?= number_format($rf['uds_nok'], 0, ',', '.') ?></td>
                    <td><?= nl2br(_itpH($rf['incidencia'])) ?: '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endforeach; endif; ?>
</body>
</html>
    <?php
    $html = ob_get_clean();

    // ───── Render via mPDF ─────
    $mpdf = new \Mpdf\Mpdf([
        'mode'          => 'utf-8',
        'format'        => 'A4',
        'margin_left'   => 10,
        'margin_right'  => 10,
        'margin_top'    => 10,
        'margin_bottom' => 12,
        'margin_header' => 0,
        'margin_footer' => 6,
        'tempDir'       => sys_get_temp_dir(),
    ]);
    $mpdf->SetTitle('Informe OEE Turno · ' . $fechaFmt . ' · ' . $turnoNombre);
    $mpdf->SetAuthor('KH Plan Attainment');
    $mpdf->SetFooter('{PAGENO} / {nbpg}');
    $mpdf->WriteHTML($html);

    $stamp = date('Ymd_His');
    $base = "Informe_OEE_Turno_{$fecha}_{$turno}_{$stamp}.pdf";
    while (ob_get_level() > 0) ob_end_clean();
    $mpdf->Output($base, \Mpdf\Output\Destination::DOWNLOAD);
    exit;

} catch (Throwable $e) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Error al exportar PDF: ' . $e->getMessage()]);
    }
    exit;
}
