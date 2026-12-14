<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * OEE FAB por Máquina (Night Letter – panel derecho).
 * Fuente: F_his_ct. WorkGroup = Cod_maquina; traducimos a Desc_maquina para mostrar.
 *
 * Fórmulas de la Night Letter (lib/OeeNL.php):
 *   D = M / (M + PNP)
 *   R = (M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO) / (M + PPERF + PCALIDAD)
 *   C = M_OK_TEO / DCALIDAD
 *   OEE = D × R × C
 * Se listan todas las máquinas; computa_nl / motivo_nl indican si suman en los totales de la Night Letter.
 *
 * Filtro: turno (M/T/N) opcional; día único (fecha productiva).
 */

try {
    $fecha = getParam('fecha', date('Y-m-d'));
    $turno = getParam('turno');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida');

    $where  = ["CAST(oee.TimePeriod AS DATE) = ?"];
    $params = [$fecha];

    if ($turno && in_array($turno, ['M','T','N'])) {
        $where[] = "oee.Cod_turno = ?";
        $params[] = $turno;
    }
    // Excluir workgroups administrativos
    $where[] = "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')";
    $whereSQL = implode(' AND ', $where);

    $sql = "
        WITH agg AS (
            SELECT
                oee.WorkGroup AS cod_maquina,
                SUM(oee.M)            AS M,
                SUM(oee.M_Teo)        AS M_Teo,
                SUM(oee.M_OKNOK_TEO)  AS M_OKNOK_TEO,
                SUM(oee.M_OK_TEO)     AS M_OK_TEO,
                SUM(oee.PPERF)        AS PPERF,
                SUM(oee.PCALIDAD)     AS PCALIDAD,
                SUM(oee.PNP)          AS PNP,
                SUM(oee.M_REPRO_TEO)  AS M_REPRO_TEO,
                SUM(oee.DCALIDAD)     AS DCALIDAD
            FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                          ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
            WHERE $whereSQL
            GROUP BY oee.WorkGroup
        )
        SELECT
            a.cod_maquina,
            mq.Desc_maquina AS maquina,
            a.M, a.M_Teo, a.M_OKNOK_TEO, a.M_OK_TEO,
            a.PPERF, a.PCALIDAD, a.PNP, a.M_REPRO_TEO, a.DCALIDAD
        FROM agg a
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = a.cod_maquina
        WHERE a.M + a.PNP > 0   -- solo máquinas con tiempo programado
    ";

    $allParams = array_merge([$fecha, $fecha], $params);
    $rows = fetchAll('mapex', $sql, $allParams);

    $out = [];
    foreach ($rows as $r) {
        $M    = (float)$r['M'];
        $MT   = (float)$r['M_Teo'];
        $MOT  = (float)$r['M_OKNOK_TEO'];
        $MOKT = (float)$r['M_OK_TEO'];
        $PP   = (float)$r['PPERF'];
        $PC   = (float)$r['PCALIDAD'];
        $PNP  = (float)$r['PNP'];

        $drc = OeeNL::calcPct($M, $MOT, $MOKT, $PP, $PC, $PNP, (float)$r['M_REPRO_TEO'], (float)$r['DCALIDAD']);
        $motivo = OeeNL::motivoFuera($r['cod_maquina'], $M, $PNP);

        $out[] = [
            'cod_maquina'   => $r['cod_maquina'],
            'maquina'       => $r['maquina'] ?: $r['cod_maquina'],
            'disponibilidad'=> $drc['disponibilidad'],
            'rendimiento'   => $drc['rendimiento'],
            'calidad'       => $drc['calidad'],
            'oee'           => $drc['oee'],
            'M_Teo'         => (int)$MT,
            'computa_nl'    => $motivo === null,
            'motivo_nl'     => $motivo,
        ];
    }

    // Orden por OEE ascendente (igual que QV: peores a la izquierda, mejores a la derecha)
    usort($out, fn($a, $b) => $a['oee'] <=> $b['oee']);

    jsonOk($out);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
