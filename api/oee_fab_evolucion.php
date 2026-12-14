<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * Evolución OEE de Fabricación: serie diaria de los últimos 7 días
 * con D / R / C / OEE agregados.
 *
 * Acepta cod_maquina opcional para filtrar a una sola máquina.
 * Devuelve también la lista de máquinas disponibles en la ventana
 * para poblar el selector.
 *
 * Criterio Night Letter (lib/OeeNL.php): R = Σ(M_OKNOK_TEO+PCALIDAD+M_REPRO_TEO)/Σ(M+PPERF+PCALIDAD),
 * C = ΣM_OK_TEO/ΣDCALIDAD; cada día solo suman las máquinas con OeeNL::cuenta (M+PNP de la máquina ese
 * día > 900 s y no EXCLUIDAS). Con cod_maquina la serie es la de esa máquina y no se filtra.
 */

function seccionDeDesc(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

// Fórmulas de la Night Letter (lib/OeeNL.php); misma forma de retorno que antes.
function calcDRC(float $M, float $MT, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
                 float $MR = 0.0, ?float $DC = null): array {
    return OeeNL::calcPct($M, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC) + ['M_Teo' => (int)$MT];
}

try {
    $fechaHasta  = getParam('fecha', date('Y-m-d'));
    $turno       = getParam('turno');
    $cod_maquina = getParam('cod_maquina');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaHasta)) jsonError('fecha inválida');
    $fechaDesde = date('Y-m-d', strtotime($fechaHasta . ' -6 days'));

    // --- Serie temporal (7 días) ---
    $whereEvo = [];
    $paramsEvo = [];
    if ($turno && in_array($turno, ['M','T','N'])) {
        $whereEvo[] = "oee.Cod_turno = ?";
        $paramsEvo[] = $turno;
    }
    if ($cod_maquina) {
        $whereEvo[] = "oee.WorkGroup = ?";
        $paramsEvo[] = $cod_maquina;
    }
    $whereEvo[] = "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')";
    $whereEvoSQL = implode(' AND ', $whereEvo);

    // Por día y máquina: el umbral de la Night Letter se evalúa por máquina y día
    $sqlEvo = "
        SELECT
            CAST(oee.TimePeriod AS DATE) AS fecha,
            oee.WorkGroup AS cod_maquina,
            SUM(oee.M) AS M, SUM(oee.M_Teo) AS M_Teo,
            SUM(oee.M_OKNOK_TEO) AS M_OKNOK_TEO, SUM(oee.M_OK_TEO) AS M_OK_TEO,
            SUM(oee.PPERF) AS PPERF, SUM(oee.PCALIDAD) AS PCALIDAD, SUM(oee.PNP) AS PNP,
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO, SUM(oee.DCALIDAD) AS DCALIDAD
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE $whereEvoSQL
        GROUP BY CAST(oee.TimePeriod AS DATE), oee.WorkGroup
        ORDER BY fecha
    ";
    $allParamsEvo = array_merge([$fechaDesde, $fechaHasta], $paramsEvo);
    $evoRows = fetchAll('mapex', $sqlEvo, $allParamsEvo);

    $porDia = [];
    foreach ($evoRows as $r) {
        $M = (float)$r['M']; $PNP = (float)$r['PNP'];
        if (!$cod_maquina && !OeeNL::cuenta($r['cod_maquina'], $M, $PNP)) continue;
        $fechaStr = $r['fecha'] instanceof DateTime ? $r['fecha']->format('Y-m-d') : $r['fecha'];
        $porDia[$fechaStr] ??= ['M'=>0,'MT'=>0,'MOT'=>0,'MOKT'=>0,'PP'=>0,'PC'=>0,'PNP'=>0,'MR'=>0,'DC'=>0];
        $a = &$porDia[$fechaStr];
        $a['M'] += $M; $a['MT'] += (float)$r['M_Teo']; $a['MOT'] += (float)$r['M_OKNOK_TEO'];
        $a['MOKT'] += (float)$r['M_OK_TEO']; $a['PP'] += (float)$r['PPERF']; $a['PC'] += (float)$r['PCALIDAD'];
        $a['PNP'] += $PNP; $a['MR'] += (float)$r['M_REPRO_TEO']; $a['DC'] += (float)$r['DCALIDAD'];
        unset($a);
    }
    ksort($porDia);

    $evolucion = [];
    foreach ($porDia as $fechaStr => $a) {
        if ($a['M'] + $a['PNP'] <= 0) continue; // solo días con tiempo programado
        $drc = calcDRC($a['M'], $a['MT'], $a['MOT'], $a['MOKT'], $a['PP'], $a['PC'], $a['PNP'], $a['MR'], $a['DC']);
        $evolucion[] = array_merge(['fecha' => $fechaStr], $drc);
    }

    // --- Lista de máquinas disponibles en la ventana (sin filtro cod_maquina) ---
    $whereList = [];
    $paramsList = [];
    if ($turno && in_array($turno, ['M','T','N'])) {
        $whereList[] = "oee.Cod_turno = ?";
        $paramsList[] = $turno;
    }
    $whereList[] = "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')";
    $whereListSQL = implode(' AND ', $whereList);
    $sqlList = "
        SELECT
            oee.WorkGroup AS cod_maquina,
            mq.Desc_maquina AS maquina
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE $whereListSQL
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
        ORDER BY mq.Desc_maquina, oee.WorkGroup
    ";
    $listRows = fetchAll('mapex', $sqlList, array_merge([$fechaDesde, $fechaHasta], $paramsList));
    $machines = [];
    $maquinaInfo = null;
    foreach ($listRows as $r) {
        $desc = $r['maquina'] ?: $r['cod_maquina'];
        $sec = seccionDeDesc($desc);
        $machines[] = ['cod_maquina' => $r['cod_maquina'], 'maquina' => $desc, 'seccion' => $sec];
        if ($cod_maquina && $r['cod_maquina'] === $cod_maquina) {
            $maquinaInfo = ['cod_maquina' => $r['cod_maquina'], 'maquina' => $desc, 'seccion' => $sec];
        }
    }

    jsonOk([
        'fecha_desde'  => $fechaDesde,
        'fecha_hasta'  => $fechaHasta,
        'turno'        => $turno ?: null,
        'cod_maquina'  => $cod_maquina ?: null,
        'maquina_info' => $maquinaInfo,
        'evolucion'    => $evolucion,
        'machines'     => $machines,
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
