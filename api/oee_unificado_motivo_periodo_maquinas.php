<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';

/**
 * Reparto por máquina de un motivo de paro dentro de un bucket temporal concreto.
 * Alimenta el popup que se abre al clicar un punto del gráfico de evolución de
 * motivos. El rango efectivo del reparto es la intersección entre el bucket
 * (1 día / 7 días / 1 mes desde `bucket`) y el intervalo global [fecha_desde,
 * fecha_hasta], para no contar días fuera del intervalo en buckets de borde.
 *
 * Filtros como la disponibilidad de oee_unificado_v2 (solo excluye paro 11) + el motivo dado.
 *
 * GET: fecha_desde, fecha_hasta (req), seccion, turnos (CSV),
 *      motivo (req, Desc_paro), bucket (req, YYYY-MM-DD inicio del bucket),
 *      granularidad (day|week|month, req).
 */
function motivoPeriodoMaquinasData(): array
{
    // Filtro temporal unificado (modo jornada / modo rango); defaults vacíos para conservar
    // la validación histórica. fdesde/fhasta = jornadas cubiertas del intervalo global.
    $rango  = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde = $rango['fdesde'];
    $fhasta = $rango['fhasta'];
    // Selección múltiple de secciones (CSV o array; vacío/'TODAS' = todas), igual
    // que la vista de evolución de la que cuelga este drill.
    $secciones = parseSecciones(['VARILLAS','TROQUELADOS']);
    $todasSec  = empty($secciones) && seccionEsTodas();
    // grupo=SOLDADORAS: subconjunto de máquinas dentro de VARILLAS.
    $grupo = parseGrupoMaquina($secciones, $todasSec);
    $gran = (string) getParam('granularidad', 'day');
    $motivo = (string) getParam('motivo', '');
    $bucket = (string) getParam('bucket', '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) throw new Exception('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) throw new Exception('fecha_hasta inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bucket)) throw new Exception('bucket inválido');
    if (!in_array($gran, ['day','week','month'], true)) throw new Exception('granularidad inválida');
    // motivo vacío = TODOS los motivos (reparto por máquina del total del bucket).
    $todos = ($motivo === '');
    $turnos = $rango['turnos'];

    // Ancho del bucket → fin (inclusive). El reparto se acota a la intersección
    // con el intervalo global.
    $ini = new DateTime($bucket);
    $fin = clone $ini;
    if ($gran === 'day')       $fin->modify('+0 day');
    elseif ($gran === 'week')  $fin->modify('+6 days');
    else                       $fin->modify('last day of this month');
    $desde = max($bucket, $fdesde);
    $hasta = min($fin->format('Y-m-d'), $fhasta);

    // Filtros como la disponibilidad de oee_unificado_v2: solo excluye paro 11
    // (NO la actividad CERRADA), para que el total del reparto cuadre con el valor
    // del punto clicado (motivos como PARO PLANIFICADO daban 0 con el filtro extra).
    $where  = [
        "CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?",
        "cp.Cod_paro <> 11",
        "hpp.Fecha_fin IS NOT NULL",
    ];
    $params = [$desde, $hasta];
    // Modo rango: además del bucket (jornadas), el MISMO recorte por hpp.Fecha_ini que la
    // serie de la que cuelga este popup, para que el total cuadre con el punto clicado.
    if ($rango['modo'] === 'rango') {
        [$fRango, $pRango] = filtroRangoDt('hpp.Fecha_ini', $rango);
        $where[] = $fRango;
        $params  = array_merge($params, $pRango);
    }
    if (!$todos) {                              // motivo concreto: filtrar por Desc_paro
        $where[]  = "cp.Desc_paro = ?";
        $params[] = $motivo;
    }
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "ct.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }

    $sql = "
        SELECT
            mq.Cod_maquina  AS cod_maquina,
            mq.Desc_maquina AS maquina,
            SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $where) . "
        GROUP BY mq.Cod_maquina, mq.Desc_maquina
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
    ";
    $rows = fetchAll('mapex', $sql, $params);

    $maquinas = [];
    $total = 0.0;
    foreach ($rows as $r) {
        $maq = (string) $r['maquina'];
        if (!PlanAttainmentAgg::maquinaPasaFiltroSeccion(PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$maq] ?? null, $secciones, $todasSec, $maq, $grupo)) continue;
        $h = (int) $r['segundos'] / 3600.0;
        $maquinas[] = ['cod_maquina' => (string) $r['cod_maquina'], 'maquina' => $maq ?: (string) $r['cod_maquina'], 'horas' => $h];
        $total += $h;
    }
    usort($maquinas, fn($a, $b) => $b['horas'] <=> $a['horas']);
    foreach ($maquinas as &$m) {
        $m['pct'] = $total > 0 ? round($m['horas'] / $total * 100, 1) : 0;
        $m['horas'] = round($m['horas'], 2);
    }
    unset($m);

    return [
        'motivo'         => $motivo,
        'bucket'         => $bucket,
        'granularidad'   => $gran,
        'rango'          => ['desde' => $desde, 'hasta' => $hasta],
        'total_horas'    => round($total, 2),
        'maquinas'       => $maquinas,
        'rango_efectivo' => rangoEfectivoJson(periodoBucketRangoEfectivo($rango, $desde, $hasta)),
    ];
}

/**
 * Rango efectivo de un popup de bucket: la ventana datetime de las jornadas $desde..$hasta
 * (bucket ∩ jornadas cubiertas), recortada en modo rango al [desde_dt, hasta_dt) global.
 * Es lo que ve el usuario en el título del popup; el SQL usa el bucket por Dia_productivo
 * más el recorte global (ver abajo) para cuadrar exactamente con el punto de la serie.
 * Compartida con oee_unificado_maquina_periodo_motivos.php (require_once).
 */
function periodoBucketRangoEfectivo(array $rango, string $desde, string $hasta): array
{
    $r = $rango;
    $r['fdesde'] = $desde;
    $r['fhasta'] = $hasta;
    [$ini, $fin] = rangoDeJornadas($desde, $hasta);
    if ($rango['modo'] === 'rango') {
        $ini = max($ini, $rango['desde_dt']);
        $fin = min($fin, $rango['hasta_dt']);
        $r['alineado'] = substr($ini, 11, 5) === JORNADA_INICIO && substr($fin, 11, 5) === JORNADA_INICIO;
    }
    $r['desde_dt'] = $ini;
    $r['hasta_dt'] = $fin;
    $r['etiqueta'] = etiquetaRango($r);
    return $r;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    try {
        jsonOk(motivoPeriodoMaquinasData());
    } catch (Exception $e) {
        jsonError('Error: ' . $e->getMessage(), 500);
    }
}
