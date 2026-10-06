<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';

/**
 * "Análisis Top" — Disponibilidad. Modal independiente con dos paneles
 * (máquinas y motivos) cada uno con su propio rango y top N. Al clicar
 * una máquina/motivo se solicita un histograma por fecha.
 *
 * Modos (parámetro mode):
 *   - maquinas              → top N máquinas con más horas de paro
 *   - motivos               → top N motivos con más horas de paro
 *   - detalle_fecha_maquina → horas de paro por DÍA para una cod_maquina
 *   - detalle_fecha_motivo  → horas de paro por DÍA para un motivo
 *
 * Comunes: fecha_desde, fecha_hasta (YYYY-MM-DD), seccion, turnos, excl.
 *   Filtro temporal unificado (resolverRango): modo=jornada (defecto) con fechas = jornadas
 *   22:30→22:30, o modo=rango con desde_dt/hasta_dt (rango continuo; hasta exclusivo).
 *   Toda respuesta incluye 'rango_efectivo'.
 * Top N (modos top): top_n (1..20, default 5).
 * Filtros del detalle: cod_maquina (detalle_fecha_maquina) | motivo (detalle_fecha_motivo).
 */

function _topSeccion(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

function _topResolverMaqsSeccion(string $fdesde, string $fhasta, array $turnos, array $secciones, bool $todasSec, array $excl, ?array $rango = null, ?string $grupo = null): array
{
    // Modo rango NO alineado a jornadas: F_his_ct solo agrega por jornada completa, así que
    // el conjunto de máquinas activas (M + PNP > 0) se resuelve desde tablas base con
    // OeeHorario recortando por Fecha_ini en [desde_dt, hasta_dt). Solo sirve como filtro
    // de máquinas: las horas de paro del Top salen siempre de his_prod_paro.
    if ($rango !== null && $rango['modo'] === 'rango' && !$rango['alineado']) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        $out = [];
        $rows = OeeHorario::magnitudesPorClave($fdesde, $fhasta, '', '', $turnos, $excl, 'maquina',
                                               [$rango['desde_dt'], $rango['hasta_dt']]);
        foreach ($rows as $r) {
            if ((float)$r['M'] + (float)$r['PNP'] <= 0) continue;
            if (PlanAttainmentAgg::maquinaPasaFiltroSeccion(_topSeccion($r['maquina']), $secciones, $todasSec, $r['maquina'] ?: '', $grupo)) {
                $out[$r['cod_maquina']] = $r['maquina'] ?: $r['cod_maquina'];
            }
        }
        return $out; // [cod_maquina => desc_maquina]
    }
    // Modo jornada (o rango alineado a jornadas completas): F_his_ct por jornadas, como siempre.
    $where = [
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
    $sql = "
        SELECT oee.WorkGroup AS cod_maquina, mq.Desc_maquina AS maquina
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE " . implode(' AND ', $where) . "
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
    ";
    $rows = fetchAll('mapex', $sql, array_merge([$fdesde, $fhasta], $params));
    $out = [];
    foreach ($rows as $r) {
        if (PlanAttainmentAgg::maquinaPasaFiltroSeccion(_topSeccion($r['maquina']), $secciones, $todasSec, $r['maquina'] ?: '', $grupo)) {
            $out[$r['cod_maquina']] = $r['maquina'] ?: $r['cod_maquina'];
        }
    }
    return $out; // [cod_maquina => desc_maquina]
}

/** Cláusula base WHERE para his_prod_paro (filtros de fecha + turnos + máquinas). */
function _topWherePar(string $fdesde, string $fhasta, array $turnos, array $codMaqs, array &$params, ?array $rango = null): array
{
    // Con $rango (resolverRango): modo jornada → Dia_productivo entre jornadas (SQL idéntico
    // al histórico); modo rango → hpp.Fecha_ini en [desde_dt, hasta_dt) (el paro cuenta en el
    // rango por su inicio, como en el resto del proyecto). Sin $rango: comportamiento
    // histórico exacto, leyendo la franja horaria legado de la URL.
    if ($rango !== null) {
        [$fSql, $fParams] = filtroJornadaOrRango('hp.Dia_productivo', 'hpp.Fecha_ini', $rango);
        $hDesde = $rango['hora_desde'];
        $hHasta = $rango['hora_hasta'];
    } else {
        $fSql    = "CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?";
        $fParams = [$fdesde, $fhasta];
        $hDesde  = (string) getParam('hora_desde', '');
        $hHasta  = (string) getParam('hora_hasta', '');
    }
    $where = [
        $fSql,
        "cp.Cod_paro <> 11",
        "hpp.Fecha_fin IS NOT NULL",
    ];
    $params = $fParams;
    // Filtro horario opcional (franja diaria legado) sobre la hora real del paro (hpp.Fecha_ini).
    // resolverRango la deja vacía cuando llega 'modo', así nunca se mezcla con el rango continuo.
    if ($hDesde !== '' && $hHasta !== '' && $hDesde !== $hHasta) {
        [$hSql, $hParams] = filtroFechaHora('hpp.Fecha_ini', $fdesde, $fhasta, $hDesde, $hHasta);
        $where[]  = $hSql;
        $params   = array_merge($params, $hParams);
    }
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "ct.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    $codMaqs = array_values($codMaqs);
    $ph = implode(',', array_fill(0, count($codMaqs), '?'));
    $where[] = "mq.Cod_maquina IN ($ph)";
    $params = array_merge($params, $codMaqs);
    return $where;
}

function _topMaquinas(string $fdesde, string $fhasta, array $turnos, array $codMaqs, int $topN, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];
    $params = [];
    $where = _topWherePar($fdesde, $fhasta, $turnos, $codMaqs, $params, $rango);
    $sql = "
        SELECT mq.Cod_maquina AS cod_maquina, mq.Desc_maquina AS maquina,
               SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $where) . "
        GROUP BY mq.Cod_maquina, mq.Desc_maquina
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
        ORDER BY segundos DESC
    ";
    $rows = fetchAll('mapex', $sql, $params);
    $rows = array_slice($rows, 0, $topN);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'cod_maquina' => $r['cod_maquina'],
            'maquina'     => $r['maquina'] ?: $r['cod_maquina'],
            'horas'       => round(((int)$r['segundos']) / 3600, 2),
        ];
    }
    return $out;
}

function _topMotivos(string $fdesde, string $fhasta, array $turnos, array $codMaqs, int $topN, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];
    $params = [];
    $where = _topWherePar($fdesde, $fhasta, $turnos, $codMaqs, $params, $rango);
    $sql = "
        SELECT cp.Desc_paro AS motivo,
               SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $where) . "
        GROUP BY cp.Desc_paro
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
        ORDER BY segundos DESC
    ";
    $rows = fetchAll('mapex', $sql, $params);
    $rows = array_slice($rows, 0, $topN);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'motivo' => (string)$r['motivo'],
            'horas'  => round(((int)$r['segundos']) / 3600, 2),
        ];
    }
    return $out;
}

function _topDetalleFechaMaquina(string $fdesde, string $fhasta, array $turnos, array $codMaqs, string $codMaqFiltro, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];
    if (!in_array($codMaqFiltro, $codMaqs, true)) return [];
    $params = [];
    // El eje del histograma son jornadas (Dia_productivo) en ambos modos; en modo rango solo
    // cambia el recorte (Fecha_ini del paro), así que las jornadas extremas pueden ser parciales.
    $where = _topWherePar($fdesde, $fhasta, $turnos, [$codMaqFiltro], $params, $rango);
    $sql = "
        SELECT CAST(hp.Dia_productivo AS DATE) AS fecha,
               SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $where) . "
        GROUP BY CAST(hp.Dia_productivo AS DATE)
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
        ORDER BY fecha
    ";
    $rows = fetchAll('mapex', $sql, $params);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'fecha' => substr((string)$r['fecha'], 0, 10),
            'horas' => round(((int)$r['segundos']) / 3600, 2),
        ];
    }
    return $out;
}

function _topDetalleFechaMotivo(string $fdesde, string $fhasta, array $turnos, array $codMaqs, string $motivo, ?array $rango = null): array
{
    if (empty($codMaqs) || $motivo === '') return [];
    $params = [];
    // Eje por jornadas también en modo rango (ver _topDetalleFechaMaquina).
    $where = _topWherePar($fdesde, $fhasta, $turnos, $codMaqs, $params, $rango);
    $where[] = "cp.Desc_paro = ?";
    $params[] = $motivo;
    $sql = "
        SELECT CAST(hp.Dia_productivo AS DATE) AS fecha,
               SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $where) . "
        GROUP BY CAST(hp.Dia_productivo AS DATE)
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
        ORDER BY fecha
    ";
    $rows = fetchAll('mapex', $sql, $params);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'fecha' => substr((string)$r['fecha'], 0, 10),
            'horas' => round(((int)$r['segundos']) / 3600, 2),
        ];
    }
    return $out;
}

try {
    $mode    = (string) getParam('mode', 'maquinas');
    // Filtro temporal unificado (modo jornada / rango continuo). Sin defaults para que
    // fecha_desde/fecha_hasta sigan siendo obligatorias en modo jornada (se validan abajo
    // como siempre); en modo rango son las jornadas cubiertas por [desde_dt, hasta_dt).
    $rango   = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde  = $rango['fdesde'];
    $fhasta  = $rango['fhasta'];
    // Multi-sección: parseSecciones sanitiza contra la lista permitida.
    // Set vacío = sin filtro = TODAS las secciones (comportamiento histórico).
    $secciones = parseSecciones(['VARILLAS', 'TROQUELADOS']);
    $todasSec  = empty($secciones) && seccionEsTodas();
    // grupo=SOLDADORAS: subconjunto de máquinas dentro de VARILLAS.
    $grupo = parseGrupoMaquina($secciones, $todasSec);
    $seccionStr = $todasSec ? 'TODAS' : implode(',', $secciones);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');
    if ($fdesde > $fhasta) jsonError('fecha_desde no puede ser posterior a fecha_hasta');

    $turnos = $rango['turnos'];
    $excl   = getListParam('excl');

    // Rango no alineado a jornadas: el conjunto de máquinas activas no puede salir de F_his_ct
    // y se recalcula desde tablas base (ver _topResolverMaqsSeccion); se avisa en la respuesta.
    if ($rango['modo'] === 'rango' && !$rango['alineado']) $rango['calculo'] = 'recalculo';

    $maqMap  = _topResolverMaqsSeccion($fdesde, $fhasta, $turnos, $secciones, $todasSec, $excl, $rango, $grupo);
    $codMaqs = array_keys($maqMap);

    switch ($mode) {
        case 'maquinas_seccion': {
            // Lista de máquinas de la sección para el selector de exclusión.
            // No aplica `excl` aquí: queremos que el selector muestre TODAS
            // (incluidas las ya excluidas, para poder reactivarlas).
            $maqMapFull = _topResolverMaqsSeccion($fdesde, $fhasta, $turnos, $secciones, $todasSec, [], $rango, $grupo);
            $listado = [];
            foreach ($maqMapFull as $cod => $desc) {
                $listado[] = ['cod_maquina' => $cod, 'maquina' => $desc];
            }
            usort($listado, fn($a, $b) => strcmp((string)$a['maquina'], (string)$b['maquina']));
            jsonOk([
                'mode'     => 'maquinas_seccion',
                'seccion'  => $seccionStr,
                'maquinas' => $listado,
                'rango_efectivo' => rangoEfectivoJson($rango),
            ]);
        }
        case 'maquinas': {
            $n = (int) (getParam('top_n', 5) ?: 5);
            if ($n < 1)  $n = 1;
            if ($n > 20) $n = 20;
            jsonOk([
                'mode'     => 'maquinas',
                'seccion'  => $seccionStr,
                'top_n'    => $n,
                'maquinas' => _topMaquinas($fdesde, $fhasta, $turnos, $codMaqs, $n, $rango),
                'rango_efectivo' => rangoEfectivoJson($rango),
            ]);
        }
        case 'motivos': {
            $n = (int) (getParam('top_n', 5) ?: 5);
            if ($n < 1)  $n = 1;
            if ($n > 20) $n = 20;
            jsonOk([
                'mode'    => 'motivos',
                'seccion' => $seccionStr,
                'top_n'   => $n,
                'motivos' => _topMotivos($fdesde, $fhasta, $turnos, $codMaqs, $n, $rango),
                'rango_efectivo' => rangoEfectivoJson($rango),
            ]);
        }
        case 'detalle_fecha_maquina': {
            $cod = isset($_GET['cod_maquina']) ? trim((string)$_GET['cod_maquina']) : '';
            if ($cod === '') jsonError('cod_maquina requerido');
            jsonOk([
                'mode'        => 'detalle_fecha_maquina',
                'seccion'     => $seccionStr,
                'cod_maquina' => $cod,
                'maquina'     => $maqMap[$cod] ?? $cod,
                'fechas'      => _topDetalleFechaMaquina($fdesde, $fhasta, $turnos, $codMaqs, $cod, $rango),
                'rango_efectivo' => rangoEfectivoJson($rango),
            ]);
        }
        case 'detalle_fecha_motivo': {
            $motivo = isset($_GET['motivo']) ? trim((string)$_GET['motivo']) : '';
            if ($motivo === '') jsonError('motivo requerido');
            jsonOk([
                'mode'    => 'detalle_fecha_motivo',
                'seccion' => $seccionStr,
                'motivo'  => $motivo,
                'fechas'  => _topDetalleFechaMotivo($fdesde, $fhasta, $turnos, $codMaqs, $motivo, $rango),
                'rango_efectivo' => rangoEfectivoJson($rango),
            ]);
        }
        default:
            jsonError("mode no soportado: '$mode'", 400);
    }
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
