<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * Evolución OEE para OEE Unificado.
 *
 * Granularidad automática:
 *   - rango ≤  90 días → día
 *   - rango  91-365 días → semana (lunes inicio)
 *   - rango > 365 días  → mes
 *
 * Parámetros:
 *   - fecha_desde, fecha_hasta (YYYY-MM-DD)
 *   - turnos  (CSV: M,T,N) — vacío = todos
 *   - excl    (CSV cod_maquina excluidas)
 *   - seccion (CSV: VARILLAS,TROQUELADOS | 'TODAS' | '' = todas) — filtra máquinas
 *
 * Devuelve:
 *   - granularidad: "DAY" | "WEEK" | "MONTH"
 *   - seccion: "TODAS" o el CSV de secciones elegidas
 *   - periodos: [{ bucket_start, label, oee, disponibilidad, rendimiento, calidad,
 *                  tipo_dia ('normal'|'weekend'|'holiday'  ·  solo DAY) }, ...]
 *   - festivos: [YYYY-MM-DD, ...] (festivos del rango, info para el cliente)
 *
 * OEE con el criterio de la Night Letter (lib/OeeNL.php):
 *   D = ΣM / Σ(M + PNP) · R = Σ(M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO) / Σ(M + PPERF + PCALIDAD)
 *   Q = ΣM_OK_TEO / ΣDCALIDAD · OEE = D × R × Q
 * Cada bucket (día/semana/mes) es una unidad de agregación: solo suman las máquinas que
 * cuentan en la Night Letter (OeeNL::cuenta, umbral de 900 s de M + PNP por máquina y bucket).
 * Con cod_maquina (detalle de una máquina) se muestra la serie de esa máquina sin ese filtro.
 */

/**
 * Festivos relevantes para la Comunidad Valenciana dentro del rango.
 * Combina:
 *   - Nacionales fijos (9 fechas).
 *   - Móviles nacionales: Jueves Santo y Viernes Santo.
 *   - Autonómicos CV: 19-mar (San José), Lunes de Pascua (Easter+1),
 *     San Vicente Ferrer (Easter+8) y 9-oct (Día Comunitat Valenciana).
 *
 * Si un festivo cae en domingo, según calendario laboral oficial puede
 * trasladarse al lunes siguiente; ese matiz no se contempla aquí —
 * marcamos la fecha original como festiva.
 */
function _evolFestivosCV(string $desde, string $hasta): array
{
    $set = [];
    $aIni = (int) substr($desde, 0, 4);
    $aFin = (int) substr($hasta, 0, 4);
    for ($y = $aIni; $y <= $aFin; $y++) {
        // Nacionales fijos
        foreach (['01-01','01-06','05-01','08-15','10-12','11-01','12-06','12-08','12-25'] as $md) {
            $set["$y-$md"] = true;
        }
        // Autonómicos CV (fijos)
        foreach (['03-19','10-09'] as $md) {
            $set["$y-$md"] = true;
        }
        // Móviles (dependen de la Pascua)
        if (function_exists('easter_date')) {
            $easterTs = easter_date($y);
            $set[date('Y-m-d', strtotime('-3 days', $easterTs))] = true; // Jueves Santo
            $set[date('Y-m-d', strtotime('-2 days', $easterTs))] = true; // Viernes Santo
            $set[date('Y-m-d', strtotime('+1 day',  $easterTs))] = true; // Lunes de Pascua (CV)
            $set[date('Y-m-d', strtotime('+8 days', $easterTs))] = true; // San Vicente Ferrer (CV)
        }
    }
    // Filtra al rango pedido
    $out = [];
    foreach (array_keys($set) as $d) {
        if ($d >= $desde && $d <= $hasta) $out[] = $d;
    }
    sort($out);
    return $out;
}

/**
 * Bucket (YYYY-MM-DD) al que pertenece una jornada, con el MISMO corte que el $bucketSQL
 * de la consulta F_his_ct, para que la serie recalculada y la exacta compartan eje:
 *   WEEK  = DATEADD(WEEK, DATEDIFF(WEEK, 0, x), 0): lunes de la semana, salvo el domingo,
 *           que DATEDIFF(WEEK) (corte fijo en domingo) ya cuenta en la semana siguiente.
 *   MONTH = DATEADD(MONTH, DATEDIFF(MONTH, 0, x), 0): día 1 del mes.
 */
function _evolBucketDeJornada(string $dia, string $granularidad): string
{
    if ($granularidad === 'DAY') return $dia;
    $dt = new DateTime($dia);
    if ($granularidad === 'WEEK') {
        $n = (int)$dt->format('N'); // 1=Lun … 7=Dom
        $dt->modify($n === 7 ? '+1 day' : '-' . ($n - 1) . ' days');
    } else {
        $dt->modify('first day of this month');
    }
    return $dt->format('Y-m-d');
}

/**
 * Modo rango NO alineado a jornadas: F_his_ct no desglosa por hora, así que las magnitudes
 * se recalculan desde his_prod/his_prod_paro con OeeHorario (mismo criterio que la pantalla
 * principal con rango continuo) por jornada y máquina, se filtran por máquina/sección en PHP
 * y se agregan por bucket y máquina. Devuelve filas con la misma forma que la consulta F_his_ct
 * (bucket_start, cod, M, MOT, MOKT, PPERF, PCALIDAD, PNP) para no tocar el resto del flujo.
 * Sin M_REPRO_TEO/DCALIDAD (OeeNL usa MR = 0 y DC = MOT + PC).
 */
function _evolRecalculoPorBucket(array $rango, array $turnos, array $excl, string $codMaqFiltro,
    array $descsSeccion, string $granularidad): array
{
    require_once __DIR__ . '/../lib/OeeHorario.php';
    $filas = OeeHorario::magnitudesPorClave($rango['fdesde'], $rango['fhasta'], '', '', $turnos, $excl,
        'dia_maquina', [$rango['desde_dt'], $rango['hasta_dt']]);
    $descSet = array_flip($descsSeccion);
    $acc = [];
    foreach ($filas as $f) {
        if ($codMaqFiltro !== '' && trim($f['cod_maquina']) !== $codMaqFiltro) continue;
        if (!empty($descsSeccion) && !isset($descSet[$f['maquina']])) continue;
        $bk  = _evolBucketDeJornada($f['dia'], $granularidad);
        $cod = trim((string)$f['cod_maquina']);
        $k   = $bk . '|' . $cod;
        if (!isset($acc[$k])) {
            $acc[$k] = ['bucket_start' => $bk, 'cod' => $cod, 'M' => 0, 'MOT' => 0, 'MOKT' => 0, 'PPERF' => 0, 'PCALIDAD' => 0, 'PNP' => 0];
        }
        $acc[$k]['M']        += $f['M'];
        $acc[$k]['MOT']      += $f['M_OKNOK_TEO'];
        $acc[$k]['MOKT']     += $f['M_OK_TEO'];
        $acc[$k]['PPERF']    += $f['PPERF'];
        $acc[$k]['PCALIDAD'] += $f['PCALIDAD'];
        $acc[$k]['PNP']      += $f['PNP'];
    }
    ksort($acc);
    return array_values($acc);
}

/** D/R/C/OEE en % (2 decimales) con las fórmulas de la Night Letter (lib/OeeNL.php). */
function _calcDRCEvol(float $M, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
                      float $MR = 0.0, ?float $DC = null): array {
    return OeeNL::calcPct($M, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC);
}

try {
    // Filtro temporal unificado (modo jornada / modo rango). Los defaults vacíos conservan
    // la validación histórica ("fecha_desde inválida" si no llega). En ambos modos el eje de
    // la serie son las jornadas cubiertas (fdesde..fhasta).
    $rango  = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde = $rango['fdesde'];
    $fhasta = $rango['fhasta'];

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');
    if ($fdesde > $fhasta) jsonError('fecha_desde no puede ser posterior a fecha_hasta');

    $turnos = $rango['turnos'];
    $excl   = getListParam('excl');
    // Filtro opcional por máquina concreta: si llega, la evolución se calcula solo
    // para esa máquina (usado por el drill métrica al clicar una máquina).
    $codMaqFiltro = isset($_GET['cod_maquina']) ? trim((string)$_GET['cod_maquina']) : '';

    // Selección múltiple de secciones. Array vacío = SIN filtro = todas (histórico).
    // parseSecciones ya sanitiza contra la lista permitida; no hace falta validación escalar.
    $secciones = parseSecciones(['VARILLAS', 'TROQUELADOS']);
    $todasSec  = empty($secciones) && seccionEsTodas();
    // grupo=SOLDADORAS: subconjunto de máquinas dentro de VARILLAS.
    $grupo = parseGrupoMaquina($secciones, $todasSec);
    // Si hay secciones concretas (o un subgrupo), lista de DESC de máquinas que pertenecen a ellas
    $descsSeccion = [];
    if (!$todasSec || $grupo !== null) {
        foreach (PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT as $desc => $sec) {
            if (PlanAttainmentAgg::maquinaPasaFiltroSeccion($sec, $secciones, $todasSec, $desc, $grupo)) {
                $descsSeccion[] = $desc;
            }
        }
        if (empty($descsSeccion)) jsonError('Sección sin máquinas configuradas');
    }

    // Granularidad automática
    $dias = (new DateTime($fhasta))->diff(new DateTime($fdesde))->days;
    if ($dias <= 90)       $granularidad = 'DAY';
    elseif ($dias <= 365)  $granularidad = 'WEEK';
    else                   $granularidad = 'MONTH';

    if ($granularidad === 'DAY') {
        $bucketSQL = "CAST(oee.TimePeriod AS DATE)";
    } elseif ($granularidad === 'WEEK') {
        $bucketSQL = "DATEADD(WEEK,  DATEDIFF(WEEK,  0, oee.TimePeriod), 0)";
    } else {
        $bucketSQL = "DATEADD(MONTH, DATEDIFF(MONTH, 0, oee.TimePeriod), 0)";
    }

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
    // Si llega cod_maquina, restringe la evolución a esa única máquina
    if ($codMaqFiltro !== '') {
        $where[] = "oee.WorkGroup = ?";
        $params[] = $codMaqFiltro;
    }
    // Filtro de sección: añade JOIN a cfg_maquina y limita Desc_maquina IN (...)
    $extraJoin = '';
    if (!empty($descsSeccion)) {
        $extraJoin = "LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup";
        $ph = implode(',', array_fill(0, count($descsSeccion), '?'));
        $where[] = "mq.Desc_maquina IN ($ph)";
        $params = array_merge($params, $descsSeccion);
    }
    $whereSQL = implode(' AND ', $where);

    if ($rango['modo'] === 'rango' && !$rango['alineado']) {
        // Rango continuo que no coincide con jornadas completas: F_his_ct solo agrega por
        // jornada, así que la serie se recalcula desde tablas base (cifras aproximadas
        // pero coherentes con la pantalla principal en este mismo modo).
        $rango['calculo'] = 'recalculo';
        $rows = _evolRecalculoPorBucket($rango, $turnos, $excl, $codMaqFiltro, $descsSeccion, $granularidad);
    } else {
        // Modo jornada, o rango alineado a jornadas (fdesde..fhasta ya son esas jornadas): exacto.
        $sql = "
            SELECT
                $bucketSQL          AS bucket_start,
                oee.WorkGroup        AS cod,
                SUM(oee.M)           AS M,
                SUM(oee.M_OKNOK_TEO) AS MOT,
                SUM(oee.M_OK_TEO)    AS MOKT,
                SUM(oee.PPERF)       AS PPERF,
                SUM(oee.PCALIDAD)    AS PCALIDAD,
                SUM(oee.PNP)         AS PNP,
                SUM(oee.M_REPRO_TEO) AS MR,
                SUM(oee.DCALIDAD)    AS DC
            FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                          ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
            $extraJoin
            WHERE $whereSQL
            GROUP BY $bucketSQL, oee.WorkGroup
            ORDER BY $bucketSQL
        ";
        $allParams = array_merge([$fdesde, $fhasta], $params);
        $rows = fetchAll('mapex', $sql, $allParams);
    }

    // Suma por bucket en PHP (filas bucket × máquina). En la serie agregada solo suman las
    // máquinas que cuentan en la Night Letter en ESE bucket; con cod_maquina (detalle de una
    // máquina) se suma esa máquina tal cual. Los buckets sin ninguna máquina que cuente no
    // se devuelven (igual que antes los buckets sin datos).
    $porBucket = [];
    foreach ($rows as $r) {
        $cod = trim((string)$r['cod']);
        $M = (float)$r['M']; $PNP = (float)$r['PNP'];
        if ($codMaqFiltro === '' && !OeeNL::cuenta($cod, $M, $PNP)) continue;
        $bk = substr((string)$r['bucket_start'], 0, 10);
        $porBucket[$bk] ??= ['bucket_start' => $bk, 'M' => 0.0, 'MOT' => 0.0, 'MOKT' => 0.0,
                             'PPERF' => 0.0, 'PCALIDAD' => 0.0, 'PNP' => 0.0, 'MR' => 0.0, 'DC' => 0.0];
        $MOT = (float)$r['MOT']; $PC = (float)$r['PCALIDAD']; $MR = (float)($r['MR'] ?? 0);
        $porBucket[$bk]['M']        += $M;
        $porBucket[$bk]['MOT']      += $MOT;
        $porBucket[$bk]['MOKT']     += (float)$r['MOKT'];
        $porBucket[$bk]['PPERF']    += (float)$r['PPERF'];
        $porBucket[$bk]['PCALIDAD'] += $PC;
        $porBucket[$bk]['PNP']      += $PNP;
        $porBucket[$bk]['MR']       += $MR;
        // Recálculo (OeeHorario) sin DCALIDAD: DC = MOT + PC (+ MR = 0), como OeeNL por defecto.
        $porBucket[$bk]['DC']       += isset($r['DC']) ? (float)$r['DC'] : $MOT + $PC + $MR;
    }
    ksort($porBucket);
    $rows = array_values($porBucket);

    // Festivos del rango (solo aplican a granularidad DAY) — Comunidad Valenciana
    $festivos = ($granularidad === 'DAY')
        ? _evolFestivosCV($fdesde, $fhasta)
        : [];
    $festivosSet = array_flip($festivos);

    // Construir periodos con etiqueta + DRC/OEE
    $periodos = [];
    $meses = ['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];
    foreach ($rows as $r) {
        $bucketDate = substr((string)$r['bucket_start'], 0, 10); // YYYY-MM-DD
        $drc = _calcDRCEvol(
            (float)$r['M'], (float)$r['MOT'], (float)$r['MOKT'],
            (float)$r['PPERF'], (float)$r['PCALIDAD'], (float)$r['PNP'],
            (float)$r['MR'], (float)$r['DC']
        );
        $dt = new DateTime($bucketDate);
        if ($granularidad === 'DAY') {
            $label = $dt->format('d/m');
        } elseif ($granularidad === 'WEEK') {
            $label = 'S' . $dt->format('W') . ' (' . $dt->format('d/m') . ')';
        } else {
            $label = $meses[(int)$dt->format('n') - 1] . ' ' . $dt->format('Y');
        }
        // Tipo de día (solo tiene sentido para granularidad DAY)
        $tipoDia = 'normal';
        if ($granularidad === 'DAY') {
            $dow = (int)$dt->format('N'); // 1=Lun ... 7=Dom
            if (isset($festivosSet[$bucketDate])) $tipoDia = 'holiday';
            elseif ($dow >= 6)                    $tipoDia = 'weekend';
        }
        $periodos[] = array_merge([
            'bucket_start' => $bucketDate,
            'label'        => $label,
            'tipo_dia'     => $tipoDia,
        ], $drc);
    }

    jsonOk([
        'granularidad'   => $granularidad,
        'seccion'        => $todasSec ? 'TODAS' : implode(',', $secciones),
        'periodos'       => $periodos,
        'festivos'       => $festivos,
        'rango_efectivo' => rangoEfectivoJson($rango),
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
