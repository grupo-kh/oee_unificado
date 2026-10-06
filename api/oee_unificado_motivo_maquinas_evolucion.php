<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
// Reutiliza motivosEvolucionBuckets() (genera el eje X continuo con su 'tipo' de día).
// El require NO dispara la salida del otro endpoint (su guard comprueba SCRIPT_FILENAME).
require_once __DIR__ . '/oee_unificado_motivos_evolucion.php';

/**
 * Evolución temporal de un MOTIVO de paro repartido por MÁQUINA.
 *
 * Para el motivo, rango, sección y turnos dados, agrega las horas de paro por
 * MÁQUINA (cfg_maquina.Desc_maquina) y por BUCKET temporal (día/semana/mes).
 * Es la "vista por máquinas" del formulario de evolución: cada serie es una
 * máquina afectada por ese motivo a lo largo del tiempo.
 *
 * Mismos filtros que el resto del formulario (excluye paro 11 y actividad 1) más
 * el motivo concreto. El eje de buckets es idéntico al de la vista por motivos
 * (misma función), de modo que ambas vistas comparten escala y cuadran.
 *
 * GET: fecha_desde, fecha_hasta (req), seccion (selección múltiple: CSV o
 *      array de VARILLAS/TROQUELADOS; vacío o 'TODAS' = todas las secciones),
 *      turnos (CSV M,T,N), granularidad (day|week|month, req), motivo (req).
 * Devuelve: {
 *   granularidad, seccion, motivo,
 *   buckets:  [{key, label, tipo}],
 *   maquinas: [{cod_maquina, maquina, total_horas, serie:[{key, horas}]}]   // peso desc
 * }
 */
function motivoMaquinasEvolucionData(): array
{
    // Filtro temporal unificado (modo jornada / modo rango); defaults vacíos para conservar
    // la validación histórica. Eje X = jornadas cubiertas en ambos modos (como la vista por motivos).
    $rango   = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde  = $rango['fdesde'];
    $fhasta  = $rango['fhasta'];
    // Selección múltiple de secciones (CSV o array; vacío/'TODAS' = todas), igual
    // que el resto del formulario (oee_unificado_motivos_evolucion.php).
    $secciones = parseSecciones(['VARILLAS','TROQUELADOS']);
    $todasSec  = empty($secciones) && seccionEsTodas();
    // grupo=SOLDADORAS: subconjunto de máquinas dentro de VARILLAS.
    $grupo   = parseGrupoMaquina($secciones, $todasSec);
    $gran    = (string) getParam('granularidad', 'day');
    $motivo  = (string) getParam('motivo', '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) throw new Exception('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) throw new Exception('fecha_hasta inválida');
    if ($fdesde > $fhasta) throw new Exception('fecha_desde no puede ser posterior a fecha_hasta');
    if (!in_array($gran, ['day','week','month'], true)) throw new Exception('granularidad inválida (day|week|month)');
    // motivo vacío = TODOS los motivos (sumatorio por máquina). Si llega un motivo,
    // se filtra por ese Desc_paro concreto.
    $todos = ($motivo === '');
    $turnos = $rango['turnos'];

    // Bucket SQL según granularidad (idéntico a la vista por motivos), sobre Dia_productivo.
    if ($gran === 'day') {
        $bucketSQL = "CAST(hp.Dia_productivo AS DATE)";
    } elseif ($gran === 'week') {
        $bucketSQL = "DATEADD(WEEK, DATEDIFF(WEEK, 0, hp.Dia_productivo), 0)";
    } else {
        $bucketSQL = "DATEADD(MONTH, DATEDIFF(MONTH, 0, hp.Dia_productivo), 0)";
    }

    // Filtros idénticos a la DISPONIBILIDAD de oee_unificado_v2 (oee_unificado_motivo_drill.php):
    // solo se excluye el paro 11 (CERRADA), NO la actividad CERRADA (Id=1), para que las
    // horas por máquina cuadren con la pantalla principal para un mismo motivo/rango.
    // Modo jornada: Dia_productivo BETWEEN (histórico). Modo rango: recorte por hpp.Fecha_ini
    // en [desde_dt, hasta_dt) (paro entero, sin prorrateo); el bucket sigue siendo la jornada.
    [$fFecha, $pFecha] = filtroJornadaOrRango('hp.Dia_productivo', 'hpp.Fecha_ini', $rango);
    $where  = [
        $fFecha,
        "cp.Cod_paro <> 11",
        "hpp.Fecha_fin IS NOT NULL",
    ];
    $params = $pFecha;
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
            $bucketSQL AS bucket_start,
            mq.Cod_maquina  AS cod_maquina,
            mq.Desc_maquina AS maquina,
            SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE " . implode(' AND ', $where) . "
        GROUP BY $bucketSQL, mq.Cod_maquina, mq.Desc_maquina
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
    ";
    $rows = fetchAll('mapex', $sql, $params);

    // Acumular por máquina y bucket, filtrando por sección en PHP (igual que el resto).
    $porMaq  = [];   // cod => [bucketKey => horas]
    $pesoMaq = [];   // cod => horas totales
    $nombre  = [];   // cod => Desc_maquina
    foreach ($rows as $r) {
        $maq = (string) $r['maquina'];
        if (!PlanAttainmentAgg::maquinaPasaFiltroSeccion(PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$maq] ?? null, $secciones, $todasSec, $maq, $grupo)) continue;
        $cod = (string) $r['cod_maquina'];
        $bk  = substr((string) $r['bucket_start'], 0, 10);
        $h   = (int) $r['segundos'] / 3600.0;
        $porMaq[$cod][$bk] = ($porMaq[$cod][$bk] ?? 0) + $h;
        $pesoMaq[$cod]     = ($pesoMaq[$cod] ?? 0) + $h;
        $nombre[$cod]      = $maq ?: $cod;
    }

    // Eje X: buckets continuos (misma función y forma que la vista por motivos).
    $buckets = motivosEvolucionBuckets($fdesde, $fhasta, $gran);

    // Máquinas ordenadas por peso desc (desempate por nombre para estabilidad).
    $codsOrden = array_keys($pesoMaq);
    usort($codsOrden, function ($a, $b) use ($pesoMaq, $nombre) {
        $pa = $pesoMaq[$a]; $pb = $pesoMaq[$b];
        return $pa === $pb ? strcmp($nombre[$a] ?? $a, $nombre[$b] ?? $b) : $pb <=> $pa;
    });

    $maquinas = [];
    foreach ($codsOrden as $cod) {
        $serie = [];
        $totalSerie = 0.0;
        foreach ($buckets as $b) {
            $h = round($porMaq[$cod][$b['key']] ?? 0, 2);
            $serie[] = ['key' => $b['key'], 'horas' => $h];
            $totalSerie += $h;
        }
        $maquinas[] = [
            'cod_maquina' => $cod,
            'maquina'     => $nombre[$cod] ?? $cod,
            'total_horas' => round($totalSerie, 2),
            'serie'       => $serie,
        ];
    }

    return [
        'granularidad'   => $gran,
        'seccion'        => $todasSec ? 'TODAS' : implode(',', $secciones),
        'motivo'         => $motivo,
        'buckets'        => $buckets,
        'maquinas'       => $maquinas,
        'rango_efectivo' => rangoEfectivoJson($rango),
    ];
}

// Endpoint JSON (no se dispara si el archivo se incluye desde una sonda/otro script).
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    try {
        jsonOk(motivoMaquinasEvolucionData());
    } catch (Exception $e) {
        jsonError('Error: ' . $e->getMessage(), 500);
    }
}
