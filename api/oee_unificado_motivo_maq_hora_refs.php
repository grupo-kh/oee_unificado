<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

/**
 * Referencias que causaron un MOTIVO de paro en una MÁQUINA dentro de una franja
 * horaria (reparto por solape horario, como en oee_unificado_motivo_drill por_hora).
 *
 * Sirve al drill: general → motivo → máquina → distribución horaria → (clic slot)
 * → "¿qué referencia se fabricaba durante ese paro?".
 *
 * GET (filtro temporal resuelto por resolverRango, ver helpers.php):
 *   modo=jornada (defecto): fecha_desde, fecha_hasta (jornadas YYYY-MM-DD)
 *   modo=rango: desde_dt, hasta_dt (YYYY-MM-DD HH:MM, hasta exclusivo) → paros por Fecha_ini
 *   turnos       (CSV M,T,N)         opcional
 *   motivo       (Desc_paro)         obligatorio
 *   cod_maquina  (Cod_maquina)       obligatorio
 *   hora_desde, hora_hasta (0-23)    franja inclusiva; o `hora` para una sola
 *
 * Devuelve:
 *   { cod_maquina, motivo, hora_desde, hora_hasta,
 *     referencias: [ { cod_referencia, referencia, horas, minutos, num_paros }, ... ] }
 */
try {
    // Filtro temporal unificado (modo jornada / rango). Sin defaults para que fecha_desde/hasta
    // sigan siendo obligatorias en modo jornada. OJO: aquí hora_desde/hora_hasta son SLOTS
    // enteros 0-23 (contrato propio de este endpoint), no la franja HH:MM legado: resolverRango
    // no los reconoce como franja (no pasan su validación HH:MM) y este fichero no usa
    // $rango['hora_*'], así que ambos contratos conviven sin interferir.
    $rango  = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde = $rango['fdesde'];
    $fhasta = $rango['fhasta'];
    $motivo = trim((string) ($_GET['motivo'] ?? ''));
    $cod    = trim((string) ($_GET['cod_maquina'] ?? ''));
    // id_paro (opcional): ver el mismo parámetro en oee_unificado_motivo_drill.php — solo lo
    // manda el gráfico GENERAL de disponibilidad/oee, para desambiguar motivos que comparten
    // Desc_paro con Id_paro/Actividad distintos.
    $idParo = isset($_GET['id_paro']) && $_GET['id_paro'] !== '' ? (int) $_GET['id_paro'] : null;

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');
    if ($motivo === '') jsonError('motivo requerido');
    if ($cod === '')    jsonError('cod_maquina requerido');

    $hd = isset($_GET['hora_desde']) ? (int)$_GET['hora_desde'] : (isset($_GET['hora']) ? (int)$_GET['hora'] : 0);
    $hh = isset($_GET['hora_hasta']) ? (int)$_GET['hora_hasta'] : (isset($_GET['hora']) ? (int)$_GET['hora'] : 23);
    $hd = max(0, min(23, $hd));
    $hh = max(0, min(23, $hh));
    if ($hd > $hh) { $t = $hd; $hd = $hh; $hh = $t; }

    $turnos = $rango['turnos'];

    // Filtro de fechas según el modo: jornada → Dia_productivo (mismo SQL de siempre);
    // rango → Fecha_ini del paro dentro de [desde_dt, hasta_dt). El reparto por slot
    // horario (DATEPART sobre slot_ini) es independiente del modo.
    [$fechaSQL, $fechaParams] = filtroJornadaOrRango('hp.Dia_productivo', 'hpp.Fecha_ini', $rango);
    $where = [
        $fechaSQL,
        "cp.Cod_paro <> 11",
        "hpp.Fecha_fin IS NOT NULL",
        $idParo !== null ? "cp.Id_paro = ?" : "cp.Desc_paro = ?",
        "mq.Cod_maquina = ?",
    ];
    $params = array_merge($fechaParams, [$idParo !== null ? $idParo : $motivo, $cod]);
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "ct.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }

    // CTE de paros → buckets horarios (solape) → filtro de franja → agregado por referencia.
    $sql = "
        WITH paros AS (
            SELECT prod.Cod_producto AS cod_ref,
                   prod.Desc_producto AS ref,
                   hpp.Fecha_ini, hpp.Fecha_fin
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro     cp   ON cp.Id_paro      = hpp.Id_paro
            INNER JOIN his_prod     hp   ON hp.Id_his_prod  = hpp.Id_his_prod
            INNER JOIN cfg_maquina  mq   ON mq.Id_maquina   = hp.Id_maquina
            INNER JOIN cfg_turno    ct   ON ct.Id_turno     = hp.Id_turno
            LEFT  JOIN his_fase     fa   ON fa.Id_his_fase  = hp.Id_his_fase
            LEFT  JOIN his_of       o    ON o.Id_his_of     = fa.Id_his_of
            LEFT  JOIN cfg_producto prod ON prod.Id_producto = o.Id_producto
            WHERE " . implode(' AND ', $where) . "
        ),
        hour_slots AS (
            SELECT p.cod_ref, p.ref, p.Fecha_ini, p.Fecha_fin,
                   DATEADD(HOUR, DATEDIFF(HOUR, 0, p.Fecha_ini) + n.h, 0) AS slot_ini
            FROM paros p
            CROSS JOIN (VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9),(10),(11),
                               (12),(13),(14),(15),(16),(17),(18),(19),(20),(21),(22),(23)) n(h)
            WHERE DATEADD(HOUR, DATEDIFF(HOUR, 0, p.Fecha_ini) + n.h, 0) < p.Fecha_fin
        )
        SELECT cod_ref,
               MAX(ref) AS ref,
               SUM(DATEDIFF(SECOND,
                   CASE WHEN Fecha_ini > slot_ini                   THEN Fecha_ini ELSE slot_ini END,
                   CASE WHEN Fecha_fin < DATEADD(HOUR, 1, slot_ini) THEN Fecha_fin ELSE DATEADD(HOUR, 1, slot_ini) END
               )) AS segundos,
               COUNT(DISTINCT Fecha_ini) AS num_paros
        FROM hour_slots
        WHERE DATEPART(HOUR, slot_ini) BETWEEN ? AND ?
        GROUP BY cod_ref
        HAVING SUM(DATEDIFF(SECOND,
                   CASE WHEN Fecha_ini > slot_ini                   THEN Fecha_ini ELSE slot_ini END,
                   CASE WHEN Fecha_fin < DATEADD(HOUR, 1, slot_ini) THEN Fecha_fin ELSE DATEADD(HOUR, 1, slot_ini) END
               )) > 0
        ORDER BY segundos DESC
    ";
    $params[] = $hd;
    $params[] = $hh;

    $rows = fetchAll('mapex', $sql, $params);
    $refs = [];
    foreach ($rows as $r) {
        $seg = (int) $r['segundos'];
        $cr  = (string) ($r['cod_ref'] ?? '');
        $refs[] = [
            'cod_referencia' => $cr,
            'referencia'     => (string) ($r['ref'] ?: ($cr !== '' ? $cr : '(sin referencia)')),
            'horas'          => round($seg / 3600, 2),
            'minutos'        => round($seg / 60, 1),
            'num_paros'      => (int) $r['num_paros'],
        ];
    }

    // Solo tablas base filtradas por Fecha_ini: cálculo exacto en ambos modos.
    $rango['calculo'] = 'exacto';
    jsonOk([
        'cod_maquina' => $cod,
        'motivo'      => $motivo,
        'hora_desde'  => $hd,
        'hora_hasta'  => $hh,
        'referencias' => $refs,
        'rango_efectivo' => rangoEfectivoJson($rango),
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
