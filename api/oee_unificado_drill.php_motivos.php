<?php
/**
 * Funciones de motivos reutilizables por el export.
 * Prefijo _export para evitar colisiones de nombres.
 *
 * Filtro temporal: todas reciben $fdesde/$fhasta (jornadas) y $turnos como siempre, más un
 * último parámetro opcional $rango (salida de resolverRango, includes/helpers.php):
 *   - null (llamadas antiguas) → comportamiento histórico exacto (jornada por Dia_productivo).
 *   - modo jornada → mismo SQL que el histórico.
 *   - modo rango → his_prod/his_prod_paro recortados por Fecha_ini en [desde_dt, hasta_dt); las
 *     consultas F_his_ct (rendimiento) solo admiten jornadas completas, así que si el rango no
 *     está alineado se recalculan desde tablas base con OeeHorario (calculo='recalculo').
 *
 * _exportRecalculoSinCerrada: corrección común de los recálculos OeeHorario de export/export_pdf
 * (CERRADA fuera del PNP y sin máquinas cerradas todo el tramo), ver su comentario.
 */

if (!function_exists('_exportFiltroFecha')) {
    /**
     * Filtro de fechas de una consulta sobre his_prod/his_prod_paro de los exports.
     * Sin $rango → "CAST($colDiaProd AS DATE) BETWEEN ? AND ?" con las fechas recibidas (histórico).
     * Con $rango → filtroJornadaOrRango: idéntico en modo jornada, "$colFechaIni >= ? AND < ?" en rango.
     */
    function _exportFiltroFecha(string $colDiaProd, string $colFechaIni, string $fdesde, string $fhasta, ?array $rango): array
    {
        if ($rango !== null) return filtroJornadaOrRango($colDiaProd, $colFechaIni, $rango);
        return ["CAST($colDiaProd AS DATE) BETWEEN ? AND ?", [$fdesde, $fhasta]];
    }

    /** true si hay que recalcular desde tablas base: modo rango con extremos que no son jornadas completas. */
    function _exportUsaRecalculo(?array $rango): bool
    {
        return $rango !== null && $rango['modo'] === 'rango' && empty($rango['alineado']);
    }
}

if (!function_exists('_exportRecalculoSinCerrada')) {
    /**
     * Segundos de CERRADA (Cod_paro=11) por jornada y máquina dentro del rango continuo
     * [desde_dt, hasta_dt). Es la versión por jornada de horasCerradaPorMaquina (helpers.php), que
     * solo agrupa por máquina; hace falta para netear la serie por día del recálculo con el mismo
     * criterio (paros por hpp.Fecha_ini, abiertos acotados a hasta_dt, mismos turnos).
     * Devuelve ['COD|Y-m-d' => segundos]. Solo tiene sentido en modo rango (es cuando se recalcula).
     */
    function _exportCerradaPorDiaMaquina(array $rango, array $turnos, array $codMaqs): array
    {
        if (empty($codMaqs)) return [];
        [$fSql, $params] = filtroRangoDt('hpp.Fecha_ini', $rango);
        $where = [$fSql, "cp.Cod_paro = 11"];
        if (!empty($turnos)) {
            $ph = implode(',', array_fill(0, count($turnos), '?'));
            $where[] = "ct.Cod_turno IN ($ph)";
            $params = array_merge($params, $turnos);
        }
        $codMaqs = array_values($codMaqs);
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $where[] = "mq.Cod_maquina IN ($ph)";
        $params = array_merge($params, $codMaqs);

        $fin = "ISNULL(hpp.Fecha_fin, ?)";
        $sql = "
            SELECT mq.Cod_maquina AS cod_maquina,
                   CONVERT(varchar(10), CAST(hp.Dia_productivo AS DATE), 120) AS dia,
                   SUM(DATEDIFF(SECOND, hpp.Fecha_ini, $fin)) AS segundos
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
            WHERE " . implode(' AND ', $where) . "
            GROUP BY mq.Cod_maquina, CAST(hp.Dia_productivo AS DATE)
            HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, $fin)) > 0
        ";
        $rows = fetchAll('mapex', $sql, array_merge([$rango['hasta_dt']], $params, [$rango['hasta_dt']]));
        $out = [];
        foreach ($rows as $r) $out[trim((string)$r['cod_maquina']) . '|' . $r['dia']] = (int)$r['segundos'];
        return $out;
    }

    /**
     * Aplica a las filas de OeeHorario::magnitudesPorClave (recálculo en modo rango NO alineado) el
     * criterio de F_his_ct sobre CERRADA, para que el export cuadre con la ruta F_his_ct y con la
     * pantalla (oee_unificado.php hace lo mismo con horasCerradaPorMaquina):
     *   - F_his_ct contabiliza CERRADA (Cod_paro=11) como paro planificado (PP), nunca como PNP
     *     (verificado: una máquina cerrada toda la jornada sale con M=0, PNP=0, PP=Seg_Cerr), y por
     *     tanto NO lista las máquinas cuyo único registro del tramo es CERRADA (HAVING M+PNP>0).
     *   - OeeHorario vuelca TODOS los paros en PNP, así que sin esta corrección aparecen máquinas
     *     "fantasma" con 0|0|0|0 encabezando la tabla de máquinas y la Disponibilidad de
     *     máquina/sección/global/día baja respecto a F_his_ct.
     * Se resta CERRADA del PNP y se descartan las filas que quedan sin marcha ni paro real.
     * $porDia: filas con clave 'dia' (agrupación 'dia_maquina' de la serie de evolución).
     */
    function _exportRecalculoSinCerrada(array $rows, array $rango, array $turnos, bool $porDia = false): array
    {
        if (empty($rows)) return [];
        $codMaqs = array_values(array_unique(array_map(fn($r) => trim((string)$r['cod_maquina']), $rows)));
        if ($porDia) {
            $cerr = _exportCerradaPorDiaMaquina($rango, $turnos, $codMaqs);
        } else {
            // Mismo helper que oee_unificado.php; con $rango recorta por Fecha_ini en [desde_dt, hasta_dt).
            $cerr = [];
            foreach (horasCerradaPorMaquina($rango['fdesde'], $rango['fhasta'], $turnos, $codMaqs, $rango) as $cod => $seg) {
                $cerr[trim((string)$cod)] = $seg;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $k = trim((string)$r['cod_maquina']) . ($porDia ? '|' . (string)$r['dia'] : '');
            $pnp = max(0, (float)$r['PNP'] - ($cerr[$k] ?? 0));
            // Sin marcha ni paro real en el tramo (p.ej. cerrada todo el tramo): no es una máquina
            // activa, igual que el HAVING M+PNP>0 de F_his_ct.
            if ((float)$r['M'] + $pnp <= 0) continue;
            $r['PNP'] = $pnp;
            $out[] = $r;
        }
        return $out;
    }
}

function _exportMotivosParos(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?string $codMaq, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];
    // Paros: en modo rango se recorta por el inicio del paro (hpp.Fecha_ini), no por la jornada.
    [$fSql, $fParams] = _exportFiltroFecha('hp.Dia_productivo', 'hpp.Fecha_ini', $fdesde, $fhasta, $rango);
    $where = [$fSql, "cp.Cod_paro <> 11", "hpp.Fecha_fin IS NOT NULL"];
    $params = $fParams;
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "ct.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    if ($codMaq && in_array($codMaq, $codMaqs, true)) {
        $where[] = "mq.Cod_maquina = ?";
        $params[] = $codMaq;
    } else {
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $where[] = "mq.Cod_maquina IN ($ph)";
        $params = array_merge($params, $codMaqs);
    }
    $sql = "SELECT cp.Desc_paro AS motivo, SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro cp ON cp.Id_paro = hpp.Id_paro
        INNER JOIN his_prod hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina = hp.Id_maquina
        INNER JOIN cfg_turno ct ON ct.Id_turno = hp.Id_turno
        WHERE " . implode(' AND ', $where) . "
        GROUP BY cp.Desc_paro HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0 ORDER BY segundos DESC";
    $rows = fetchAll('mapex', $sql, $params);
    $totSeg = 0; foreach ($rows as $r) $totSeg += (int)$r['segundos'];
    $out = []; $acum = 0;
    foreach ($rows as $r) {
        $seg = (int)$r['segundos']; $pct = $totSeg > 0 ? $seg / $totSeg * 100 : 0; $acum += $pct;
        $out[] = ['motivo'=>$r['motivo']?:'(sin nombre)','horas'=>round($seg/3600,2),'pct'=>round($pct,2),'pct_acum'=>round(min($acum,100),2)];
    }
    return $out;
}

/**
 * Devuelve el cruce (motivo, máquina) → segundos de paro.
 * Se usa para construir tablas pivot en el XLSX:
 *   - Hoja "Motivo × Máquina"  (fila=motivo, col=máquina)
 *   - Hoja "Máquina × Motivo"  (fila=máquina, col=motivo)
 *
 * Retorna:
 *   [
 *     'motivos'    => [string, ...],   // motivos únicos ordenados por total DESC
 *     'maquinas'   => [string, ...],   // máquinas únicas ordenadas alfabéticamente
 *     'matriz'     => [motivo => [maquina => horas, ...], ...],
 *     'tot_motivo' => [motivo  => horas_totales],
 *     'tot_maq'    => [maquina => horas_totales],
 *     'tot_global' => horas_totales_global,
 *   ]
 */
function _exportMotivosParosCruzados(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?array $rango = null): array
{
    $vacio = ['motivos'=>[], 'maquinas'=>[], 'matriz'=>[],
              'tot_motivo'=>[], 'tot_maq'=>[], 'tot_global'=>0,
              'nombres'=>[]];
    if (empty($codMaqs)) return $vacio;
    [$fSql, $fParams] = _exportFiltroFecha('hp.Dia_productivo', 'hpp.Fecha_ini', $fdesde, $fhasta, $rango);
    $where = [$fSql, "cp.Cod_paro <> 11", "hpp.Fecha_fin IS NOT NULL"];
    $params = $fParams;
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "ct.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    $ph = implode(',', array_fill(0, count($codMaqs), '?'));
    $where[] = "mq.Cod_maquina IN ($ph)";
    $params = array_merge($params, $codMaqs);

    $sql = "SELECT cp.Desc_paro AS motivo,
                   mq.Cod_maquina AS cod_maquina,
                   mq.Desc_maquina AS desc_maquina,
                   SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro cp     ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod hp     ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq  ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct  ON ct.Id_turno    = hp.Id_turno
            WHERE " . implode(' AND ', $where) . "
            GROUP BY cp.Desc_paro, mq.Cod_maquina, mq.Desc_maquina
            HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0";

    $rows = fetchAll('mapex', $sql, $params);

    // Inicializamos tot_maq con TODAS las máquinas solicitadas a 0 para que
    // aparezcan como columna/fila aunque no hayan tenido ningún paro en el
    // periodo. Sin esto sólo verías las máquinas que sí registraron paros y
    // la matriz quedaba incompleta respecto al listado de la sección.
    $matriz = []; $totMotivo = [];
    $totMaq = array_fill_keys($codMaqs, 0);
    $totGlobal = 0;
    // Mapa Cod_maquina → nombre visible (Desc_maquina). Lo poblamos primero
    // con lo que devuelva la consulta y al final completamos las máquinas
    // que no tuvieron paros consultando cfg_maquina aparte.
    $nombres = [];
    foreach ($rows as $r) {
        $mot = (string)($r['motivo'] ?: '(sin nombre)');
        $maq = (string)$r['cod_maquina'];
        $h   = round(((int)$r['segundos']) / 3600, 2);
        $nombres[$maq] = trim((string)($r['desc_maquina'] ?? '')) ?: $maq;
        if (!isset($matriz[$mot])) $matriz[$mot] = [];
        $matriz[$mot][$maq] = round(($matriz[$mot][$maq] ?? 0) + $h, 2);
        $totMotivo[$mot] = round(($totMotivo[$mot] ?? 0) + $h, 2);
        $totMaq[$maq]    = round(($totMaq[$maq]    ?? 0) + $h, 2);
        $totGlobal       = round($totGlobal + $h, 2);
    }
    // Si no hubo NINGÚN paro en ninguna máquina, no merece la pena la hoja
    if (empty($totMotivo)) return $vacio;

    // Resolvemos nombre visible para las máquinas que no tuvieron paros
    // (no salieron en la consulta principal) consultando cfg_maquina.
    $faltan = array_values(array_filter($codMaqs, fn($c) => !isset($nombres[$c])));
    if (!empty($faltan)) {
        $phN = implode(',', array_fill(0, count($faltan), '?'));
        $rowsN = fetchAll('mapex',
            "SELECT Cod_maquina, Desc_maquina FROM cfg_maquina WHERE Cod_maquina IN ($phN)",
            $faltan
        );
        foreach ($rowsN as $rN) {
            $c = (string)($rN['Cod_maquina'] ?? '');
            if ($c === '') continue;
            $nombres[$c] = trim((string)($rN['Desc_maquina'] ?? '')) ?: $c;
        }
        // Fallback final: si alguna máquina sigue sin nombre (no existe en
        // cfg_maquina), usamos el propio código como etiqueta.
        foreach ($faltan as $c) {
            if (!isset($nombres[$c])) $nombres[$c] = $c;
        }
    }

    // Orden motivos: por total DESC.
    // Máquinas: ahora ordenamos por el NOMBRE VISIBLE para que aparezcan
    // alfabéticamente como las ve el usuario en pantalla.
    $motivos = array_keys($totMotivo);
    usort($motivos, fn($a, $b) => ($totMotivo[$b] ?? 0) <=> ($totMotivo[$a] ?? 0));
    $maquinas = array_keys($totMaq);
    usort($maquinas, fn($a, $b) =>
        strcasecmp($nombres[$a] ?? $a, $nombres[$b] ?? $b));
    return [
        'motivos'    => $motivos,
        'maquinas'   => $maquinas,
        'matriz'     => $matriz,
        'tot_motivo' => $totMotivo,
        'tot_maq'    => $totMaq,
        'nombres'    => $nombres,
        'tot_global' => $totGlobal,
    ];
}

function _exportMotivosCalidad(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?string $codMaq, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];
    // Defectos: cuelgan de his_prod, así que en modo rango se recorta por hp.Fecha_ini.
    [$fSql, $fParams] = _exportFiltroFecha('hp.Dia_productivo', 'hp.Fecha_ini', $fdesde, $fhasta, $rango);
    $where = [$fSql, "hpd.Activo = 1", "df.esNOK = 1"];
    $params = $fParams;
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "ct.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    if ($codMaq && in_array($codMaq, $codMaqs, true)) {
        $where[] = "mq.Cod_maquina = ?";
        $params[] = $codMaq;
    } else {
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $where[] = "mq.Cod_maquina IN ($ph)";
        $params = array_merge($params, $codMaqs);
    }
    $sql = "SELECT df.Desc_defecto AS motivo, SUM(hpd.Unidades) AS unidades
        FROM his_prod_defecto hpd
        INNER JOIN cfg_defecto df ON df.Id_defecto = hpd.Id_defecto
        INNER JOIN his_prod hp ON hp.Id_his_prod = hpd.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina = hp.Id_maquina
        INNER JOIN cfg_turno ct ON ct.Id_turno = hp.Id_turno
        WHERE " . implode(' AND ', $where) . "
        GROUP BY df.Desc_defecto HAVING SUM(hpd.Unidades) > 0 ORDER BY unidades DESC";
    $rows = fetchAll('mapex', $sql, $params);
    $totU = 0; foreach ($rows as $r) $totU += (int)$r['unidades'];
    $out = []; $acum = 0;
    foreach ($rows as $r) {
        $u = (int)$r['unidades']; $pct = $totU > 0 ? $u / $totU * 100 : 0; $acum += $pct;
        $out[] = ['motivo'=>$r['motivo']?:'(sin nombre)','unidades'=>$u,'pct'=>round($pct,2),'pct_acum'=>round(min($acum,100),2)];
    }
    return $out;
}

function _exportMotivosRendimiento(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?string $codMaq, string $fd, string $fh, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];
    if (_exportUsaRecalculo($rango)) {
        // Modo rango NO alineado a jornadas: F_his_ct solo agrega por jornada completa, así que la
        // pérdida de rendimiento por artículo (M − M_OKNOK_TEO) se recalcula desde his_prod/his_prod_paro
        // recortando por Fecha_ini, con el mismo criterio que el drill con filtro horario (calculo='recalculo').
        require_once __DIR__ . '/../lib/OeeHorario.php';
        $mags = OeeHorario::magnitudesPorClave($fdesde, $fhasta, '', '', $turnos, [], 'maquina_producto',
                                               [$rango['desde_dt'], $rango['hasta_dt']]);
        $accP = [];
        foreach ($mags as $r) {
            $cm = (string)$r['cod_maquina'];
            $enFiltro = ($codMaq && in_array($codMaq, $codMaqs, true)) ? ($cm === $codMaq) : in_array($cm, $codMaqs, true);
            if (!$enFiltro) continue;
            $ref = (string)$r['cod_referencia'];
            if ($ref === '' || $ref === '--') continue;
            $perd = max(0, (float)$r['M'] - (float)$r['M_OKNOK_TEO']);
            if (!isset($accP[$ref])) $accP[$ref] = ['motivo' => (string)($r['referencia'] ?: $ref), 'perdida_seg' => 0];
            $accP[$ref]['perdida_seg'] += $perd;
        }
        $rows = [];
        foreach ($accP as $ref => $v) {
            if ($v['perdida_seg'] > 0) $rows[] = ['cod_articulo' => $ref, 'motivo' => $v['motivo'], 'perdida_seg' => $v['perdida_seg']];
        }
        usort($rows, fn($a, $b) => $b['perdida_seg'] <=> $a['perdida_seg']);
    } else {
    // Modo jornada, o rango alineado (fdesde..fhasta son exactamente las jornadas del rango): F_his_ct.
    $where = ["CAST(oee.TimePeriod AS DATE) BETWEEN ? AND ?",
        "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')",
        "oee.Cod_producto IS NOT NULL", "oee.Cod_producto <> '--'"];
    $params = [$fdesde, $fhasta];
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "oee.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    if ($codMaq && in_array($codMaq, $codMaqs, true)) {
        $where[] = "oee.WorkGroup = ?";
        $params[] = $codMaq;
    } else {
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $where[] = "oee.WorkGroup IN ($ph)";
        $params = array_merge($params, $codMaqs);
    }
    $sql = "SELECT oee.Cod_producto AS cod_articulo, MAX(oee.Desc_producto) AS motivo,
        SUM(oee.M) - SUM(oee.M_OKNOK_TEO) AS perdida_seg
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE " . implode(' AND ', $where) . "
        GROUP BY oee.Cod_producto HAVING SUM(oee.M) - SUM(oee.M_OKNOK_TEO) > 0 ORDER BY perdida_seg DESC";
    $rows = fetchAll('mapex', $sql, array_merge([$fd, $fh], $params));
    }
    $totSeg = 0; foreach ($rows as $r) $totSeg += (float)$r['perdida_seg'];
    $out = []; $acum = 0;
    foreach ($rows as $r) {
        $seg = (float)$r['perdida_seg']; $pct = $totSeg > 0 ? $seg / $totSeg * 100 : 0; $acum += $pct;
        $out[] = ['motivo'=>$r['motivo']?:$r['cod_articulo'],'horas'=>round($seg/3600,2),'pct'=>round($pct,2),'pct_acum'=>round(min($acum,100),2)];
    }
    return $out;
}
