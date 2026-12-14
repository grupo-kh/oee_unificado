<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * Evolución de la Calidad: serie diaria de los últimos 8 días.
 * Filtros opcionales: cod_maquina, cod_articulo.
 *
 * Criterio Night Letter (lib/OeeNL.php):
 *   C = ΣM_OK_TEO / ΣDCALIDAD      (DCALIDAD = M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO)
 * Cada día solo suman las máquinas que cuenta la Night Letter ese día (OeeNL::cuenta:
 * fuera OeeNL::EXCLUIDAS y las de M + PNP <= 900 s en el día). Con cod_maquina es la
 * evolución de esa máquina y se muestra siempre.
 */

function seccionDeDesc(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

try {
    $fechaHasta   = getParam('fecha', date('Y-m-d'));
    $turno        = getParam('turno');
    $cod_maquina  = getParam('cod_maquina');
    $cod_articulo = getParam('cod_articulo');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaHasta)) jsonError('fecha inválida');
    $fechaDesde = date('Y-m-d', strtotime($fechaHasta . ' -7 days'));

    $whereCommon = [];
    $paramsCommon = [];
    if ($turno && in_array($turno, ['M','T','N'])) {
        $whereCommon[] = "oee.Cod_turno = ?";
        $paramsCommon[] = $turno;
    }
    $whereCommon[] = "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')";

    $whereEvo = $whereCommon;
    $paramsEvo = $paramsCommon;
    if ($cod_maquina)  { $whereEvo[] = "oee.WorkGroup = ?";    $paramsEvo[] = $cod_maquina; }
    if ($cod_articulo) { $whereEvo[] = "oee.Cod_producto = ?"; $paramsEvo[] = $cod_articulo; }

    // Por día y máquina, para aplicar OeeNL::cuenta por máquina y día
    $sqlEvo = "
        SELECT
            CAST(oee.TimePeriod AS DATE) AS fecha,
            oee.WorkGroup AS cod_maquina,
            SUM(oee.M_OK_TEO) AS M_OK_TEO,
            SUM(oee.M_OKNOK_TEO) AS M_OKNOK_TEO,
            SUM(oee.PCALIDAD) AS PCALIDAD,
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO, SUM(oee.DCALIDAD) AS DCALIDAD,
            SUM(oee.M) AS M, SUM(oee.PNP) AS PNP
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE " . implode(' AND ', $whereEvo) . "
        GROUP BY CAST(oee.TimePeriod AS DATE), oee.WorkGroup
        ORDER BY fecha
    ";
    $rowsEvo = fetchAll('mapex', $sqlEvo, array_merge([$fechaDesde, $fechaHasta], $paramsEvo));

    $diaAcc = [];
    foreach ($rowsEvo as $r) {
        if (!$cod_maquina && !OeeNL::cuenta($r['cod_maquina'], (float)$r['M'], (float)$r['PNP'])) continue;
        $fechaStr = $r['fecha'] instanceof DateTime ? $r['fecha']->format('Y-m-d') : $r['fecha'];
        $diaAcc[$fechaStr] ??= ['MOKT' => 0.0, 'MOT' => 0.0, 'PC' => 0.0, 'MR' => 0.0, 'DC' => 0.0];
        $diaAcc[$fechaStr]['MOKT'] += (float)$r['M_OK_TEO'];
        $diaAcc[$fechaStr]['MOT']  += (float)$r['M_OKNOK_TEO'];
        $diaAcc[$fechaStr]['PC']   += (float)$r['PCALIDAD'];
        $diaAcc[$fechaStr]['MR']   += (float)$r['M_REPRO_TEO'];
        $diaAcc[$fechaStr]['DC']   += (float)$r['DCALIDAD'];
    }
    ksort($diaAcc);

    $evolucion = [];
    foreach ($diaAcc as $fechaStr => $a) {
        if ($a['DC'] <= 0) continue;
        $evolucion[] = [
            'fecha'    => $fechaStr,
            'calidad'  => round(OeeNL::calc(0.0, $a['MOT'], $a['MOKT'], 0.0, $a['PC'], 0.0, $a['MR'], $a['DC'])['q'] * 100, 2),
            'MOKT_seg' => round($a['MOKT']),
            'MOT_seg'  => round($a['MOT']),
            'PC_seg'   => round($a['PC']),
            'MR_seg'   => round($a['MR']),
            'DC_seg'   => round($a['DC']),
        ];
    }

    // Lista de máquinas
    $whereM = $whereCommon; $paramsM = $paramsCommon;
    if ($cod_articulo) { $whereM[] = "oee.Cod_producto = ?"; $paramsM[] = $cod_articulo; }
    $sqlM = "
        SELECT oee.WorkGroup AS cod_maquina, mq.Desc_maquina AS maquina
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE " . implode(' AND ', $whereM) . "
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M_OKNOK_TEO) + SUM(oee.PCALIDAD) > 0
        ORDER BY mq.Desc_maquina, oee.WorkGroup
    ";
    $rowsM = fetchAll('mapex', $sqlM, array_merge([$fechaDesde, $fechaHasta], $paramsM));
    $machines = [];
    $maqInfo = null;
    foreach ($rowsM as $r) {
        $desc = $r['maquina'] ?: $r['cod_maquina'];
        $sec = seccionDeDesc($desc);
        $machines[] = ['cod_maquina' => $r['cod_maquina'], 'maquina' => $desc, 'seccion' => $sec];
        if ($cod_maquina && $r['cod_maquina'] === $cod_maquina) {
            $maqInfo = ['cod_maquina' => $r['cod_maquina'], 'maquina' => $desc, 'seccion' => $sec];
        }
    }

    // Lista de artículos
    $whereA = $whereCommon; $paramsA = $paramsCommon;
    if ($cod_maquina) { $whereA[] = "oee.WorkGroup = ?"; $paramsA[] = $cod_maquina; }
    $whereA[] = "oee.Cod_producto IS NOT NULL";
    $whereA[] = "oee.Cod_producto <> '--'";
    $sqlA = "
        SELECT oee.Cod_producto AS cod_articulo, MAX(oee.Desc_producto) AS desc_articulo
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE " . implode(' AND ', $whereA) . "
        GROUP BY oee.Cod_producto
        HAVING SUM(oee.M_OKNOK_TEO) + SUM(oee.PCALIDAD) > 0
        ORDER BY oee.Cod_producto
    ";
    $rowsA = fetchAll('mapex', $sqlA, array_merge([$fechaDesde, $fechaHasta], $paramsA));
    $articles = [];
    $artInfo = null;
    foreach ($rowsA as $r) {
        $articles[] = ['cod_articulo' => $r['cod_articulo'], 'desc_articulo' => $r['desc_articulo'] ?? ''];
        if ($cod_articulo && $r['cod_articulo'] === $cod_articulo) {
            $artInfo = ['cod_articulo' => $r['cod_articulo'], 'desc_articulo' => $r['desc_articulo'] ?? ''];
        }
    }

    jsonOk([
        'fecha_desde'   => $fechaDesde,
        'fecha_hasta'   => $fechaHasta,
        'turno'         => $turno ?: null,
        'cod_maquina'   => $cod_maquina ?: null,
        'cod_articulo'  => $cod_articulo ?: null,
        'maquina_info'  => $maqInfo,
        'articulo_info' => $artInfo,
        'evolucion'     => $evolucion,
        'machines'      => $machines,
        'articles'      => $articles,
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
