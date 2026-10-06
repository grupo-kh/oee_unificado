<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';

/**
 * "Revisión de Operaciones" (módulo oculto tras "Rango") — pestaña "Análisis del periodo".
 * Equivalente en vivo de las hojas Panel/Por_maquina/Por_grupo/Paros/Evolucion del Excel
 * de referencia (ver docs/superpowers/specs/2026-10-06-revision-operaciones-oculta-design.md).
 *
 * Todos los ratios son media ponderada por tiempo (razón de sumas de segundos), nunca
 * promedio simple de ratios por fila — igual que el resto del proyecto.
 *
 * Parámetro común: grupo = TODAS | DOBLADO_CNC | SOLDADURA | TERMOCONFORMADO | VARILLAS | TROQUELADOS
 *   (DOBLADO_CNC/SOLDADURA/TERMOCONFORMADO filtran por prefijo de Cod_maquina vía
 *   PlanAttainmentAgg::GRUPO_REUNION_PREFIJOS; VARILLAS/TROQUELADOS filtran por sección vía
 *   PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT; TODAS no filtra).
 *
 * mode=global          → KPIs agregados del periodo+grupo.
 * mode=por_maquina     → una fila por máquina activa + fila 'total'.
 * mode=paros_pareto&base=total|pnp → Pareto de motivos de paro.
 */

const GRUPOS_PERIODO_VALIDOS = ['TODAS', 'DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO', 'VARILLAS', 'TROQUELADOS'];

/** Lista de Cod_maquina de cfg_maquina que pertenecen al $grupo pedido (o todas si TODAS). */
function _codMaquinasDeGrupo(string $grupo): array {
    $rows = fetchAll('mapex', "SELECT Cod_maquina, Desc_maquina FROM cfg_maquina WHERE Activo = 1");
    $out = [];
    foreach ($rows as $r) {
        $cod = (string)$r['Cod_maquina'];
        $desc = (string)($r['Desc_maquina'] ?? '');
        if ($grupo === 'TODAS') { $out[] = $cod; continue; }
        if (in_array($grupo, ['DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO'], true)) {
            if (PlanAttainmentAgg::maquinaEnGrupoReunion($cod) === $grupo) $out[] = $cod;
            continue;
        }
        // VARILLAS / TROQUELADOS: por sección (vía descripción, como el resto del proyecto).
        if ((PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null) === $grupo) $out[] = $cod;
    }
    return $out;
}

/** D/Q/R/OEE a partir de los acumulados de F_his_ct, igual fórmula que el resto del proyecto. */
function _drc(float $M, float $MOKNOKT, float $MOKT, float $PP, float $PC, float $PNP): array {
    $MPNP = $M + $PNP;
    $NPERF = $MOKNOKT + $PP; // unidades a ritmo teórico sobre el tiempo en marcha real
    $d = $MPNP > 0 ? $M / $MPNP : 0.0;
    $q = $NPERF > 0 ? $MOKT / $NPERF : 0.0;
    $r = $M > 0 ? $NPERF / $M : 0.0;
    return ['d' => $d, 'q' => $q, 'r' => $r, 'oee' => $d * $q * $r];
}

try {
    $mode = (string) getParam('mode', 'global');
    $rango = resolverRango(['fdesde_default' => date('Y-m-d'), 'fhasta_default' => date('Y-m-d')]);
    $fdesde = $rango['fdesde'];
    $fhasta = $rango['fhasta'];
    $grupo = strtoupper((string) getParam('grupo', 'TODAS'));
    $umbral = (float) getParam('umbral', 0.9);

    if (!in_array($grupo, GRUPOS_PERIODO_VALIDOS, true)) jsonError('grupo inválido');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) {
        jsonError('fecha_desde/fecha_hasta inválidas');
    }

    $diasPeriodo = $fhasta < $fdesde ? 0 : (strtotime($fhasta) - strtotime($fdesde)) / 86400 + 1;
    $codMaqs = $diasPeriodo > 0 ? _codMaquinasDeGrupo($grupo) : [];

    // Sin días en el rango, o grupo sin ninguna máquina: todo a cero, sin tocar la BD más.
    if ($diasPeriodo <= 0 || empty($codMaqs)) {
        $zero = ['horas_paro' => 0.0, 'pnp' => 0.0, 'pp' => 0.0, 'pct_pnp' => 0.0, 'num_paros' => 0,
                  'd' => 0.0, 'q' => 0.0, 'r' => 0.0, 'oee' => 0.0, 'uds_ok' => 0, 'uds_nok' => 0,
                  'pct_nok' => 0.0, 'uds_hora' => 0.0, 'dias_periodo' => max(0, $diasPeriodo),
                  'horas_paro_dia' => 0.0, 'maquinas_bajo_umbral' => 0,
                  'rango_efectivo' => $rango['etiqueta']];
        if ($mode === 'global') jsonOk($zero);
        if ($mode === 'por_maquina') jsonOk(['maquinas' => [], 'total' => $zero]);
        if ($mode === 'paros_pareto') jsonOk(['paros' => []]);
        if ($mode === 'por_grupo') jsonOk(['grupos' => [], 'total' => $zero]);
        if ($mode === 'evolucion') jsonOk(['dias' => []]);
        jsonError("mode no soportado: '$mode'", 400);
    }

    $ph = implode(',', array_fill(0, count($codMaqs), '?'));

    // ---- Agregado F_his_ct (M, M_Teo, M_OKNOK_TEO, M_OK_TEO, PPERF, PCALIDAD, PNP) por máquina ----
    $sqlCt = "
        SELECT oee.WorkGroup AS cod_maquina, mq.Desc_maquina AS maquina,
               SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.M_OK_TEO) AS MOKT,
               SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC, SUM(oee.PNP) AS PNP_CT,
               SUM(oee.Unidades_OK) AS uds_ok, SUM(oee.Unidades_NOK) AS uds_nok
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE oee.WorkGroup IN ($ph)
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
    ";
    $rowsCt = fetchAll('mapex', $sqlCt, array_merge([$fdesde, $fhasta], $codMaqs));

    // ---- PNP/PP por fila individual de his_prod_paro (Id_TipoparoOEE 1=PNP, 2=PP) ----
    $sqlPp = "
        SELECT mq.Cod_maquina AS cod_maquina,
               SUM(CASE WHEN cp.Id_TipoparoOEE = 1 THEN DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) ELSE 0 END) AS pnp_seg,
               SUM(CASE WHEN cp.Id_TipoparoOEE = 2 THEN DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) ELSE 0 END) AS pp_seg,
               COUNT(*) AS num_paros
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?
          AND mq.Cod_maquina IN ($ph)
          AND hpp.Fecha_fin IS NOT NULL
        GROUP BY mq.Cod_maquina
    ";
    $rowsPp = fetchAll('mapex', $sqlPp, array_merge([$fdesde, $fhasta], $codMaqs));
    $ppByMaq = [];
    foreach ($rowsPp as $r) {
        $ppByMaq[$r['cod_maquina']] = ['pnp' => (float)$r['pnp_seg'], 'pp' => (float)$r['pp_seg'], 'n' => (int)$r['num_paros']];
    }

    $maquinas = [];
    $tot = ['M' => 0.0, 'MOKNOKT' => 0.0, 'MOKT' => 0.0, 'PP' => 0.0, 'PC' => 0.0,
            'pnp' => 0.0, 'pp_seg' => 0.0, 'num_paros' => 0, 'uds_ok' => 0, 'uds_nok' => 0];

    foreach ($rowsCt as $r) {
        $cod = $r['cod_maquina'];
        $pp = $ppByMaq[$cod] ?? ['pnp' => 0.0, 'pp' => 0.0, 'n' => 0];
        $M = (float)$r['M']; $MOKNOKT = (float)$r['MOKNOKT']; $MOKT = (float)$r['MOKT'];
        $PP = (float)$r['PP']; $PC = (float)$r['PC'];
        $drc = _drc($M, $MOKNOKT, $MOKT, $PP, $PC, $pp['pnp']);
        $udsOk = (int)$r['uds_ok']; $udsNok = (int)$r['uds_nok'];
        $horasPnp = $pp['pnp'] / 3600; $horasPp = $pp['pp'] / 3600;
        $horasParo = $horasPnp + $horasPp;
        $maquinas[] = [
            'cod_maquina' => $cod, 'maquina' => $r['maquina'] ?: $cod,
            'num_paros' => $pp['n'], 'horas_paro' => round($horasParo, 2),
            'pnp' => round($horasPnp, 2), 'pp' => round($horasPp, 2),
            'pct_pnp' => $horasParo > 0 ? round($horasPnp / $horasParo, 4) : 0.0,
            'd' => round($drc['d'], 4), 'q' => round($drc['q'], 4), 'r' => round($drc['r'], 4),
            'oee' => round($drc['oee'], 4),
            'uds_ok' => $udsOk, 'uds_nok' => $udsNok,
            'uds_hora' => $M > 0 ? round(($udsOk + $udsNok) / ($M / 3600), 1) : 0.0,
        ];
        $tot['M'] += $M; $tot['MOKNOKT'] += $MOKNOKT; $tot['MOKT'] += $MOKT;
        $tot['PP'] += $PP; $tot['PC'] += $PC;
        $tot['pnp'] += $pp['pnp']; $tot['pp_seg'] += $pp['pp']; $tot['num_paros'] += $pp['n'];
        $tot['uds_ok'] += $udsOk; $tot['uds_nok'] += $udsNok;
    }

    $drcTot = _drc($tot['M'], $tot['MOKNOKT'], $tot['MOKT'], $tot['PP'], $tot['PC'], $tot['pnp']);
    $horasPnpTot = $tot['pnp'] / 3600; $horasPpTot = $tot['pp_seg'] / 3600;
    $horasParoTot = $horasPnpTot + $horasPpTot;
    $maquinasBajoUmbral = count(array_filter($maquinas, fn($m) => $m['r'] < $umbral));
    $totalFila = [
        'horas_paro' => round($horasParoTot, 2), 'pnp' => round($horasPnpTot, 2), 'pp' => round($horasPpTot, 2),
        'pct_pnp' => $horasParoTot > 0 ? round($horasPnpTot / $horasParoTot, 4) : 0.0,
        'num_paros' => $tot['num_paros'],
        'd' => round($drcTot['d'], 4), 'q' => round($drcTot['q'], 4), 'r' => round($drcTot['r'], 4),
        'oee' => round($drcTot['oee'], 4),
        'uds_ok' => $tot['uds_ok'], 'uds_nok' => $tot['uds_nok'],
        'pct_nok' => ($tot['uds_ok'] + $tot['uds_nok']) > 0 ? round($tot['uds_nok'] / ($tot['uds_ok'] + $tot['uds_nok']), 4) : 0.0,
        'uds_hora' => $tot['M'] > 0 ? round(($tot['uds_ok'] + $tot['uds_nok']) / ($tot['M'] / 3600), 1) : 0.0,
        'dias_periodo' => $diasPeriodo,
        'horas_paro_dia' => $diasPeriodo > 0 ? round($horasParoTot / $diasPeriodo, 2) : 0.0,
        'maquinas_bajo_umbral' => $maquinasBajoUmbral,
        'rango_efectivo' => $rango['etiqueta'],
    ];

    if ($mode === 'global') jsonOk($totalFila);
    if ($mode === 'por_maquina') jsonOk(['maquinas' => $maquinas, 'total' => $totalFila]);

    if ($mode === 'paros_pareto') {
        $base = (string) getParam('base', 'total'); // total | pnp
        $tipoOeeFiltro = $base === 'pnp' ? '1' : null;
        $whereTipo = $tipoOeeFiltro !== null ? "AND cp.Id_TipoparoOEE = $tipoOeeFiltro" : '';
        $sqlPareto = "
            SELECT cp.Desc_paro AS motivo,
                   SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos,
                   COUNT(*) AS num_paros
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
            WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?
              AND mq.Cod_maquina IN ($ph)
              AND hpp.Fecha_fin IS NOT NULL
              AND cp.Cod_paro <> 11
              $whereTipo
            GROUP BY cp.Desc_paro
            HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
            ORDER BY segundos DESC
        ";
        $rowsParos = fetchAll('mapex', $sqlPareto, array_merge([$fdesde, $fhasta], $codMaqs));
        $totSeg = array_sum(array_column($rowsParos, 'segundos'));
        $paros = []; $acum = 0.0;
        foreach ($rowsParos as $r) {
            $seg = (int)$r['segundos'];
            $pct = $totSeg > 0 ? $seg / $totSeg : 0.0;
            $acum += $pct;
            $paros[] = [
                'motivo' => $r['motivo'] ?: '(sin nombre)', 'horas' => round($seg / 3600, 2),
                'num_paros' => (int)$r['num_paros'], 'pct' => round($pct, 4),
                'pct_acum' => round(min($acum, 1.0), 4),
            ];
        }
        jsonOk(['paros' => $paros]);
    }

    if ($mode === 'por_grupo') {
        $gruposLista = ['DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO', 'VARILLAS', 'TROQUELADOS'];
        $grupos = [];
        $totG = ['M' => 0.0, 'MOKNOKT' => 0.0, 'MOKT' => 0.0, 'PP' => 0.0, 'PC' => 0.0,
                 'pnp' => 0.0, 'pp_seg' => 0.0, 'num_paros' => 0, 'uds_ok' => 0, 'uds_nok' => 0];
        foreach ($gruposLista as $g) {
            $codMaqsG = _codMaquinasDeGrupo($g);
            if (empty($codMaqsG)) continue;
            $phG = implode(',', array_fill(0, count($codMaqsG), '?'));
            $rowsCtG = fetchAll('mapex', "
                SELECT SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.M_OK_TEO) AS MOKT,
                       SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC,
                       SUM(oee.Unidades_OK) AS uds_ok, SUM(oee.Unidades_NOK) AS uds_nok
                FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
                WHERE oee.WorkGroup IN ($phG)
            ", array_merge([$fdesde, $fhasta], $codMaqsG));
            $rowsPpG = fetchAll('mapex', "
                SELECT SUM(CASE WHEN cp.Id_TipoparoOEE = 1 THEN DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) ELSE 0 END) AS pnp_seg,
                       SUM(CASE WHEN cp.Id_TipoparoOEE = 2 THEN DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) ELSE 0 END) AS pp_seg,
                       COUNT(*) AS num_paros
                FROM his_prod_paro hpp
                INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
                INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
                INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
                WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND mq.Cod_maquina IN ($phG)
                  AND hpp.Fecha_fin IS NOT NULL
            ", array_merge([$fdesde, $fhasta], $codMaqsG));
            $M = (float)($rowsCtG[0]['M'] ?? 0); $MOKNOKT = (float)($rowsCtG[0]['MOKNOKT'] ?? 0);
            $MOKT = (float)($rowsCtG[0]['MOKT'] ?? 0); $PP = (float)($rowsCtG[0]['PP'] ?? 0);
            $PC = (float)($rowsCtG[0]['PC'] ?? 0);
            $udsOk = (int)($rowsCtG[0]['uds_ok'] ?? 0); $udsNok = (int)($rowsCtG[0]['uds_nok'] ?? 0);
            $pnpSeg = (float)($rowsPpG[0]['pnp_seg'] ?? 0); $ppSeg = (float)($rowsPpG[0]['pp_seg'] ?? 0);
            $numParos = (int)($rowsPpG[0]['num_paros'] ?? 0);
            if ($M + $pnpSeg <= 0) continue; // grupo sin actividad en el periodo
            $drcG = _drc($M, $MOKNOKT, $MOKT, $PP, $PC, $pnpSeg);
            $horasPnpG = $pnpSeg / 3600; $horasPpG = $ppSeg / 3600; $horasParoG = $horasPnpG + $horasPpG;
            $grupos[] = [
                'grupo' => $g, 'horas_paro' => round($horasParoG, 2), 'pnp' => round($horasPnpG, 2),
                'pp' => round($horasPpG, 2), 'pct_pnp' => $horasParoG > 0 ? round($horasPnpG / $horasParoG, 4) : 0.0,
                'num_paros' => $numParos, 'd' => round($drcG['d'], 4), 'q' => round($drcG['q'], 4),
                'r' => round($drcG['r'], 4), 'oee' => round($drcG['oee'], 4),
                'uds_ok' => $udsOk, 'uds_nok' => $udsNok,
                'uds_hora' => $M > 0 ? round(($udsOk + $udsNok) / ($M / 3600), 1) : 0.0,
            ];
            $totG['M'] += $M; $totG['MOKNOKT'] += $MOKNOKT; $totG['MOKT'] += $MOKT;
            $totG['PP'] += $PP; $totG['PC'] += $PC; $totG['pnp'] += $pnpSeg; $totG['pp_seg'] += $ppSeg;
            $totG['num_paros'] += $numParos; $totG['uds_ok'] += $udsOk; $totG['uds_nok'] += $udsNok;
        }
        $drcTotG = _drc($totG['M'], $totG['MOKNOKT'], $totG['MOKT'], $totG['PP'], $totG['PC'], $totG['pnp']);
        $horasPnpTotG = $totG['pnp'] / 3600; $horasPpTotG = $totG['pp_seg'] / 3600; $horasParoTotG = $horasPnpTotG + $horasPpTotG;
        jsonOk(['grupos' => $grupos, 'total' => [
            'horas_paro' => round($horasParoTotG, 2), 'pnp' => round($horasPnpTotG, 2), 'pp' => round($horasPpTotG, 2),
            'pct_pnp' => $horasParoTotG > 0 ? round($horasPnpTotG / $horasParoTotG, 4) : 0.0,
            'num_paros' => $totG['num_paros'], 'd' => round($drcTotG['d'], 4), 'q' => round($drcTotG['q'], 4),
            'r' => round($drcTotG['r'], 4), 'oee' => round($drcTotG['oee'], 4),
            'uds_ok' => $totG['uds_ok'], 'uds_nok' => $totG['uds_nok'],
            'uds_hora' => $totG['M'] > 0 ? round(($totG['uds_ok'] + $totG['uds_nok']) / ($totG['M'] / 3600), 1) : 0.0,
        ]]);
    }

    if ($mode === 'evolucion') {
        $dias = [];
        $cursor = $fdesde;
        while ($cursor <= $fhasta) {
            $codMaqsDia = $codMaqs; // mismo grupo para todos los días
            $phD = implode(',', array_fill(0, count($codMaqsDia), '?'));
            $rowCt = fetchAll('mapex', "
                SELECT SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.M_OK_TEO) AS MOKT,
                       SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC
                FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
                WHERE oee.WorkGroup IN ($phD)
            ", array_merge([$cursor, $cursor], $codMaqsDia));
            $rowPp = fetchAll('mapex', "
                SELECT SUM(CASE WHEN cp.Id_TipoparoOEE = 1 THEN DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) ELSE 0 END) AS pnp_seg,
                       SUM(CASE WHEN cp.Id_TipoparoOEE = 2 THEN DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) ELSE 0 END) AS pp_seg
                FROM his_prod_paro hpp
                INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
                INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
                INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
                WHERE CAST(hp.Dia_productivo AS DATE) = ? AND mq.Cod_maquina IN ($phD)
                  AND hpp.Fecha_fin IS NOT NULL
            ", array_merge([$cursor], $codMaqsDia));
            $M = (float)($rowCt[0]['M'] ?? 0); $MOKNOKT = (float)($rowCt[0]['MOKNOKT'] ?? 0);
            $MOKT = (float)($rowCt[0]['MOKT'] ?? 0); $PP = (float)($rowCt[0]['PP'] ?? 0); $PC = (float)($rowCt[0]['PC'] ?? 0);
            $pnpSeg = (float)($rowPp[0]['pnp_seg'] ?? 0); $ppSeg = (float)($rowPp[0]['pp_seg'] ?? 0);
            $drcD = _drc($M, $MOKNOKT, $MOKT, $PP, $PC, $pnpSeg);
            $dias[] = [
                'fecha' => $cursor, 'horas_paro' => round(($pnpSeg + $ppSeg) / 3600, 2),
                'd' => round($drcD['d'], 4), 'q' => round($drcD['q'], 4),
                'r' => round($drcD['r'], 4), 'oee' => round($drcD['oee'], 4),
            ];
            $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
        }
        jsonOk(['dias' => $dias]);
    }

    jsonError("mode no soportado: '$mode'", 400);
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
