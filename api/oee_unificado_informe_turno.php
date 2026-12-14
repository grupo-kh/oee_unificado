<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/Db.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * Informe OEE Turno: máquinas cuyo OEE del turno queda por debajo del umbral
 * (75% por defecto), con sus referencias fabricadas y el rendimiento de cada
 * una, más la incidencia ya guardada (si existe) para precargar el textarea.
 *
 * Pensado para que el operario/responsable de mto. lo cumplimente al final
 * de SU turno: exige una única jornada (fecha_desde = fecha_hasta) y un
 * único turno (M | T | N), a diferencia del resto de endpoints de esta app
 * que aceptan rangos y multiselección de turnos. No hay login en esta app
 * (a diferencia del módulo de Mantenimiento), así que el autor de cada
 * incidencia se guarda como texto libre (ver oee_incidencia_turno_guardar.php).
 *
 * GET:
 *   - fecha (YYYY-MM-DD, req)      jornada productiva a informar
 *   - turno (M|T|N, req)
 *   - seccion (CSV, opcional)      igual que el resto de endpoints (parseSecciones)
 *   - excl (CSV, opcional)         máquinas excluidas del filtro principal
 *   - umbral (opcional, default 75) % de OEE por debajo del cual se lista una máquina
 *
 * Devuelve:
 *   { fecha, turno, umbral, maquinas: [{
 *       cod_maquina, maquina, disponibilidad, rendimiento, oee, computa_nl, motivo_nl,
 *       referencias: [{ cod, desc, nom_sage, rend, uds_ok, uds_nok, horas, incidencia, operario }]
 *   }] }
 *
 * D/R/OEE por máquina con las fórmulas de la Night Letter (lib/OeeNL.php): el retrabajo
 * (M_REPRO_TEO) suma al numerador de R y cuenta como no calidad. Es una lista por máquina:
 * no hay totales, así que no se filtra por OeeNL::cuenta (computa_nl/motivo_nl solo informan).
 */

function _seccionDeDesc(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

/** D/R/C/OEE de una máquina en % con las fórmulas de la Night Letter (lib/OeeNL.php). */
function _drc(float $M, float $MT, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
              float $MR = 0.0, ?float $DC = null): array {
    $p = OeeNL::calcPct($M, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC);
    return [
        'disponibilidad' => $p['disponibilidad'],
        'rendimiento'    => $p['rendimiento'],
        'calidad'        => $p['calidad'],
        'oee'            => $p['oee'],
    ];
}

try {
    $fecha = (string) getParam('fecha', '');
    $turno = strtoupper((string) getParam('turno', ''));
    $umbral = (float) getParam('umbral', 75);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida (YYYY-MM-DD)');
    if (!in_array($turno, ['M', 'T', 'N'], true)) jsonError('turno inválido (M, T o N)');

    $secciones_in = parseSecciones();
    $todasSec_in  = empty($secciones_in) && seccionEsTodas();
    $grupo_in = parseGrupoMaquina($secciones_in, $todasSec_in);
    $excl = getListParam('excl');

    // ───── 1) D/R/C/OEE por máquina, jornada+turno exactos (F_his_ct) ─────
    $where  = [
        "CAST(oee.TimePeriod AS DATE) = ?",
        "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')",
        "oee.Cod_turno = ?",
    ];
    $params = [$fecha, $turno];
    if (!empty($excl)) {
        $ph = implode(',', array_fill(0, count($excl), '?'));
        $where[] = "oee.WorkGroup NOT IN ($ph)";
        $params = array_merge($params, $excl);
    }
    $whereSQL = implode(' AND ', $where);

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
            SUM(oee.PNP)         AS PNP,
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO,
            SUM(oee.DCALIDAD)    AS DCALIDAD
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE $whereSQL
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
    ";
    $rows = fetchAll('mapex', $sql, array_merge([$fecha, $fecha], $params));

    // CERRADA (Cod_paro=11) no es un paro productivo real, pero F_his_ct ya la excluye
    // del PNP: no se resta otra vez (la doble resta dejaba PNP en 0 y D al 100%).

    $maquinasBajas = []; // cod_maquina => {cod_maquina, maquina, disponibilidad, rendimiento, oee}
    foreach ($rows as $r) {
        $sec = _seccionDeDesc($r['maquina']);
        if (!PlanAttainmentAgg::maquinaPasaFiltroSeccion($sec, $secciones_in, $todasSec_in, $r['maquina'] ?: '', $grupo_in)) continue;

        $pnpAjustado = (float)$r['PNP'];
        $drc = _drc(
            (float)$r['M'], (float)$r['M_Teo'], (float)$r['M_OKNOK_TEO'],
            (float)$r['M_OK_TEO'], (float)$r['PPERF'], (float)$r['PCALIDAD'], $pnpAjustado,
            (float)$r['M_REPRO_TEO'], (float)$r['DCALIDAD']
        );
        if ($drc['oee'] >= $umbral) continue;

        $maquinasBajas[$r['cod_maquina']] = [
            'cod_maquina'    => $r['cod_maquina'],
            'maquina'        => $r['maquina'] ?: $r['cod_maquina'],
            'disponibilidad' => $drc['disponibilidad'],
            'rendimiento'    => $drc['rendimiento'],
            'oee'            => $drc['oee'],
            // ¿Suma esta máquina en los totales de la Night Letter? (informativo, lib/OeeNL.php)
            'computa_nl'     => OeeNL::cuenta($r['cod_maquina'], (float)$r['M'], $pnpAjustado),
            'motivo_nl'      => OeeNL::motivoFuera($r['cod_maquina'], (float)$r['M'], $pnpAjustado),
        ];
    }
    // Peor OEE primero.
    uasort($maquinasBajas, fn($a, $b) => $a['oee'] <=> $b['oee']);

    if (empty($maquinasBajas)) {
        jsonOk(['fecha' => $fecha, 'turno' => $turno, 'umbral' => $umbral, 'maquinas' => []]);
    }

    // ───── 2) Referencias fabricadas por cada máquina baja, con rendimiento ─────
    $codsMaq = array_keys($maquinasBajas);
    $ph = implode(',', array_fill(0, count($codsMaq), '?'));
    $sqlRef = "
        SELECT
            oee.WorkGroup AS cod_maquina,
            LTRIM(RTRIM(oee.Cod_producto)) AS cod_ref, MAX(oee.Desc_producto) AS desc_ref,
            SUM(oee.Unidades_OK) AS ok, SUM(oee.Unidades_NOK) AS nok,
            SUM(oee.Unidades_Total) AS total, SUM(oee.M) AS mseg,
            SUM(oee.M_OKNOK_TEO) AS MOT, SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC,
            SUM(oee.M_REPRO_TEO) AS MR
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, WO, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE CAST(oee.TimePeriod AS DATE) = ? AND oee.Cod_turno = ? AND oee.WorkGroup IN ($ph)
        GROUP BY oee.WorkGroup, LTRIM(RTRIM(oee.Cod_producto))
        HAVING SUM(oee.Unidades_Total) > 0
    ";
    $rowsRef = fetchAll('mapex', $sqlRef, array_merge([$fecha, $fecha, $fecha, $turno], $codsMaq));

    // Nomenclatura SAGE (ReferenciaEdi_) por código, igual que oee_unificado_maq_referencias.php.
    $codsRef = array_values(array_filter(array_map(fn($r) => (string)$r['cod_ref'], $rowsRef), fn($c) => $c !== ''));
    $sageNom = [];
    if (!empty($codsRef)) {
        try {
            foreach (array_chunk(array_unique($codsRef), 500) as $chunk) {
                $phS = implode(',', array_fill(0, count($chunk), '?'));
                foreach (fetchAll('sage',
                    "SELECT LTRIM(RTRIM(CodigoArticulo)) AS c, ReferenciaEdi_ AS edi
                     FROM Articulos WHERE LTRIM(RTRIM(CodigoArticulo)) IN ($phS)", $chunk) as $a)
                    $sageNom[(string)$a['c']] = trim((string)$a['edi']);
            }
        } catch (\Throwable $e) { /* SAGE no disponible */ }
    }

    // ───── 3) Incidencias ya guardadas (Postgres) para precargar el textarea ─────
    $incPorClave = []; // "cod_maquina|cod_producto" => {incidencia, operario}
    try {
        $phPg = implode(',', array_fill(0, count($codsMaq), '?'));
        $incRows = Db::pgFetchAll(
            "SELECT cod_maquina, cod_producto, incidencia, operario
               FROM oee_incidencia_turno
              WHERE fecha = ? AND turno = ? AND cod_maquina IN ($phPg)",
            array_merge([$fecha, $turno], $codsMaq)
        );
        foreach ($incRows as $ir) {
            $incPorClave[$ir['cod_maquina'] . '|' . $ir['cod_producto']] = [
                'incidencia' => $ir['incidencia'],
                'operario'   => $ir['operario'],
            ];
        }
    } catch (\Throwable $e) {
        error_log('oee_unificado_informe_turno incidencias: ' . $e->getMessage());
        // Sin incidencias previas no es un fallo bloqueante: el informe sigue vacío en ese campo.
    }

    foreach ($rowsRef as $r) {
        $cr = (string)$r['cod_ref'];
        $codMaq = $r['cod_maquina'];
        if (!isset($maquinasBajas[$codMaq])) continue;

        $horas = ((float)$r['mseg']) / 3600;
        $M = (float)$r['mseg']; $MOT = (float)$r['MOT']; $PP = (float)$r['PP']; $PC = (float)$r['PC'];
        $MR = (float)$r['MR'];
        // Rendimiento de la referencia con la fórmula de la Night Letter (el retrabajo suma al numerador).
        $rend = OeeNL::calc($M, $MOT, 0.0, $PP, $PC, 0.0, $MR)['r'] * 100;
        $clave = $codMaq . '|' . $cr;
        $prev = $incPorClave[$clave] ?? ($cr === '' ? ($incPorClave[$codMaq . '|'] ?? null) : null);

        $maquinasBajas[$codMaq]['referencias'][] = [
            'cod'        => $cr,
            'desc'       => trim((string)($r['desc_ref'] ?: $cr ?: '(sin referencia)')),
            'nom_sage'   => $sageNom[$cr] ?? '',
            'rend'       => round($rend, 1),
            'uds_ok'     => (int)$r['ok'],
            'uds_nok'    => (int)$r['nok'],
            'horas'      => round($horas, 2),
            'incidencia' => $prev['incidencia'] ?? '',
            'operario'   => $prev['operario'] ?? '',
        ];
    }

    // Ordenar referencias de cada máquina por horas de producción desc (más relevante primero)
    // y garantizar el array (aunque no haya producción registrada, la máquina se lista igual).
    foreach ($maquinasBajas as &$m) {
        if (!isset($m['referencias'])) $m['referencias'] = [];
        usort($m['referencias'], fn($a, $b) => $b['horas'] <=> $a['horas']);
    }
    unset($m);

    jsonOk([
        'fecha'    => $fecha,
        'turno'    => $turno,
        'umbral'   => $umbral,
        'maquinas' => array_values($maquinasBajas),
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
