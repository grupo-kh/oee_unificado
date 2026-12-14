<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * Vista OEE unificada con filtros en cascada.
 *
 * Parámetros (ver resolverRango en includes/helpers.php):
 *   - modo (jornada|rango)      default: jornada
 *   - fecha_desde (YYYY-MM-DD)  jornada; default: hoy
 *   - fecha_hasta (YYYY-MM-DD)  jornada; default: hoy
 *   - desde_dt / hasta_dt       modo rango: 'YYYY-MM-DD HH:MM', rango continuo (hasta exclusivo)
 *   - turnos[] (M|T|N)          opcional; si vacío → todos los turnos
 *   - hora_desde / hora_hasta   legado (franja diaria); solo si no llega `modo`
 *
 * Cálculo del OEE según el filtro temporal:
 *   - modo jornada, o modo rango alineado a jornadas completas (extremos a las 22:30):
 *     F_his_ct por día (exacto; F_his_ct ya agrupa por jornada).
 *   - modo rango NO alineado: F_his_ct no desglosa por hora, así que las magnitudes se
 *     recalculan desde his_prod/his_prod_paro (OeeHorario) recortando por Fecha_ini
 *     (calculo='recalculo').
 *   - franja diaria legado: OeeHorario con hora_desde/hora_hasta (como hasta ahora;
 *     también calculo='recalculo').
 *
 * Fórmulas: criterio de la Night Letter de QlikView (lib/OeeNL.php):
 *   D = ΣM / Σ(M + PNP)
 *   R = Σ(M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO) / Σ(M + PPERF + PCALIDAD)
 *   C = ΣM_OK_TEO / ΣDCALIDAD          (DCALIDAD = M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO)
 *   OEE = D × R × C
 * En el recálculo (OeeHorario) no hay M_REPRO_TEO/DCALIDAD: MR = 0 y DC = M_OKNOK_TEO + PCALIDAD.
 * Global y secciones solo suman las máquinas que cuenta la Night Letter (OeeNL::cuenta: fuera
 * OeeNL::EXCLUIDAS y las de M + PNP <= 900 s en el periodo); 'maquinas' cuenta esas mismas.
 * La lista global.maquinas_activas sigue con todas las máquinas activas, con computa_nl/motivo_nl.
 *
 * Devuelve:
 *   - global: { disponibilidad, rendimiento, calidad, oee, M_Teo, maquinas }
 *   - secciones: [{ seccion, D, R, C, OEE, maquinas }, …]  (VARILLAS, TROQUELADOS, OTROS si aplica)
 */

function _seccionDeDesc(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

// D/R/C/OEE en % (2 decimales) con las fórmulas de la Night Letter (lib/OeeNL.php).
function _calcDRC(float $M, float $MT, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
                  float $MR = 0.0, ?float $DC = null): array {
    return OeeNL::calcPct($M, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC) + ['M_Teo' => (int)$MT];
}

try {
    $hoy   = date('Y-m-d');
    // Filtro temporal unificado (modo jornada por defecto / modo rango continuo).
    // $fdesde/$fhasta son siempre las jornadas cubiertas, que es lo que entienden
    // F_his_ct y Dia_productivo; el rango datetime exacto va en desde_dt/hasta_dt.
    $rango  = resolverRango(['fdesde_default' => $hoy, 'fhasta_default' => $hoy]);
    $fdesde = $rango['fdesde'];
    $fhasta = $rango['fhasta'];

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');
    if ($fdesde > $fhasta) jsonError('fecha_desde no puede ser posterior a fecha_hasta');

    // turnos[]: CSV o array, ya normalizado a ['M','T','N'] (vacío = todos). Se aplica
    // también en modo rango (opcional) sobre ct.Cod_turno / oee.Cod_turno.
    $turnos = $rango['turnos'];

    // secciones: selección múltiple (CSV 'VARILLAS,TROQUELADOS'). Array vacío = todas (sin
    // filtro) SOLO si el parámetro no llegó o llegó vacío/'TODAS'; si llegó con un valor que
    // se sanitizó a "ninguna" (p.ej. checks Varillas/Troquelados desmarcados desde el
    // frontend, con Soldadoras como único filtro), NO son "todas" — ver seccionEsTodas().
    $secciones_in = parseSecciones();
    $todasSec_in  = empty($secciones_in) && seccionEsTodas();
    // grupo=SOLDADORAS: subgrupo de máquinas, independiente de la sección (?grupo=SOLDADORAS).
    $grupo_in = parseGrupoMaquina($secciones_in, $todasSec_in);

    // excl: máquinas (cod_maquina) excluidas del análisis (filtro global)
    $excl = getListParam('excl');

    // Filtro por horas (franja diaria, legado; vacío cuando llega `modo`): si está
    // activo, las 4 métricas se recalculan desde tablas base (aproximado pero
    // comparable entre franjas); si no, F_his_ct por día.
    $horaDesde = $rango['hora_desde'];
    $horaHasta = $rango['hora_hasta'];
    $filtroHoras = ($horaDesde !== '' && $horaHasta !== '' && $horaDesde !== $horaHasta);
    // Modo rango con extremos que no coinciden con jornadas completas: F_his_ct no
    // sirve (solo agrega por jornada) y hay que recalcular desde tablas base.
    $rangoParcial = ($rango['modo'] === 'rango' && !$rango['alineado']);

    // ───── WHERE base ─────
    $where  = [
        "CAST(oee.TimePeriod AS DATE) BETWEEN ? AND ?",
        "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')",
    ];
    $params = [$fdesde, $fhasta];

    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "oee.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    if (!empty($excl)) {
        $ph = implode(',', array_fill(0, count($excl), '?'));
        $where[] = "oee.WorkGroup NOT IN ($ph)";
        $params = array_merge($params, $excl);
    }
    $whereSQL = implode(' AND ', $where);

    // Query agregada por máquina (luego separamos por sección en PHP)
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
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO,
            SUM(oee.DCALIDAD)    AS DCALIDAD,
            SUM(oee.PNP)         AS PNP
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE $whereSQL
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
    ";
    if ($rangoParcial) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        // Recálculo sobre el rango continuo [desde_dt, hasta_dt) recortando por
        // Fecha_ini; mismas columnas que F_his_ct, así el resto del endpoint no cambia.
        // Se marca 'recalculo' para que el front avise de que las cifras no salen de F_his_ct.
        $rango['calculo'] = 'recalculo';
        $rows = OeeHorario::magnitudesPorClave($fdesde, $fhasta, '', '', $turnos, $excl, 'maquina',
                                               [$rango['desde_dt'], $rango['hasta_dt']]);
        // OJO: OeeHorario devuelve también las máquinas cuyo único registro en el tramo es
        // un turno CERRADA (M=0 y PNP=CERRADA), que F_his_ct no lista. El criterio de
        // "máquina activa" se aplica en el bucle de abajo, DESPUÉS de restar CERRADA del
        // PNP; filtrarlo aquí sobre el PNP bruto las dejaría pasar como activas con OEE=0.
    } elseif ($filtroHoras) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        // Recálculo por franja horaria; devuelve las mismas columnas que F_his_ct,
        // así el resto del endpoint (global/secciones/tabla) no cambia.
        // Las cifras no salen de F_his_ct, así que se marca 'recalculo' igual que en modo
        // rango. La etiqueta de resolverRango describe jornadas/turnos; se le añade la
        // franja para que un cliente legado (sin `modo`) no reciba un rango_efectivo engañoso.
        $rango['calculo']   = 'recalculo';
        $rango['etiqueta'] .= ' · franja ' . $horaDesde . '–' . $horaHasta;
        $rows = OeeHorario::magnitudesPorClave($fdesde, $fhasta, $horaDesde, $horaHasta, $turnos, $excl, 'maquina');
    } else {
        // Modo jornada, o modo rango alineado a jornadas completas (equivale exactamente
        // a fdesde..fhasta). Los dos primeros params del F_his_ct son fdesde/fhasta también.
        $allParams = array_merge([$fdesde, $fhasta], $params);
        $rows = fetchAll('mapex', $sql, $allParams);
    }

    // CERRADA (Cod_paro=11) no es un paro productivo real: se resta del PNP de
    // cada máquina para que Disponibilidad/OEE no la penalicen. SOLO en las ramas
    // que recalculan PNP desde his_prod_paro crudo (OeeHorario: rango no alineado
    // o franja horaria legado) — ahí CERRADA sí viene incluido en PNP. La rama
    // F_his_ct (modo jornada, caso por defecto) ya excluye CERRADA dentro del propio
    // SP; restarlo de nuevo aquí duplicaba la resta y dejaba PNP en 0 para todas las
    // máquinas (Disponibilidad/OEE siempre al 100% pese a haber paros reales).
    if ($rangoParcial || $filtroHoras) {
        $codMaqsRows = array_values(array_unique(array_column($rows, 'cod_maquina')));
        // Se pasa $rango para que en modo rango recorte por Fecha_ini (y acote los paros
        // abiertos a hasta_dt) en vez de por jornada completa.
        $cerradaSeg = horasCerradaPorMaquina($fdesde, $fhasta, $turnos, $codMaqsRows, $rango);
    } else {
        $cerradaSeg = [];
    }

    $globalAcc = ['M'=>0,'MT'=>0,'MOT'=>0,'MOKT'=>0,'PP'=>0,'PC'=>0,'PNP'=>0,'MR'=>0,'DC'=>0,'maquinas'=>0];
    $secAcc = [];
    $maqList = []; // máquinas con actividad en el rango (post-exclusión): {cod_maquina, maquina, seccion}

    foreach ($rows as $r) {
        $M    = (float)$r['M'];
        $MT   = (float)$r['M_Teo'];
        $MOT  = (float)$r['M_OKNOK_TEO'];
        $MOKT = (float)$r['M_OK_TEO'];
        $PP   = (float)$r['PPERF'];
        $PC   = (float)$r['PCALIDAD'];
        $PNP  = max(0, (float)$r['PNP'] - ($cerradaSeg[$r['cod_maquina']] ?? 0));
        // Retrabajo y denominador de Calidad de la Night Letter; el recálculo (OeeHorario) no los
        // trae: MR = 0 y DC = M_OKNOK_TEO + PCALIDAD (misma fórmula sin retrabajo).
        $MR   = isset($r['M_REPRO_TEO']) ? (float)$r['M_REPRO_TEO'] : 0.0;
        $DC   = isset($r['DCALIDAD'])    ? (float)$r['DCALIDAD']    : $MOT + $PC + $MR;
        // Recálculo (rango no alineado): una máquina cerrada durante todo el tramo queda con
        // M=0 y PNP=0 una vez restada CERRADA; no es una máquina activa (mismo resultado que
        // el HAVING M+PNP>0 de F_his_ct, que no las lista). Solo en esta rama, para no
        // alterar la ruta F_his_ct ni la franja legado.
        if ($rangoParcial && $M + $PNP <= 0) continue;
        $sec  = _seccionDeDesc($r['maquina']);

        // Filtro sección + subgrupo (checks independientes, unión): pasa si pertenece a
        // una sección marcada, o si el subgrupo pedido (Soldadoras) la incluye igualmente.
        if (!PlanAttainmentAgg::maquinaPasaFiltroSeccion($sec, $secciones_in, $todasSec_in, $r['maquina'] ?: '', $grupo_in)) continue;

        // Night Letter: global y secciones solo suman las máquinas que cuenta (OeeNL::cuenta, con el
        // PNP ya sin CERRADA). La lista de máquinas activas las mantiene todas.
        $codNL  = trim((string)$r['cod_maquina']);
        $cuenta = OeeNL::cuenta($codNL, $M, $PNP);

        $maqList[] = [
            'cod_maquina' => $r['cod_maquina'],
            'maquina'     => $r['maquina'] ?: $r['cod_maquina'],
            'seccion'     => $sec ?: 'OTROS',
            'computa_nl'  => $cuenta,
            'motivo_nl'   => OeeNL::motivoFuera($codNL, $M, $PNP),
        ];
        if (!$cuenta) continue;

        $globalAcc['M']   += $M;   $globalAcc['MT']  += $MT;
        $globalAcc['MOT'] += $MOT; $globalAcc['MOKT']+= $MOKT;
        $globalAcc['PP']  += $PP;  $globalAcc['PC']  += $PC;
        $globalAcc['MR']  += $MR;  $globalAcc['DC']  += $DC;
        $globalAcc['PNP'] += $PNP; $globalAcc['maquinas']++;

        $sKey = $sec ?: 'OTROS';
        if (!isset($secAcc[$sKey])) {
            $secAcc[$sKey] = ['M'=>0,'MT'=>0,'MOT'=>0,'MOKT'=>0,'PP'=>0,'PC'=>0,'PNP'=>0,'MR'=>0,'DC'=>0,'maquinas'=>0];
        }
        $secAcc[$sKey]['M']   += $M;   $secAcc[$sKey]['MT']  += $MT;
        $secAcc[$sKey]['MOT'] += $MOT; $secAcc[$sKey]['MOKT']+= $MOKT;
        $secAcc[$sKey]['PP']  += $PP;  $secAcc[$sKey]['PC']  += $PC;
        $secAcc[$sKey]['MR']  += $MR;  $secAcc[$sKey]['DC']  += $DC;
        $secAcc[$sKey]['PNP'] += $PNP; $secAcc[$sKey]['maquinas']++;
    }

    // Ordenar: sección (VARILLAS, TROQUELADOS, OTROS) + nombre máquina
    $secOrder = ['VARILLAS' => 0, 'TROQUELADOS' => 1, 'OTROS' => 2];
    usort($maqList, function($a, $b) use ($secOrder) {
        $oa = $secOrder[$a['seccion']] ?? 9;
        $ob = $secOrder[$b['seccion']] ?? 9;
        if ($oa !== $ob) return $oa <=> $ob;
        return strcasecmp($a['maquina'], $b['maquina']);
    });

    $global = _calcDRC(
        $globalAcc['M'], $globalAcc['MT'], $globalAcc['MOT'],
        $globalAcc['MOKT'], $globalAcc['PP'], $globalAcc['PC'], $globalAcc['PNP'],
        $globalAcc['MR'], $globalAcc['DC']
    );
    $global['maquinas'] = $globalAcc['maquinas'];
    $global['maquinas_activas'] = $maqList;

    // ───── KPI: cantidad de OFs distintas con actividad en el rango ─────
    // Modo jornada: CAST(hp.Dia_productivo AS DATE) BETWEEN (como siempre). Modo rango:
    // hp.Fecha_ini en [desde_dt, hasta_dt), para que las OFs/refs contadas sean las del
    // mismo tramo que el OEE y no las de las jornadas enteras.
    [$fechaOfSql, $fechaOfParams] = filtroJornadaOrRango('hp.Dia_productivo', 'hp.Fecha_ini', $rango);
    $whereOf  = [
        $fechaOfSql,
        "mq.Cod_maquina NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')",
    ];
    $paramsOf = $fechaOfParams;
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $whereOf[] = "ct.Cod_turno IN ($ph)";
        $paramsOf = array_merge($paramsOf, $turnos);
    }
    if (!empty($excl)) {
        $ph = implode(',', array_fill(0, count($excl), '?'));
        $whereOf[] = "mq.Cod_maquina NOT IN ($ph)";
        $paramsOf = array_merge($paramsOf, $excl);
    }
    // Filtro multi-sección para los KPIs de OFs/refs: restringe por descripción de máquina
    // a las máquinas que pertenecen a las secciones solicitadas (coherente con el OEE).
    if (!empty($secciones_in) || $grupo_in !== null) {
        $descsSec = array_keys(array_filter(
            PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT,
            fn($s, $maq) => PlanAttainmentAgg::maquinaPasaFiltroSeccion($s, $secciones_in, $todasSec_in, $maq, $grupo_in),
            ARRAY_FILTER_USE_BOTH
        ));
        if (!empty($descsSec)) {
            $ph = implode(',', array_fill(0, count($descsSec), '?'));
            $whereOf[] = "mq.Desc_maquina IN ($ph)";
            $paramsOf = array_merge($paramsOf, $descsSec);
        } else {
            // Secciones pedidas sin máquinas mapeadas → ningún OF/ref
            $whereOf[] = "1 = 0";
        }
    }
    $sqlOf = "
        SELECT COUNT(DISTINCT fa.Id_his_of) AS num_ofs
        FROM his_prod hp
        INNER JOIN his_fase    fa ON fa.Id_his_fase = hp.Id_his_fase
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $whereOf);
    $rowsOf = fetchAll('mapex', $sqlOf, $paramsOf);
    $global['num_ofs'] = isset($rowsOf[0]['num_ofs']) ? (int)$rowsOf[0]['num_ofs'] : 0;

    // Desglose OFs por máquina (mismo filtro, agrupado por máquina)
    $sqlOfMaq = "
        SELECT
            mq.Cod_maquina  AS cod_maquina,
            mq.Desc_maquina AS maquina,
            COUNT(DISTINCT fa.Id_his_of) AS num_ofs
        FROM his_prod hp
        INNER JOIN his_fase    fa ON fa.Id_his_fase = hp.Id_his_fase
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $whereOf) . "
        GROUP BY mq.Cod_maquina, mq.Desc_maquina
        HAVING COUNT(DISTINCT fa.Id_his_of) > 0
        ORDER BY num_ofs DESC, mq.Desc_maquina ASC
    ";
    $rowsOfMaq = fetchAll('mapex', $sqlOfMaq, $paramsOf);
    $global['ofs_por_maquina'] = array_map(fn($r) => [
        'cod_maquina' => $r['cod_maquina'],
        'maquina'     => $r['maquina'] ?: $r['cod_maquina'],
        'num_ofs'     => (int)$r['num_ofs'],
    ], $rowsOfMaq);

    // ───── KPI: cantidad de referencias (cfg_producto) distintas ─────
    $sqlRef = "
        SELECT COUNT(DISTINCT o.Id_producto) AS num_refs
        FROM his_prod hp
        INNER JOIN his_fase    fa ON fa.Id_his_fase = hp.Id_his_fase
        INNER JOIN his_of      o  ON o.Id_his_of    = fa.Id_his_of
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $whereOf) . "
          AND o.Id_producto IS NOT NULL";
    $rowsRef = fetchAll('mapex', $sqlRef, $paramsOf);
    $global['num_refs'] = isset($rowsRef[0]['num_refs']) ? (int)$rowsRef[0]['num_refs'] : 0;

    $sqlRefMaq = "
        SELECT
            mq.Cod_maquina  AS cod_maquina,
            mq.Desc_maquina AS maquina,
            COUNT(DISTINCT o.Id_producto) AS num_refs
        FROM his_prod hp
        INNER JOIN his_fase    fa ON fa.Id_his_fase = hp.Id_his_fase
        INNER JOIN his_of      o  ON o.Id_his_of    = fa.Id_his_of
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $whereOf) . "
          AND o.Id_producto IS NOT NULL
        GROUP BY mq.Cod_maquina, mq.Desc_maquina
        HAVING COUNT(DISTINCT o.Id_producto) > 0
        ORDER BY num_refs DESC, mq.Desc_maquina ASC
    ";
    $rowsRefMaq = fetchAll('mapex', $sqlRefMaq, $paramsOf);
    $global['refs_por_maquina'] = array_map(fn($r) => [
        'cod_maquina' => $r['cod_maquina'],
        'maquina'     => $r['maquina'] ?: $r['cod_maquina'],
        'num_refs'    => (int)$r['num_refs'],
    ], $rowsRefMaq);

    // Secciones: garantizamos VARILLAS + TROQUELADOS siempre presentes; OTROS solo si tiene datos.
    // Si se pidió un subconjunto concreto, solo se devuelven las secciones solicitadas.
    $secEmitir = empty($secciones_in)
        ? ['VARILLAS','TROQUELADOS']
        : array_values(array_filter(['VARILLAS','TROQUELADOS'], fn($s) => in_array($s, $secciones_in, true)));
    $secciones = [];
    foreach ($secEmitir as $sec) {
        if (!isset($secAcc[$sec])) {
            $secciones[] = [
                'seccion'        => $sec,
                'disponibilidad' => 0, 'rendimiento' => 0, 'calidad' => 0, 'oee' => 0,
                'M_Teo'          => 0, 'maquinas' => 0,
            ];
            continue;
        }
        $a = $secAcc[$sec];
        $drc = _calcDRC($a['M'],$a['MT'],$a['MOT'],$a['MOKT'],$a['PP'],$a['PC'],$a['PNP'],$a['MR'],$a['DC']);
        $drc['seccion']  = $sec;
        $drc['maquinas'] = $a['maquinas'];
        $secciones[] = $drc;
    }
    if (isset($secAcc['OTROS']) && $secAcc['OTROS']['maquinas'] > 0) {
        $a = $secAcc['OTROS'];
        $drc = _calcDRC($a['M'],$a['MT'],$a['MOT'],$a['MOKT'],$a['PP'],$a['PC'],$a['PNP'],$a['MR'],$a['DC']);
        $drc['seccion']  = 'OTROS';
        $drc['maquinas'] = $a['maquinas'];
        $secciones[] = $drc;
    }

    jsonOk([
        'fecha_desde' => $fdesde,
        'fecha_hasta' => $fhasta,
        'hora_desde'  => $filtroHoras ? $horaDesde : null,
        'hora_hasta'  => $filtroHoras ? $horaHasta : null,
        'turnos'      => $turnos,
        'grupo'       => $grupo_in,
        'global'      => $global,
        'secciones'   => $secciones,
        // Rango datetime realmente aplicado (+ etiqueta y tipo de cálculo) para la infobar.
        'rango_efectivo' => rangoEfectivoJson($rango),
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
