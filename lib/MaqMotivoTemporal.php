<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

/**
 * Funciones de datos compartidas por el drill temporal "Máquina/Referencia →
 * Motivos" (api/oee_unificado_maq_motivo_temporal.php) y por su export a XLSX
 * (api/oee_unificado_distrib_paro_export.php). Extraídas a un fichero propio
 * (sin código ejecutable a nivel superior) para poder incluirse desde ambos
 * endpoints sin duplicar SQL.
 *
 * Parámetros comunes (filtro temporal resuelto por resolverRango, ver helpers.php):
 *   modo=jornada (defecto): fecha_desde, fecha_hasta (jornadas YYYY-MM-DD) + turnos (CSV: M,T,N)
 *   modo=rango: desde_dt, hasta_dt (YYYY-MM-DD HH:MM, hasta exclusivo); turnos opcional.
 *     Las series/`dia` siguen siendo JORNADAS (Dia_productivo); en modo rango los paros se
 *     recortan por su Fecha_ini dentro de [desde_dt, hasta_dt).
 *   hora_desde, hora_hasta (HH:MM, franja diaria legado; solo sin `modo`, mode=por_dia)
 *   motivo  (string, Desc_paro)
 *   por     (maquina|referencia)
 *   cod_maquina    (requerido si por=maquina)
 *   cod_referencia (requerido si por=referencia)
 */

/**
 * Construye los fragmentos comunes de SQL (joins + AND filtros) para filtrar
 * paros por motivo + entidad (máquina o referencia) + turnos.
 *
 * Devuelve [joinsSQL, filtrosExtraSQL, paramsExtra] que el llamador concatena
 * con su WHERE base (rango de fechas) y sus propios params en el orden correcto.
 */
function _maqMotFragmentos(string $por, string $cod, string $motivo, array $turnos): array {
    $joins = '';
    // motivo vacío = TODOS los motivos (sumatorio): no se filtra por Desc_paro.
    $filtros = [
        "cp.Cod_paro <> 11",
        "hpp.Fecha_fin IS NOT NULL",
    ];
    $params = [];
    if ($motivo !== '') {
        $filtros[] = "cp.Desc_paro = ?";
        $params[]  = $motivo;
    }

    if ($por === 'referencia') {
        $joins = "
            LEFT JOIN his_fase     fa   ON fa.Id_his_fase  = hp.Id_his_fase
            LEFT JOIN his_of       o    ON o.Id_his_of     = fa.Id_his_of
            LEFT JOIN cfg_producto prod ON prod.Id_producto = o.Id_producto
        ";
        $filtros[] = "prod.Cod_producto = ?";
    } else {
        $filtros[] = "mq.Cod_maquina = ?";
    }
    $params[] = $cod;

    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $filtros[] = "ct.Cod_turno IN ($ph)";
        foreach ($turnos as $t) $params[] = $t;
    }
    return [$joins, implode(' AND ', $filtros), $params];
}

function _maqMotPorDia(string $fdesde, string $fhasta, array $turnos, string $por, string $cod, string $motivo, ?array $rango = null): array {
    [$joins, $filtrosSQL, $extraParams] = _maqMotFragmentos($por, $cod, $motivo, $turnos);
    // Filtro de fechas según el modo: jornada → Dia_productivo (mismo SQL de siempre);
    // rango → Fecha_ini del paro dentro de [desde_dt, hasta_dt). Sin $rango (llamada
    // legado) se conserva el filtro histórico tal cual.
    if ($rango !== null) {
        [$fechaSQL, $fechaParams] = filtroJornadaOrRango('hp.Dia_productivo', 'hpp.Fecha_ini', $rango);
    } else {
        $fechaSQL    = "CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?";
        $fechaParams = [$fdesde, $fhasta];
    }
    // Filtro horario opcional (franja diaria legado) sobre la hora real del paro (hpp.Fecha_ini).
    // Con $rango se lee de él: ya viene validado y vacío cuando llega `modo`, para no mezclar
    // la franja diaria con el rango continuo.
    $hDesde = $rango !== null ? $rango['hora_desde'] : (string) getParam('hora_desde', '');
    $hHasta = $rango !== null ? $rango['hora_hasta'] : (string) getParam('hora_hasta', '');
    $horaSQL = ''; $horaParams = [];
    if ($hDesde !== '' && $hHasta !== '' && $hDesde !== $hHasta) {
        [$horaSQL, $horaParams] = filtroFechaHora('hpp.Fecha_ini', $fdesde, $fhasta, $hDesde, $hHasta);
        $horaSQL = " AND $horaSQL";
    }
    // Orden de params: fecha (2) + horario + resto de filtros.
    $params = array_merge($fechaParams, $horaParams, $extraParams);
    $sql = "
        SELECT
            CAST(hp.Dia_productivo AS DATE) AS dia,
            SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos,
            COUNT(*) AS num_paros
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        $joins
        WHERE $fechaSQL$horaSQL
          AND $filtrosSQL
        GROUP BY CAST(hp.Dia_productivo AS DATE)
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
        ORDER BY dia
    ";
    $rows = fetchAll('mapex', $sql, $params);

    // Serie continua (rellena días sin datos con 0 para no inducir saltos en el chart).
    // El eje son jornadas: en modo rango $fdesde..$fhasta son las jornadas cubiertas por el rango.
    $byDia = [];
    foreach ($rows as $r) {
        $d = substr((string)$r['dia'], 0, 10);
        $byDia[$d] = [
            'horas'     => round(((int)$r['segundos']) / 3600, 2),
            'num_paros' => (int) $r['num_paros'],
        ];
    }
    $out = [];
    $cur = new DateTime($fdesde);
    $fin = new DateTime($fhasta);
    while ($cur <= $fin) {
        $d = $cur->format('Y-m-d');
        $out[] = [
            'dia'       => $d,
            'horas'     => $byDia[$d]['horas']     ?? 0,
            'num_paros' => $byDia[$d]['num_paros'] ?? 0,
        ];
        $cur->modify('+1 day');
    }
    return $out;
}

/**
 * En modo rango, fragmento " AND hpp.Fecha_ini >= ? AND hpp.Fecha_ini < ?" para intersectar
 * la jornada `dia` con [desde_dt, hasta_dt): la primera/última jornada del rango puede ser
 * parcial y así el detalle horario cuadra con la serie de mode=por_dia. En modo jornada (o
 * sin $rango) devuelve vacío y el SQL queda idéntico al histórico.
 */
function _maqMotRecorteRango(?array $rango): array {
    if ($rango === null || $rango['modo'] !== 'rango') return ['', []];
    [$sql, $params] = filtroRangoDt('hpp.Fecha_ini', $rango);
    return [" AND $sql", $params];
}

function _maqMotPorHoraDia(string $dia, array $turnos, string $por, string $cod, string $motivo, ?array $rango = null): array {
    [$joins, $filtrosSQL, $extraParams] = _maqMotFragmentos($por, $cod, $motivo, $turnos);
    // `dia` es una jornada (Dia_productivo); en modo rango se recorta además por Fecha_ini.
    [$rangoSQL, $rangoParams] = _maqMotRecorteRango($rango);
    $params = array_merge([$dia, $dia], $rangoParams, $extraParams);
    $sql = "
        WITH paros AS (
            SELECT hpp.Fecha_ini, hpp.Fecha_fin
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
            $joins
            WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?$rangoSQL
              AND $filtrosSQL
        ),
        hour_slots AS (
            SELECT
                p.Fecha_ini, p.Fecha_fin,
                DATEADD(HOUR, DATEDIFF(HOUR, 0, p.Fecha_ini) + n.h, 0) AS slot_ini
            FROM paros p
            CROSS JOIN (VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9),(10),(11),
                               (12),(13),(14),(15),(16),(17),(18),(19),(20),(21),(22),(23)) n(h)
            WHERE DATEADD(HOUR, DATEDIFF(HOUR, 0, p.Fecha_ini) + n.h, 0) < p.Fecha_fin
        )
        SELECT
            DATEPART(HOUR, slot_ini) AS hora,
            SUM(DATEDIFF(SECOND,
                CASE WHEN Fecha_ini > slot_ini                   THEN Fecha_ini ELSE slot_ini END,
                CASE WHEN Fecha_fin < DATEADD(HOUR, 1, slot_ini) THEN Fecha_fin ELSE DATEADD(HOUR, 1, slot_ini) END
            )) AS segundos
        FROM hour_slots
        GROUP BY DATEPART(HOUR, slot_ini)
    ";
    $rows = fetchAll('mapex', $sql, $params);
    $bySlot = [];
    foreach ($rows as $r) {
        $h = (int) $r['hora'];
        if ($h < 0 || $h > 23) continue;
        $bySlot[$h] = (int) $r['segundos'];
    }
    $out = [];
    for ($h = 0; $h < 24; $h++) {
        $out[] = [
            'hora'  => $h,
            'horas' => round(($bySlot[$h] ?? 0) / 3600, 2),
        ];
    }
    return $out;
}

/**
 * Distribución horaria de TODOS los motivos de paro de una máquina/referencia,
 * acumulada sobre el RANGO de fechas completo (no un solo día, a diferencia de
 * _maqMotPorHoraDia): para cada una de las 24 franjas horarias, el desglose de
 * horas de paro por motivo (sumadas a través de todas las jornadas del rango).
 * Usada por el módulo "Distribución horas por paro" (barras apiladas por hora,
 * un color por motivo) y por su export a XLSX. Reutiliza la misma CTE de
 * reparto por solape horario que _maqMotPorHoraDia, pero sin fijar el día y
 * agrupando también por Id_paro.
 */
function _maqMotPorHoraMotivos(string $fdesde, string $fhasta, array $turnos, string $por, string $cod, ?array $rango = null): array {
    // motivo='' → todos los motivos (patrón ya soportado por _maqMotFragmentos).
    [$joins, $filtrosSQL, $extraParams] = _maqMotFragmentos($por, $cod, '', $turnos);
    [$rangoSQL, $rangoParams] = _maqMotRecorteRango($rango);
    $params = array_merge([$fdesde, $fhasta], $rangoParams, $extraParams);
    $sql = "
        WITH paros AS (
            SELECT hpp.Fecha_ini, hpp.Fecha_fin, cp.Id_paro, cp.Desc_paro
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
            $joins
            WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?$rangoSQL
              AND $filtrosSQL
        ),
        hour_slots AS (
            SELECT
                p.Fecha_ini, p.Fecha_fin, p.Id_paro, p.Desc_paro,
                DATEADD(HOUR, DATEDIFF(HOUR, 0, p.Fecha_ini) + n.h, 0) AS slot_ini
            FROM paros p
            CROSS JOIN (VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9),(10),(11),
                               (12),(13),(14),(15),(16),(17),(18),(19),(20),(21),(22),(23)) n(h)
            WHERE DATEADD(HOUR, DATEDIFF(HOUR, 0, p.Fecha_ini) + n.h, 0) < p.Fecha_fin
        )
        SELECT
            DATEPART(HOUR, slot_ini) AS hora,
            Id_paro AS id_paro,
            MAX(Desc_paro) AS motivo,
            SUM(DATEDIFF(SECOND,
                CASE WHEN Fecha_ini > slot_ini                   THEN Fecha_ini ELSE slot_ini END,
                CASE WHEN Fecha_fin < DATEADD(HOUR, 1, slot_ini) THEN Fecha_fin ELSE DATEADD(HOUR, 1, slot_ini) END
            )) AS segundos
        FROM hour_slots
        GROUP BY DATEPART(HOUR, slot_ini), Id_paro
        HAVING SUM(DATEDIFF(SECOND,
            CASE WHEN Fecha_ini > slot_ini                   THEN Fecha_ini ELSE slot_ini END,
            CASE WHEN Fecha_fin < DATEADD(HOUR, 1, slot_ini) THEN Fecha_fin ELSE DATEADD(HOUR, 1, slot_ini) END
        )) > 0
    ";
    $rows = fetchAll('mapex', $sql, $params);

    // Agrupar por hora → lista de motivos con sus horas, ordenados de mayor a menor.
    $porHora = [];
    for ($h = 0; $h < 24; $h++) $porHora[$h] = [];
    foreach ($rows as $r) {
        $h = (int) $r['hora'];
        if ($h < 0 || $h > 23) continue;
        $porHora[$h][] = [
            'id_paro' => (int) $r['id_paro'],
            'motivo'  => (string) $r['motivo'],
            'horas'   => round(((int) $r['segundos']) / 3600, 2),
        ];
    }
    // Observaciones de paro (MAPEX "Histórico observaciones paro") por franja y motivo, para
    // el tooltip de cada segmento. Tolerante a fallo: sin ellas el gráfico sale igual.
    $obs = [];
    try { $obs = _maqMotObsPorHoraMotivo($fdesde, $fhasta, $turnos, $por, $cod, $rango); }
    catch (\Throwable $e) { error_log('MaqMotivoTemporal obs: ' . $e->getMessage()); }
    foreach ($porHora as $h => &$lista) {
        foreach ($lista as &$m) {
            $o = $obs[$h][$m['id_paro']] ?? [];
            $m['obs_total'] = count($o);
            $m['obs'] = array_slice($o, 0, MAQMOT_OBS_MAX);
        }
        unset($m);
    }
    unset($lista);

    $out = [];
    for ($h = 0; $h < 24; $h++) {
        usort($porHora[$h], fn($a, $b) => $b['horas'] <=> $a['horas']);
        $out[] = ['hora' => $h, 'motivos' => $porHora[$h]];
    }
    return $out;
}

/** Máximo de observaciones por segmento (franja × motivo) que se envían al front. */
const MAQMOT_OBS_MAX = 8;

/**
 * Observaciones de paro de MAPEX (ventana "Histórico observaciones paro" = tabla
 * his_paro_obs) para la distribución horaria de _maqMotPorHoraMotivos.
 *  - Enlace: his_paro_obs.His_paro = his_prod_paro.His_paro (NO Id_his_prod_paro: verificado
 *    2026-11-24, ese campo da paros de otras fechas). Un mismo paro puede venir partido en
 *    varios tramos de his_prod_paro; la observación se cuenta una vez por franja.
 *  - Operario = el que CREÓ la observación (his_paro_obs.Id_operario → cfg_operario).
 *  - Misma selección de paros y mismo reparto por solape horario que las barras: una
 *    observación aparece en cada franja horaria que ocupa su paro.
 * Devuelve [hora][id_paro] => [ ['texto','operario','cod_operario','fecha','paro_ini','paro_fin'], ... ]
 * ordenadas de la más reciente a la más antigua.
 */
function _maqMotObsPorHoraMotivo(string $fdesde, string $fhasta, array $turnos, string $por, string $cod, ?array $rango = null): array {
    [$joins, $filtrosSQL, $extraParams] = _maqMotFragmentos($por, $cod, '', $turnos);
    [$rangoSQL, $rangoParams] = _maqMotRecorteRango($rango);
    $params = array_merge([$fdesde, $fhasta], $rangoParams, $extraParams);
    $sql = "
        WITH paros AS (
            SELECT hpp.Fecha_ini, hpp.Fecha_fin, cp.Id_paro, hpp.His_paro
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
            $joins
            WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?$rangoSQL
              AND $filtrosSQL
              AND hpp.His_paro IS NOT NULL
        ),
        slots AS (
            SELECT p.Id_paro, p.His_paro, p.Fecha_ini, p.Fecha_fin,
                   DATEPART(HOUR, DATEADD(HOUR, DATEDIFF(HOUR, 0, p.Fecha_ini) + n.h, 0)) AS hora
            FROM paros p
            CROSS JOIN (VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9),(10),(11),
                               (12),(13),(14),(15),(16),(17),(18),(19),(20),(21),(22),(23)) n(h)
            WHERE DATEADD(HOUR, DATEDIFF(HOUR, 0, p.Fecha_ini) + n.h, 0) < p.Fecha_fin
        )
        SELECT s.hora, s.Id_paro AS id_paro, o.Id_his_paro_obs AS id_obs,
               LTRIM(RTRIM(o.Observaciones)) AS texto,
               CONVERT(varchar(16), o.Fecha, 120) AS fecha,
               op.Cod_operario AS cod_operario, op.Desc_operario AS operario,
               CONVERT(varchar(16), MIN(s.Fecha_ini), 120) AS paro_ini,
               CONVERT(varchar(16), MAX(s.Fecha_fin), 120) AS paro_fin
        FROM slots s
        INNER JOIN his_paro_obs o ON o.His_paro = s.His_paro
        LEFT JOIN cfg_operario op ON op.Id_operario = o.Id_operario
        WHERE LTRIM(RTRIM(ISNULL(o.Observaciones, ''))) <> ''
        GROUP BY s.hora, s.Id_paro, o.Id_his_paro_obs, o.Observaciones, o.Fecha, op.Cod_operario, op.Desc_operario
        ORDER BY o.Fecha DESC
    ";
    $out = [];
    foreach (fetchAll('mapex', $sql, $params) as $r) {
        $out[(int)$r['hora']][(int)$r['id_paro']][] = [
            'texto' => (string)$r['texto'],
            'operario' => trim((string)($r['operario'] ?? '')),
            'cod_operario' => trim((string)($r['cod_operario'] ?? '')),
            'fecha' => (string)$r['fecha'],
            'paro_ini' => (string)$r['paro_ini'], 'paro_fin' => (string)$r['paro_fin'],
        ];
    }
    return $out;
}

/**
 * Lista plana de las observaciones de paro de la máquina/referencia en el rango (una fila por
 * observación, sin repetir aunque el paro venga partido en varios tramos), con las mismas
 * columnas que la ventana MAPEX "Histórico observaciones paro": texto, fecha en que se
 * escribió, motivo del paro, máquina, día productivo y operario que la creó. Mismo filtro de
 * paros que el gráfico (_maqMotFragmentos + recorte de rango). Más reciente primero.
 */
function _maqMotObsLista(string $fdesde, string $fhasta, array $turnos, string $por, string $cod, ?array $rango = null): array {
    [$joins, $filtrosSQL, $extraParams] = _maqMotFragmentos($por, $cod, '', $turnos);
    [$rangoSQL, $rangoParams] = _maqMotRecorteRango($rango);
    $params = array_merge([$fdesde, $fhasta], $rangoParams, $extraParams);
    $sql = "
        WITH paros AS (
            SELECT hpp.His_paro, hpp.Fecha_ini, hpp.Fecha_fin, cp.Desc_paro, mq.Desc_maquina,
                   CAST(hp.Dia_productivo AS DATE) AS dia
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
            $joins
            WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?$rangoSQL
              AND $filtrosSQL
              AND hpp.His_paro IS NOT NULL
        )
        SELECT o.Id_his_paro_obs AS id_obs, LTRIM(RTRIM(o.Observaciones)) AS texto,
               CONVERT(varchar(19), o.Fecha, 120) AS fecha,
               MAX(p.Desc_paro) AS motivo, MAX(p.Desc_maquina) AS maquina,
               CONVERT(varchar(10), MAX(p.dia), 120) AS dia,
               MAX(op.Cod_operario) AS cod_operario, MAX(op.Desc_operario) AS operario,
               CONVERT(varchar(16), MIN(p.Fecha_ini), 120) AS paro_ini,
               CONVERT(varchar(16), MAX(p.Fecha_fin), 120) AS paro_fin
        FROM paros p
        INNER JOIN his_paro_obs o ON o.His_paro = p.His_paro
        LEFT JOIN cfg_operario op ON op.Id_operario = o.Id_operario
        WHERE LTRIM(RTRIM(ISNULL(o.Observaciones, ''))) <> ''
        GROUP BY o.Id_his_paro_obs, o.Observaciones, o.Fecha
        ORDER BY o.Fecha DESC
    ";
    return array_map(fn($r) => [
        'texto' => (string)$r['texto'], 'fecha' => (string)$r['fecha'], 'motivo' => (string)$r['motivo'],
        'maquina' => (string)$r['maquina'], 'dia' => (string)$r['dia'],
        'operario' => trim((string)($r['operario'] ?? '')), 'cod_operario' => trim((string)($r['cod_operario'] ?? '')),
        'paro_ini' => (string)$r['paro_ini'], 'paro_fin' => (string)$r['paro_fin'],
    ], fetchAll('mapex', $sql, $params));
}

function _maqMotParos(string $dia, int $hora, array $turnos, string $por, string $cod, string $motivo, ?array $rango = null): array {
    [$joins, $filtrosSQL, $extraParams] = _maqMotFragmentos($por, $cod, $motivo, $turnos);
    // `dia` es una jornada (Dia_productivo); en modo rango se recorta además por Fecha_ini.
    [$rangoSQL, $rangoParams] = _maqMotRecorteRango($rango);

    // En modo Máquina los joins a cfg_producto NO se añaden en _maqMotFragmentos;
    // los añadimos aquí como LEFT JOIN para poder devolver la referencia que se
    // estaba produciendo durante el paro. En modo Referencia ya están en $joins.
    $prodJoins = ($por === 'maquina') ? "
        LEFT JOIN his_fase     fa   ON fa.Id_his_fase  = hp.Id_his_fase
        LEFT JOIN his_of       o    ON o.Id_his_of     = fa.Id_his_of
        LEFT JOIN cfg_producto prod ON prod.Id_producto = o.Id_producto
    " : '';

    // Filtro por SOLAPE con la franja [dia hora:00, dia hora+1:00) — alineado con
    // el chart 24h que reparte segundos por superposición. Antes filtrábamos por
    // DATEPART(HOUR, Fecha_ini), lo que dejaba fuera paros que cruzaban a la hora
    // desde la anterior y producía el mensaje engañoso "sin paros".
    $params = array_merge([$hora, $dia, $hora, $dia, $dia], $rangoParams, $extraParams);
    $sql = "
        SELECT
            mq.Cod_maquina  AS cod_maquina,
            mq.Desc_maquina AS maquina,
            prod.Cod_producto  AS cod_referencia,
            prod.Desc_producto AS referencia,
            CONVERT(varchar(19), hpp.Fecha_ini, 120) AS fecha_ini,
            CONVERT(varchar(19), hpp.Fecha_fin, 120) AS fecha_fin,
            DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        $joins
        $prodJoins
        WHERE hpp.Fecha_ini < DATEADD(HOUR, CAST(? AS INT) + 1, CAST(? AS DATETIME))
          AND hpp.Fecha_fin > DATEADD(HOUR, CAST(? AS INT),     CAST(? AS DATETIME))
          AND CAST(hp.Dia_productivo AS DATE) = ?$rangoSQL
          AND $filtrosSQL
        ORDER BY hpp.Fecha_ini
    ";
    $rows = fetchAll('mapex', $sql, $params);
    $out = [];
    foreach ($rows as $r) {
        $segs = (int) $r['segundos'];
        $fi = (string) $r['fecha_ini'];
        $codRef = isset($r['cod_referencia']) ? (string) $r['cod_referencia'] : '';
        $refDes = isset($r['referencia'])     ? (string) $r['referencia']     : '';
        $out[] = [
            'cod_maquina'    => (string) $r['cod_maquina'],
            'maquina'        => (string) ($r['maquina'] ?: $r['cod_maquina']),
            'cod_referencia' => $codRef,
            'referencia'     => $refDes ?: $codRef,
            'fecha_ini'      => $fi,
            'fecha_fin'      => (string) $r['fecha_fin'],
            'hora_ini'       => substr($fi, 11, 8), // HH:MM:SS
            'segundos'       => $segs,
            'minutos'        => round($segs / 60, 1),
            'horas'          => round($segs / 3600, 2),
        ];
    }
    return $out;
}
