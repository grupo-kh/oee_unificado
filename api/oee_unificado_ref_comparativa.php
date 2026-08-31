<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/oee_unificado_ref_historico.php_data.php';

/**
 * Comparativa de rendimiento de OFs por máquina (misma referencia).
 *
 * GET: cod_producto (req), modo (jornada|rango), fecha_desde, fecha_hasta (req en jornada),
 *      desde_dt, hasta_dt (modo rango). NO acepta turnos (comparativa siempre M+T+N).
 *
 * Devuelve:
 *   - ofs:               (mismo shape que en histórico) — base del gráfico vertical
 *   - maquinas_distintas: [{cod_maquina, maquina}] — series del chart
 *   - stats:  { mejor, peor, promedio, total_nok, top3, bot3 }
 *   - rango_efectivo
 */

try {
    $codProd = (string) ($_GET['cod_producto'] ?? '');
    // Filtro temporal unificado (jornada o rango continuo). Se conservan los
    // nombres históricos para que en modo jornada el SQL sea el de siempre.
    // Los defaults vacíos mantienen el 400 histórico si faltan las fechas.
    $rango   = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    // Este endpoint no filtra por turnos (nunca lo ha hecho): se descartan los que
    // pudieran llegar para que ni la consulta ni la etiqueta los reflejen.
    if (!empty($rango['turnos'])) { $rango['turnos'] = []; $rango['etiqueta'] = etiquetaRango($rango); }
    $fdesde  = $rango['fdesde'];
    $fhasta  = $rango['fhasta'];

    if ($codProd === '') jsonError('cod_producto requerido');
    try { refHistValidarRango($fdesde, $fhasta); } catch (Throwable $e) { jsonError($e->getMessage()); }

    $prod    = refHistFetchProducto($codProd);
    // La consulta his_prod vive en la librería compartida _data.php. Si esa librería
    // admite el filtro unificado (último parámetro ?array $rango) se le pasa y en
    // modo rango recorta por hp.Fecha_ini; si aún no lo admite, en modo rango no
    // alineado el resultado se amplía a las jornadas cubiertas (calculo='jornadas').
    $fnOfs = new ReflectionFunction('refHistFetchOfsConMaquinas');
    $libRango = $fnOfs->getNumberOfParameters() >= 4 && $fnOfs->getParameters()[3]->getName() === 'rango';
    if ($libRango) {
        $ofs = refHistFetchOfsConMaquinas($codProd, $fdesde, $fhasta, $rango);
    } else {
        if ($rango['modo'] === 'rango' && !$rango['alineado']) $rango['calculo'] = 'jornadas';
        $ofs = refHistFetchOfsConMaquinas($codProd, $fdesde, $fhasta);
    }
    $stats   = refHistComparativaStats($ofs);
    $ranking = refHistMaquinaRanking($ofs);

    // Máquinas distintas para series del chart
    $maqs = [];
    foreach ($ofs as $of) {
        foreach ($of['maquinas'] as $m) {
            $maqs[$m['cod_maquina']] = ['cod_maquina' => $m['cod_maquina'], 'maquina' => $m['maquina']];
        }
    }
    $maqs = array_values($maqs);
    usort($maqs, fn($a, $b) => strcmp($a['maquina'], $b['maquina']));

    jsonOk([
        'cod_producto'       => $prod['cod_producto'],
        'desc_producto'      => $prod['desc_producto'],
        'rango'              => ['desde' => $fdesde, 'hasta' => $fhasta],
        'ofs'                => $ofs,
        'maquinas_distintas' => $maqs,
        'stats'              => $stats,
        'maquina_ranking'    => $ranking,
        'rango_efectivo'     => rangoEfectivoJson($rango),
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
