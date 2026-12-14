<?php
/**
 * API: Plan Attainment global (gauge grande + 4 métricas OEE).
 *
 * Plan Attainment (gauge principal) — réplica de QW (Produccion_Planificacion):
 *   PA = SUM(Unidades_OK producidas) / SUM(Unidades_Planificadas del Excel)
 *   en el rango (fecha_desde..fecha_hasta) × turnos seleccionados.
 *
 * Las 4 métricas secundarias (Disponibilidad / Rendimiento / Calidad / OEE)
 * se calculan desde F_his_ct con el criterio de la Night Letter (lib/OeeNL.php).
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/PanelMetaBuilder.php';
require_once __DIR__ . '/../lib/OeeNL.php';

try {
    // Plan Attainment se mira por día concreto (como QW).
    // Si viene "fecha" (single day), úsalo como rango [fecha, fecha].
    // Compatibilidad hacia atrás: acepta fecha_desde/fecha_hasta si alguien los envía.
    $fecha = getParam('fecha');
    if ($fecha && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
        $fechaDesde = $fecha;
        $fechaHasta = $fecha;
    } else {
        $fechaDesde = getParam('fecha_desde', date('Y-m-d', strtotime('-1 day')));
        $fechaHasta = getParam('fecha_hasta', date('Y-m-d', strtotime('-1 day')));
    }
    $turno = getParam('turno');
    // Filtro opcional por sección (VARILLAS / TROQUELADOS) — usado por el
    // panel unificado de plan_attainment.php cuando el usuario clica una barra
    // del gráfico "Por Sección".
    $seccion = strtoupper((string)getParam('seccion', ''));
    if ($seccion !== '' && !in_array($seccion, ['VARILLAS','TROQUELADOS'], true)) {
        $seccion = '';
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaDesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaHasta)) jsonError('fecha_hasta inválida');

    // ========= Plan Attainment real (prod_ok / plan) =========
    ini_set('memory_limit', '2G');
    $turnosAgg = parseTurnos();          // turnos=M,T,N | turno=M | default M+T+N

    if ($seccion === '') {
        // Sin filtro de sección: totales globales (comportamiento original)
        $agg = PlanAttainmentAgg::rangeTotals($fechaDesde, $fechaHasta, $turnosAgg);
        $planAttainment = $agg['attain_pct'];
    } else {
        // Con filtro: derivamos los totales del desglose por sección
        $bySec = PlanAttainmentAgg::rangeBySeccion($fechaDesde, $fechaHasta, $turnosAgg);
        $row = null;
        foreach ($bySec as $r) {
            if (strtoupper((string)($r['seccion'] ?? '')) === $seccion) { $row = $r; break; }
        }
        $planTot = $row ? (float)$row['plan_total'] : 0.0;
        $prodTot = $row ? (float)$row['prod_total'] : 0.0;
        $attTot  = $row ? (float)$row['attain']     : 0.0;
        $agg = [
            'plan'       => $planTot,
            'prod'       => $prodTot,
            'attain'     => $attTot,
            'attain_pct' => $planTot > 0 ? ($attTot / $planTot) : 0,
        ];
        $planAttainment = $agg['attain_pct'];
    }

    // ========= Métricas OEE (F_his_ct, criterio Night Letter) =========
    $where  = ["CAST(TimePeriod AS DATE) BETWEEN ? AND ?"];
    $params = [$fechaDesde, $fechaHasta];

    // Multi-turno: si turnosAgg es un subconjunto estricto de {M,T,N}, filtramos por IN.
    // Si es todos los productivos (M+T+N), no añadimos filtro (equivale a todos).
    $turnosOEE = array_values(array_intersect($turnosAgg, ['M','T','N']));
    if (count($turnosOEE) > 0 && count($turnosOEE) < 3) {
        $placeholders = implode(',', array_fill(0, count($turnosOEE), '?'));
        $where[] = "Cod_turno IN ($placeholders)";
        $params = array_merge($params, $turnosOEE);
    }
    $where[] = "WorkGroup NOT IN ('Improductivos','AUX000','SOLD5','AUXI1','SOLD4')";
    // Si hay filtro de sección, limitamos también las métricas OEE a las
    // máquinas (WorkGroup) que pertenezcan a esa sección, para que las 4
    // tarjetas Disp/Rend/Cal/OEE queden coherentes con el gauge.
    if ($seccion !== '') {
        $maquinasSec = [];
        foreach (PlanAttainmentAgg::MAQUINA_TO_SECCION as $maq => $sec) {
            if ($sec === $seccion) $maquinasSec[] = $maq;
        }
        if (count($maquinasSec) > 0) {
            $placeholders = implode(',', array_fill(0, count($maquinasSec), '?'));
            $where[] = "WorkGroup IN ($placeholders)";
            $params  = array_merge($params, $maquinasSec);
        } else {
            // Sección sin máquinas: forzamos no resultados
            $where[] = "1 = 0";
        }
    }
    $whereSQL = implode(' AND ', $where);

    // F_his_ct alinea TimePeriod a la fecha de inicio de la ventana (param 16).
    // Usamos día calendario completo [fecha 00:00, fecha 23:59] para que
    // TimePeriod caiga en el rango [fechaDesde, fechaHasta] esperado por el WHERE.
    $startDT = $fechaDesde . ' 00:00:00';
    $endDT   = $fechaHasta . ' 23:59:59';

    // Fórmulas OEE de la Night Letter (lib/OeeNL.php):
    //   DISPONIBILIDAD = ΣM / Σ(M + PNP)
    //   RENDIMIENTO    = Σ(M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO) / Σ(M + PPERF + PCALIDAD)
    //   CALIDAD        = ΣM_OK_TEO / ΣDCALIDAD
    //   OEE            = D × R × C
    $sql = "
        SELECT
            WorkGroup        AS cod,
            SUM(M)           AS M,
            SUM(PNP)         AS PNP,
            SUM(PPERF)       AS PPERF,
            SUM(PCALIDAD)    AS PCALIDAD,
            SUM(M_OK_TEO)    AS M_OK_TEO,
            SUM(M_OKNOK_TEO) AS M_OKNOK_TEO,
            SUM(M_REPRO_TEO) AS M_REPRO_TEO,
            SUM(DCALIDAD)    AS DCALIDAD
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ?, ?, 16)
        WHERE $whereSQL
        GROUP BY WorkGroup
    ";

    $finalParams = array_merge([$startDT, $endDT], $params);
    $rows = fetchAll('mapex', $sql, $finalParams);

    // Criterio Night Letter (lib/OeeNL.php): la consulta va por máquina y aquí solo se suman las
    // máquinas que cuenta la Night Letter en el rango (fuera OeeNL::EXCLUIDAS y M + PNP <= 900 s).
    $M = $PNP = $PPERF = $PCALIDAD = $MOK = $MP = $MR = $DC = 0.0;
    foreach ($rows as $r) {
        $mM = (float)($r['M'] ?? 0); $mPNP = (float)($r['PNP'] ?? 0);
        if (!OeeNL::cuenta(trim((string)($r['cod'] ?? '')), $mM, $mPNP)) continue;
        $M        += $mM;
        $PNP      += $mPNP;
        $PPERF    += (float)($r['PPERF']       ?? 0);
        $PCALIDAD += (float)($r['PCALIDAD']    ?? 0);
        $MOK      += (float)($r['M_OK_TEO']    ?? 0);
        $MP       += (float)($r['M_OKNOK_TEO'] ?? 0);
        $MR       += (float)($r['M_REPRO_TEO'] ?? 0);
        $DC       += (float)($r['DCALIDAD']    ?? 0);
    }
    $nl   = OeeNL::calc($M, $MP, $MOK, $PPERF, $PCALIDAD, $PNP, $MR, $DC);
    $disp = $nl['d'];
    $rend = $nl['r'];
    $cal  = $nl['q'];
    $oee  = $nl['oee'];

    $meta = PanelMetaBuilder::buildPlanProdMeta([
        'panel'      => 'Cumplimiento Global',
        'fechaDesde' => $fechaDesde,
        'fechaHasta' => $fechaHasta,
        'turnos'     => $turnosAgg,
        'whitelist'  => 'Map_FiltroMaquina (DOBL1-11, SOLD1/3/6, TROQ3) — el whitelist oficial de QV',
        'valores'    => [
            'plan'   => $agg['plan'],
            'prod'   => $agg['prod'],
            'attain' => $agg['attain'],
        ],
        'extras' => [
            [
                'titulo' => 'Métricas OEE secundarias (no cruzan Excel)',
                'items'  => [
                    ['label' => 'Fuente',  'value' => 'F_his_ct(\'WORKCENTER\',\'DAY\',\'TURNOS, PRODUCTOS\', …) en MAPEX'],
                    ['label' => 'Fórmula', 'value' => 'Night Letter: Disponibilidad = ΣM/Σ(M+PNP) · Rendimiento = Σ(M_OKNOK_TEO+PCALIDAD+M_REPRO_TEO)/Σ(M+PPERF+PCALIDAD) · Calidad = ΣM_OK_TEO/ΣDCALIDAD · OEE = D×R×C'],
                    ['label' => 'Máquinas', 'value' => 'Solo las que cuenta la Night Letter: fuera ' . implode(', ', OeeNL::EXCLUIDAS) . ' y las de M+PNP ≤ 15 min en el rango'],
                ],
            ],
        ],
    ]);

    jsonOk([
        'plan_attainment' => round($planAttainment * 100, 2),
        'disponibilidad'  => round($disp * 100, 2),
        'calidad'         => round($cal  * 100, 2),
        'rendimiento'     => round($rend * 100, 2),
        'oee'             => round($oee  * 100, 2),
        'meta'  => $meta,
        'debug' => [
            'plan_total' => round($agg['plan'], 0),
            'prod_total' => round($agg['prod'], 0),
            'attain'     => round($agg['attain'], 0),
            'turnos'     => $turnosAgg,
            'desde'      => $fechaDesde,
            'hasta'      => $fechaHasta,
        ]
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
