<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * Calidad global + por sección.
 * Acepta filtros opcionales:
 *   - cod_maquina (WorkGroup)
 *   - cod_articulo (Cod_producto)
 *
 * Fórmula (criterio Night Letter, lib/OeeNL.php):
 *   C = ΣM_OK_TEO / ΣDCALIDAD      (DCALIDAD = M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO)
 * El global y las secciones solo suman las máquinas que cuenta la Night Letter
 * (OeeNL::cuenta: fuera OeeNL::EXCLUIDAS y las de M + PNP <= 900 s). Con cod_maquina
 * es el detalle de esa máquina y se muestra siempre.
 */

function seccionDeDesc(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

function calcC(float $MOKT, float $MOT, float $PC, float $MR = 0.0, ?float $DC = null): float {
    // Delegado en OeeNL (Q = M_OK_TEO / DCALIDAD)
    return OeeNL::calc(0.0, $MOT, $MOKT, 0.0, $PC, 0.0, $MR, $DC)['q'] * 100;
}

try {
    $fecha        = getParam('fecha', date('Y-m-d'));
    $turno        = getParam('turno');
    $cod_maquina  = getParam('cod_maquina');
    $cod_articulo = getParam('cod_articulo');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida');

    $whereCommon = ["CAST(oee.TimePeriod AS DATE) = ?"];
    $paramsCommon = [$fecha];
    if ($turno && in_array($turno, ['M','T','N'])) {
        $whereCommon[] = "oee.Cod_turno = ?";
        $paramsCommon[] = $turno;
    }
    $whereCommon[] = "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')";

    // --- Datos filtrados ---
    $whereData = $whereCommon;
    $paramsData = $paramsCommon;
    if ($cod_maquina)  { $whereData[] = "oee.WorkGroup = ?";    $paramsData[] = $cod_maquina; }
    if ($cod_articulo) { $whereData[] = "oee.Cod_producto = ?"; $paramsData[] = $cod_articulo; }
    $whereDataSQL = implode(' AND ', $whereData);

    $sqlData = "
        SELECT
            oee.WorkGroup AS cod_maquina,
            mq.Desc_maquina AS maquina,
            SUM(oee.M_OK_TEO) AS M_OK_TEO,
            SUM(oee.M_OKNOK_TEO) AS M_OKNOK_TEO,
            SUM(oee.PCALIDAD) AS PCALIDAD,
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO, SUM(oee.DCALIDAD) AS DCALIDAD,
            SUM(oee.M) AS M, SUM(oee.PNP) AS PNP
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE $whereDataSQL
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M_OKNOK_TEO) + SUM(oee.PCALIDAD) + SUM(oee.M_REPRO_TEO) > 0
    ";
    $rowsData = fetchAll('mapex', $sqlData, array_merge([$fecha, $fecha], $paramsData));

    $cero = ['MOKT' => 0.0, 'MOT' => 0.0, 'PC' => 0.0, 'MR' => 0.0, 'DC' => 0.0, 'maquinas' => 0];
    $globalAcc = $cero;
    $secAcc = [];
    $maqInfo = null;
    foreach ($rowsData as $r) {
        $MOKT = (float)$r['M_OK_TEO']; $MOT = (float)$r['M_OKNOK_TEO']; $PC = (float)$r['PCALIDAD'];
        $MR = (float)$r['M_REPRO_TEO']; $DC = (float)$r['DCALIDAD'];
        $sec = seccionDeDesc($r['maquina']);
        if ($cod_maquina && $r['cod_maquina'] === $cod_maquina) {
            $maqInfo = ['cod_maquina' => $r['cod_maquina'], 'maquina' => $r['maquina'], 'seccion' => $sec];
        }
        // En los totales solo suman las máquinas de la Night Letter (salvo detalle de una máquina)
        if (!$cod_maquina && !OeeNL::cuenta($r['cod_maquina'], (float)$r['M'], (float)$r['PNP'])) continue;
        $globalAcc['MOKT'] += $MOKT; $globalAcc['MOT'] += $MOT;
        $globalAcc['PC'] += $PC; $globalAcc['MR'] += $MR; $globalAcc['DC'] += $DC; $globalAcc['maquinas']++;
        if ($sec) {
            if (!isset($secAcc[$sec])) $secAcc[$sec] = $cero;
            $secAcc[$sec]['MOKT'] += $MOKT; $secAcc[$sec]['MOT'] += $MOT;
            $secAcc[$sec]['PC'] += $PC; $secAcc[$sec]['MR'] += $MR; $secAcc[$sec]['DC'] += $DC;
            $secAcc[$sec]['maquinas']++;
        }
    }

    $global = [
        'calidad'   => round(calcC($globalAcc['MOKT'], $globalAcc['MOT'], $globalAcc['PC'], $globalAcc['MR'], $globalAcc['DC']), 2),
        'MOKT_seg'  => round($globalAcc['MOKT']),
        'MOT_seg'   => round($globalAcc['MOT']),
        'PC_seg'    => round($globalAcc['PC']),
        'MR_seg'    => round($globalAcc['MR']),
        'DC_seg'    => round($globalAcc['DC']),
        'maquinas'  => $globalAcc['maquinas'],
    ];
    $secciones = [];
    foreach (['VARILLAS','TROQUELADOS'] as $sec) {
        if (!isset($secAcc[$sec])) {
            $secciones[] = ['seccion' => $sec, 'calidad' => 0, 'MOKT_seg' => 0, 'MOT_seg' => 0, 'PC_seg' => 0,
                            'MR_seg' => 0, 'DC_seg' => 0, 'maquinas' => 0];
            continue;
        }
        $a = $secAcc[$sec];
        $secciones[] = [
            'seccion'  => $sec,
            'calidad'  => round(calcC($a['MOKT'], $a['MOT'], $a['PC'], $a['MR'], $a['DC']), 2),
            'MOKT_seg' => round($a['MOKT']),
            'MOT_seg'  => round($a['MOT']),
            'PC_seg'   => round($a['PC']),
            'MR_seg'   => round($a['MR']),
            'DC_seg'   => round($a['DC']),
            'maquinas' => $a['maquinas'],
        ];
    }

    // --- Lista de máquinas (respeta cod_articulo) ---
    $whereM  = $whereCommon;
    $paramsM = $paramsCommon;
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
    $rowsM = fetchAll('mapex', $sqlM, array_merge([$fecha, $fecha], $paramsM));
    $machines = [];
    foreach ($rowsM as $r) {
        $desc = $r['maquina'] ?: $r['cod_maquina'];
        $machines[] = ['cod_maquina' => $r['cod_maquina'], 'maquina' => $desc, 'seccion' => seccionDeDesc($desc)];
    }

    // --- Lista de artículos (respeta cod_maquina) ---
    $whereA  = $whereCommon;
    $paramsA = $paramsCommon;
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
    $rowsA = fetchAll('mapex', $sqlA, array_merge([$fecha, $fecha], $paramsA));
    $articles = [];
    $artInfo = null;
    foreach ($rowsA as $r) {
        $articles[] = ['cod_articulo' => $r['cod_articulo'], 'desc_articulo' => $r['desc_articulo'] ?? ''];
        if ($cod_articulo && $r['cod_articulo'] === $cod_articulo) {
            $artInfo = ['cod_articulo' => $r['cod_articulo'], 'desc_articulo' => $r['desc_articulo'] ?? ''];
        }
    }

    jsonOk([
        'fecha'         => $fecha,
        'turno'         => $turno ?: null,
        'cod_maquina'   => $cod_maquina ?: null,
        'cod_articulo'  => $cod_articulo ?: null,
        'maquina_info'  => $maqInfo,
        'articulo_info' => $artInfo,
        'global'        => $global,
        'secciones'     => $secciones,
        'machines'      => $machines,
        'articles'      => $articles,
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
