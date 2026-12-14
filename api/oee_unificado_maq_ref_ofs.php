<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * OFs de una referencia fabricada en una máquina (sección Rendimiento).
 * Por OF: fecha, OEE %, piezas fabricadas, OK, NOK.
 * OEE con el criterio de la Night Letter (lib/OeeNL.php): D × R × Q con
 * R = (M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO) / (M + PPERF + PCALIDAD) y Q = M_OK_TEO / DCALIDAD.
 *
 * GET: cod_maquina, cod_producto (req), modo (jornada|rango), fecha_desde, fecha_hasta
 *      (req en jornada), desde_dt, hasta_dt (modo rango), turnos (CSV opt)
 * Devuelve: { ofs: [{ cod_of, fecha, oee, piezas, ok, nok }], rango_efectivo }
 */
try {
    $cod     = trim((string)($_GET['cod_maquina'] ?? ''));
    $codProd = trim((string)($_GET['cod_producto'] ?? ''));
    // Filtro temporal unificado (jornada o rango continuo). Se conservan los
    // nombres históricos para que en modo jornada el SQL sea el de siempre.
    // Los defaults vacíos mantienen el 400 histórico si faltan las fechas.
    $rango   = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde  = $rango['fdesde'];
    $fhasta  = $rango['fhasta'];
    if ($cod === '' || $codProd === '') jsonError('cod_maquina y cod_producto requeridos');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');
    $turnos = $rango['turnos'];

    // F_his_ct solo agrega por jornada completa y OeeHorario no agrupa por OF, así
    // que en modo rango se consultan las jornadas CUBIERTAS por el rango
    // (fdesde..fhasta). Si el rango no está alineado a las 22:30 el resultado
    // se amplía a jornadas completas y se marca calculo='jornadas'.
    if ($rango['modo'] === 'rango' && !$rango['alineado']) $rango['calculo'] = 'jornadas';

    $where  = ["CAST(oee.TimePeriod AS DATE) BETWEEN ? AND ?", "oee.WorkGroup = ?", "LTRIM(RTRIM(oee.Cod_producto)) = ?"];
    $params = [$fdesde, $fhasta, $cod, $codProd];
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "oee.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    $sql = "
        SELECT oee.Cod_OF AS cod_of, MIN(oee.Fecha_inicio) AS fecha,
               SUM(oee.Unidades_OK) AS ok, SUM(oee.Unidades_NOK) AS nok, SUM(oee.Unidades_Total) AS total,
               SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOT, SUM(oee.M_OK_TEO) AS MOKT,
               SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC, SUM(oee.PNP) AS PNP,
               SUM(oee.M_REPRO_TEO) AS MR, SUM(oee.DCALIDAD) AS DC
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, WO, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE " . implode(' AND ', $where) . "
        GROUP BY oee.Cod_OF
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
    ";
    $rows = fetchAll('mapex', $sql, array_merge([$fdesde, $fhasta], $params));

    $ofs = [];
    foreach ($rows as $r) {
        $M = (float)$r['M']; $MOT = (float)$r['MOT']; $MOKT = (float)$r['MOKT'];
        $PP = (float)$r['PP']; $PC = (float)$r['PC']; $PNP = (float)$r['PNP'];
        $oee = OeeNL::calc($M, $MOT, $MOKT, $PP, $PC, $PNP,
                           (float)$r['MR'], (float)$r['DC'])['oee'] * 100;
        $ofs[] = [
            'cod_of' => (string)$r['cod_of'],
            'fecha'  => substr((string)$r['fecha'], 0, 19),
            'oee'    => round($oee, 1),
            'piezas' => (int)$r['total'],
            'ok'     => (int)$r['ok'],
            'nok'    => (int)$r['nok'],
        ];
    }
    usort($ofs, fn($a, $b) => strcmp($b['fecha'], $a['fecha']));   // más reciente primero

    jsonOk(['ofs' => $ofs, 'rango_efectivo' => rangoEfectivoJson($rango)]);
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
