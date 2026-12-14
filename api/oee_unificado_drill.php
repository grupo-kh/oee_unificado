<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/OeeNL.php';

/**
 * Drill-down OEE Unificado: desglose por máquina + motivos para una sección y métrica.
 *
 * Parámetros (ver resolverRango en includes/helpers.php):
 *   - modo (jornada|rango)                  default: jornada
 *   - fecha_desde, fecha_hasta (YYYY-MM-DD) jornadas (modo jornada; obligatorias)
 *   - desde_dt / hasta_dt                   modo rango: 'YYYY-MM-DD HH:MM', rango continuo (hasta exclusivo)
 *   - turnos (CSV: M,T,N) — vacío = todos (en modo rango es un filtro adicional opcional)
 *   - hora_desde / hora_hasta               legado (franja diaria); solo si no llega `modo`
 *   - seccion (VARILLAS | TROQUELADOS)
 *   - metrica (disponibilidad | rendimiento | calidad | oee)
 *   - cod_maquina (opcional) — filtra motivos por esa máquina
 *
 * Cálculo según el filtro temporal:
 *   - modo jornada, o modo rango alineado a jornadas completas (extremos a las 22:30):
 *     F_his_ct por jornada (exacto) para máquinas / rendimiento por referencia / pérdidas
 *     por artículo; paros, defectos y CERRADA por Dia_productivo (jornada) o Fecha_ini (rango).
 *   - modo rango NO alineado: F_his_ct no desglosa por hora, así que las magnitudes OEE se
 *     recalculan desde his_prod/his_prod_paro (OeeHorario) recortando por Fecha_ini
 *     (calculo='recalculo'); paros/defectos se recortan por Fecha_ini (exactos).
 *
 * Devuelve:
 *   - maquinas: [{ cod_maquina, maquina, valor }, ...] ordenado ASC (peores primero)
 *   - motivos:  [{ motivo, valor, pct, pct_acum }, ...] ordenado DESC (mayores primero)
 */

function _seccion(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

// D/R/C/OEE en % (2 decimales) con el criterio de la Night Letter (lib/OeeNL.php):
// R = (M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO)/(M + PPERF + PCALIDAD), C = M_OK_TEO/DCALIDAD.
// $MR/$DC opcionales: sin ellos (recálculo OeeHorario) MR = 0 y DC = M_OKNOK_TEO + PCALIDAD.
function _drc(float $M, float $MT, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
              float $MR = 0.0, ?float $DC = null): array {
    return OeeNL::calcPct($M, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC);
}

try {
    // Filtro temporal unificado (modo jornada por defecto / modo rango continuo).
    // $fdesde/$fhasta son siempre las jornadas cubiertas (lo que entienden F_his_ct y
    // Dia_productivo); el rango datetime exacto va en desde_dt/hasta_dt. Sin defaults:
    // en modo jornada las fechas siguen siendo obligatorias (400 si faltan, como antes).
    $rango   = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde  = $rango['fdesde'];
    $fhasta  = $rango['fhasta'];
    // Selección múltiple de sección (CSV). Array vacío = todas las válidas.
    $secciones = parseSecciones(['VARILLAS','TROQUELADOS']);
    $todasSec  = empty($secciones) && seccionEsTodas();
    // grupo=SOLDADORAS: subconjunto de máquinas dentro de VARILLAS.
    $grupo = parseGrupoMaquina($secciones, $todasSec);
    $metrica = (string) getParam('metrica');
    $codMaq  = getParam('cod_maquina');
    // Filtro opcional por referencia (Cod_producto) para el paso intermedio
    // "clic en máquina/referencia → motivos filtrados". Solo afecta a Disponibilidad/OEE.
    $codRef  = isset($_GET['cod_referencia']) ? trim((string)$_GET['cod_referencia']) : '';
    // Segmentación del chart superior: 'maquina' (default, valor de la métrica) |
    // 'referencia' (horas de paro acumuladas por referencia). Aplica a disp/oee.
    $por = (string) ($_GET['por'] ?? 'maquina');
    if (!in_array($por, ['maquina', 'referencia'], true)) $por = 'maquina';

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');
    // parseSecciones() ya sanitiza contra la lista permitida; set vacío = todas.
    if (!in_array($metrica, ['disponibilidad', 'rendimiento', 'calidad', 'oee'], true)) jsonError('metrica inválida');

    // Turnos ya normalizados por resolverRango (vacío = todos); en modo rango se aplican
    // igualmente como filtro adicional sobre ct.Cod_turno / oee.Cod_turno.
    $turnos = $rango['turnos'];
    $excl   = getListParam('excl');

    // ───── 1) Máquinas: OEE components por máquina en la sección ─────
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
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO,
            SUM(oee.DCALIDAD)    AS DCALIDAD,
            SUM(oee.PNP)         AS PNP
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE $whereSQL
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
    ";
    // Modo rango con extremos que no coinciden con jornadas completas: F_his_ct solo
    // agrega por jornada, así que todo lo que en este endpoint sale de F_his_ct (máquinas,
    // rendimiento por referencia, pérdidas por artículo) se recalcula desde tablas base
    // recortando por Fecha_ini. El aviso 'recalculo' se fija aquí una sola vez porque la
    // lista de máquinas se calcula siempre; las funciones de motivos usan la misma condición.
    $rangoParcial = ($rango['modo'] === 'rango' && !$rango['alineado']);
    if ($rangoParcial) $rango['calculo'] = 'recalculo';
    // Filtro horario (franja diaria legado; vacío cuando llega `modo`): la tabla de
    // máquinas (D/R/C/OEE por máquina) se recalcula desde tablas base cuando hay
    // franja; si no, F_his_ct por día.
    $hDesdeMaq = $rango['hora_desde'];
    $hHastaMaq = $rango['hora_hasta'];
    if ($rangoParcial) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        $rows = OeeHorario::magnitudesPorClave($fdesde, $fhasta, '', '', $turnos, $excl, 'maquina',
                                               [$rango['desde_dt'], $rango['hasta_dt']]);
    } elseif ($hDesdeMaq !== '' && $hHastaMaq !== '' && $hDesdeMaq !== $hHastaMaq) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        $rows = OeeHorario::magnitudesPorClave($fdesde, $fhasta, $hDesdeMaq, $hHastaMaq, $turnos, $excl, 'maquina');
    } else {
        // Modo jornada, o modo rango alineado a jornadas completas (= fdesde..fhasta exacto).
        $allParams = array_merge([$fdesde, $fhasta], $params);
        $rows = fetchAll('mapex', $sql, $allParams);
    }

    // CERRADA (Cod_paro=11) no es un paro productivo real: se resta del PNP de
    // cada máquina para que Disponibilidad/OEE y "H. perd. disponib." no la penalicen.
    // SOLO en las ramas que recalculan PNP desde his_prod_paro crudo (OeeHorario: rango
    // no alineado o franja horaria legado), donde CERRADA sí viene incluida. F_his_ct
    // (modo jornada) ya excluye CERRADA: restarla otra vez dejaba PNP en 0 y la máquina
    // al 100% de disponibilidad pese a tener paros (mismo criterio que oee_unificado.php).
    $recalculoPnp = $rangoParcial || ($hDesdeMaq !== '' && $hHastaMaq !== '' && $hDesdeMaq !== $hHastaMaq);
    if ($recalculoPnp) {
        $codMaqsRows = array_values(array_unique(array_column($rows, 'cod_maquina')));
        // Se pasa $rango para que en modo rango recorte por Fecha_ini (y acote los paros
        // abiertos a hasta_dt) en vez de por jornada completa.
        $cerradaSeg = horasCerradaPorMaquina($fdesde, $fhasta, $turnos, $codMaqsRows, $rango);
    } else {
        $cerradaSeg = [];
    }

    $maquinas = [];
    $codMaqsSeccion = []; // cod_maquina values that belong to the section
    foreach ($rows as $r) {
        $sec = _seccion($r['maquina']);
        if (!PlanAttainmentAgg::maquinaPasaFiltroSeccion($sec, $secciones, $todasSec, $r['maquina'] ?: '', $grupo)) continue;

        $codMaqsSeccion[] = $r['cod_maquina'];

        $pnpAjustado = max(0, (float)$r['PNP'] - ($cerradaSeg[$r['cod_maquina']] ?? 0));
        // M_REPRO_TEO/DCALIDAD solo vienen de F_his_ct; en el recálculo (OeeHorario) OeeNL usa sus defectos.
        $drc = _drc(
            (float)$r['M'], (float)$r['M_Teo'], (float)$r['M_OKNOK_TEO'],
            (float)$r['M_OK_TEO'], (float)$r['PPERF'], (float)$r['PCALIDAD'], $pnpAjustado,
            (float)($r['M_REPRO_TEO'] ?? 0), isset($r['DCALIDAD']) ? (float)$r['DCALIDAD'] : null
        );
        // Horas perdidas (segundos → horas). Reutilizan los mismos componentes que
        // ya entrega F_his_ct, sin consultas adicionales:
        //   · Disponibilidad: PNP (paros no productivos, sin CERRADA) — base de D = M/(M+PNP).
        //   · Rendimiento: M − M_OKNOK_TEO — tiempo de máquina que no se convirtió
        //     en producción teórica (misma fórmula que _motivosRendimiento).
        $horasPerdDisp = round($pnpAjustado / 3600, 2);
        $horasPerdRend = round(max(0, (float)$r['M'] - (float)$r['M_OKNOK_TEO']) / 3600, 2);
        $maquinas[] = [
            'cod_maquina'     => $r['cod_maquina'],
            'maquina'         => $r['maquina'] ?: $r['cod_maquina'],
            'valor'           => $drc[$metrica],
            'horas_perd_disp' => $horasPerdDisp,
            'horas_perd_rend' => $horasPerdRend,
            // Lista por máquina: se muestran todas; indica si suma en los totales de la Night Letter.
            'computa_nl'      => OeeNL::cuenta($r['cod_maquina'], (float)$r['M'], $pnpAjustado),
            'motivo_nl'       => OeeNL::motivoFuera($r['cod_maquina'], (float)$r['M'], $pnpAjustado),
        ];
    }
    // Sort ASC (peores primero)
    usort($maquinas, fn($a, $b) => $a['valor'] <=> $b['valor']);

    // Si la segmentación pedida es "referencia" (solo para disponibilidad/oee),
    // sustituimos el listado superior por referencias con horas de paro acumuladas.
    // Las "maquinas" se mantienen como nombre del campo en la respuesta para
    // reutilizar el render del cliente sin duplicar lógica.
    if ($por === 'referencia' && in_array($metrica, ['disponibilidad', 'oee'], true)) {
        $maquinas = _refsParos($fdesde, $fhasta, $turnos, $codMaqsSeccion, $rango);
    } elseif ($por === 'referencia' && $metrica === 'rendimiento') {
        // Rendimiento por referencia: mismo cálculo OEE pero agrupado por producto.
        $maquinas = _refsRendimiento($fdesde, $fhasta, $turnos, $secciones, $todasSec, $rango, $grupo);
    }

    // ───── 2) Motivos según la métrica ─────
    $motivos = [];
    // Reparto de los paros por Actividad MAPEX (estado de la máquina en his_prod: PRODUCCION,
    // PREPARACION, AJUSTES…), con sus motivos dentro (cambios OEE 10/12/26). Solo paros.
    $actividades = null;

    if (in_array($metrica, ['disponibilidad', 'oee'], true)) {
        // Paros: his_prod_paro agrupados por motivo (opcionalmente filtrados por máquina o referencia)
        $motivos = _motivosParos($fdesde, $fhasta, $turnos, $codMaqsSeccion, $codMaq, $codRef ?: null, $rango, $actividades);
    } elseif ($metrica === 'calidad') {
        // Rechazos: his_prod_defecto agrupados por defecto
        $motivos = _motivosCalidad($fdesde, $fhasta, $turnos, $codMaqsSeccion, $codMaq, $rango);
    } elseif ($metrica === 'rendimiento') {
        // Pérdidas rendimiento por artículo (desde F_his_ct)
        $motivos = _motivosRendimiento($fdesde, $fhasta, $turnos, $codMaqsSeccion, $codMaq, $rango);
    }

    jsonOk([
        'seccion'     => $todasSec ? 'TODAS' : implode(',', $secciones),
        'metrica'     => $metrica,
        'por'         => $por,
        'cod_maquina' => $codMaq ?: null,
        'maquinas'    => $maquinas,
        'motivos'     => $motivos,
        'actividades' => $actividades,
        'rango_efectivo' => rangoEfectivoJson($rango),
    ]);

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}

// ───── Funciones de motivos ─────

/**
 * $actividades (salida, opcional): los mismos paros repartidos por la Actividad MAPEX del registro
 * his_prod en el que se produjeron (cfg_actividad: estado de la máquina — PRODUCCION, PREPARACION,
 * AJUSTES EN PRODUCCION, PARO PLANIFICADO, CERRADA…), cada una con sus motivos:
 *   [{ actividad, horas, minutos, pct, motivos: [{ motivo, id_paro, horas, minutos, pct }] }]
 * ordenado por horas DESC. Es la actividad REAL registrada en MAPEX, no la del catálogo
 * PARO_ACTIVIDAD (que deja sin clasificar MICRO PARO, NO JUSTIFICADO, etc.). La suma de horas de
 * todas las actividades es la misma que la de la lista de motivos.
 */
function _motivosParos(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?string $codMaq, ?string $codRef = null, ?array $rango = null, ?array &$actividades = null): array
{
    $actividades = [];
    if (empty($codMaqs)) return [];

    // Se excluye CERRADA (Cod_paro=11): no es un paro productivo real (máquina
    // cerrada/fuera de turno) y horas_perd_disp ya la resta del PNP, así que
    // este desglose debe quedar coherente sin incluirla ni pintarla como barra.
    // Los paros sin Fecha_fin (acotados al fin del rango) sí se incluyen, igual
    // que hace el PNP de F_his_ct.
    // Con $rango: modo jornada → Dia_productivo (SQL idéntico al histórico); modo rango →
    // hpp.Fecha_ini en [desde_dt, hasta_dt). Sin $rango (null) → comportamiento histórico.
    [$fSql, $fParams] = $rango !== null
        ? filtroJornadaOrRango('hp.Dia_productivo', 'hpp.Fecha_ini', $rango)
        : ["CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?", [$fdesde, $fhasta]];
    $where = [
        $fSql,
        "cp.Cod_paro <> 11",
    ];
    $params = $fParams;

    // Filtro horario opcional sobre la hora real del paro (hpp.Fecha_ini); franja
    // diaria legado, vacía cuando llega `modo`.
    $hDesde = $rango !== null ? $rango['hora_desde'] : (string) getParam('hora_desde', '');
    $hHasta = $rango !== null ? $rango['hora_hasta'] : (string) getParam('hora_hasta', '');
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

    // Filter by section machines (or specific machine)
    if ($codMaq && in_array($codMaq, $codMaqs, true)) {
        $where[] = "mq.Cod_maquina = ?";
        $params[] = $codMaq;
    } else {
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $where[] = "mq.Cod_maquina IN ($ph)";
        $params = array_merge($params, $codMaqs);
    }

    // Filtro opcional por referencia (Cod_producto): requiere la cadena de joins
    $extraJoin = '';
    if ($codRef !== null && $codRef !== '') {
        $extraJoin = "
            LEFT JOIN his_fase     fa   ON fa.Id_his_fase  = hp.Id_his_fase
            LEFT JOIN his_of       o    ON o.Id_his_of     = fa.Id_his_of
            LEFT JOIN cfg_producto prod ON prod.Id_producto = o.Id_producto
        ";
        $where[]  = "prod.Cod_producto = ?";
        $params[] = $codRef;
    }

    $whereSQL = implode(' AND ', $where);
    // Paros sin Fecha_fin (todavía abiertos) se acotan al fin del rango
    // consultado, igual que hace el motor PNP de F_his_ct. El placeholder se
    // repite en SELECT y HAVING, así que el parámetro también se duplica en
    // el mismo orden posicional.
    $finAcotado = "ISNULL(hpp.Fecha_fin, ?)";
    // En modo rango el tope es el fin del rango pedido; en modo jornada se conserva el
    // tope histórico (fhasta 23:59:59) por no-regresión.
    $finRango = ($rango !== null && $rango['modo'] === 'rango') ? $rango['hasta_dt'] : $fhasta . ' 23:59:59';
    // Se agrupa por Id_paro (no solo por Desc_paro): dos motivos pueden compartir texto
    // pero tener Actividad distinta (p.ej. "CAMBIO MP" es Id_paro 334=PREPARACION y también
    // 353=AJUSTES EN PRODUCCION) — agrupar solo por texto mezclaría horas de actividades
    // distintas bajo una sola barra/color. MAX(cp.Desc_paro) es redundante con el GROUP BY
    // (una sola Desc_paro por Id_paro) pero mantiene la forma de agregado de la query.
    // Una sola consulta agrupada por (Actividad MAPEX del his_prod, Id_paro): la lista de motivos
    // se obtiene sumando sus actividades (mismo resultado que agrupar solo por Id_paro) y el reparto
    // por actividad sale de las mismas filas.
    $sql = "
        SELECT
            cp.Id_paro AS id_paro,
            MAX(cp.Desc_paro) AS motivo,
            ISNULL(MAX(LTRIM(RTRIM(act.Desc_actividad))), '') AS actividad_mapex,
            SUM(DATEDIFF(SECOND, hpp.Fecha_ini, $finAcotado)) AS segundos,
            MAX(cp.Id_TipoparoOEE) AS tipo_oee
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro cp ON cp.Id_paro = hpp.Id_paro
        INNER JOIN his_prod hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina = hp.Id_maquina
        INNER JOIN cfg_turno ct ON ct.Id_turno = hp.Id_turno
        LEFT JOIN cfg_actividad act ON act.Id_actividad = hp.Id_actividad
        $extraJoin
        WHERE $whereSQL
        GROUP BY cp.Id_paro, hp.Id_actividad
    ";
    $paramsSql = array_merge([$finRango], $params);
    $rowsAct = fetchAll('mapex', $sql, $paramsSql);

    // Motivos (por Id_paro): solo los de total > 0, igual que el HAVING anterior.
    $porParo = [];
    foreach ($rowsAct as $r) {
        $id = (int)$r['id_paro'];
        if (!isset($porParo[$id])) $porParo[$id] = ['id_paro' => $id, 'motivo' => $r['motivo'], 'segundos' => 0, 'tipo_oee' => $r['tipo_oee']];
        $porParo[$id]['segundos'] += (int)$r['segundos'];
    }
    $rows = array_values(array_filter($porParo, fn($r) => $r['segundos'] > 0));
    usort($rows, fn($a, $b) => $b['segundos'] <=> $a['segundos'] ?: $a['id_paro'] <=> $b['id_paro']);

    $totSeg = 0;
    foreach ($rows as $r) $totSeg += (int)$r['segundos'];

    $out = [];
    $acum = 0;
    foreach ($rows as $r) {
        $seg = (int)$r['segundos'];
        $pct = $totSeg > 0 ? $seg / $totSeg * 100 : 0;
        $acum += $pct;
        $out[] = [
            'motivo'    => $r['motivo'] ?: '(sin nombre)',
            'id_paro'   => (int)$r['id_paro'],
            'actividad' => actividadDeParo((int)$r['id_paro']),
            'horas'     => round($seg / 3600, 2),
            'minutos'   => round($seg / 60, 1),
            'pct'       => round($pct, 2),
            'pct_acum'  => round(min($acum, 100), 2),
            'tipo_oee'  => (int)($r['tipo_oee'] ?? 0),
        ];
    }

    // Reparto por Actividad MAPEX: solo motivos con total > 0 (los mismos de la lista) y, dentro de
    // cada actividad, solo los tramos con horas > 0.
    $validos = array_flip(array_column($rows, 'id_paro'));
    $acts = [];
    foreach ($rowsAct as $r) {
        $id = (int)$r['id_paro']; $seg = (int)$r['segundos'];
        if (!isset($validos[$id]) || $seg <= 0) continue;
        $a = (string)$r['actividad_mapex'] !== '' ? (string)$r['actividad_mapex'] : 'SIN ACTIVIDAD';
        $acts[$a]['segundos'] = ($acts[$a]['segundos'] ?? 0) + $seg;
        $acts[$a]['motivos'][] = ['motivo' => $r['motivo'] ?: '(sin nombre)', 'id_paro' => $id, 'segundos' => $seg];
    }
    foreach ($acts as $a => $v) {
        usort($v['motivos'], fn($x, $y) => $y['segundos'] <=> $x['segundos'] ?: $x['id_paro'] <=> $y['id_paro']);
        $actividades[] = [
            'actividad' => $a,
            'horas'     => round($v['segundos'] / 3600, 2),
            'minutos'   => round($v['segundos'] / 60, 1),
            'pct'       => $totSeg > 0 ? round($v['segundos'] / $totSeg * 100, 2) : 0,
            'motivos'   => array_map(fn($m) => [
                'motivo'  => $m['motivo'], 'id_paro' => $m['id_paro'],
                'horas'   => round($m['segundos'] / 3600, 2), 'minutos' => round($m['segundos'] / 60, 1),
                'pct'     => $v['segundos'] > 0 ? round($m['segundos'] / $v['segundos'] * 100, 2) : 0,
            ], $v['motivos']),
            '_seg'      => $v['segundos'],
        ];
    }
    usort($actividades, fn($x, $y) => $y['_seg'] <=> $x['_seg']);
    foreach ($actividades as &$x) unset($x['_seg']);
    unset($x);
    return $out;
}

/**
 * Listado superior para Rendimiento con el toggle en "Referencia": mismo cálculo
 * OEE que por máquina (F_his_ct) pero agrupado por producto. Devuelve el
 * rendimiento (%) por referencia. Reusa los campos cod_maquina/maquina para que
 * el render del cliente lo trate como una fila más sin duplicar lógica.
 */
function _refsRendimiento(string $fdesde, string $fhasta, array $turnos, array $secciones, bool $todasSec, ?array $rango = null, ?string $grupo = null): array
{
    // Modo rango no alineado a jornadas: F_his_ct no desglosa por hora → recálculo por
    // producto+máquina desde tablas base recortando por Fecha_ini (calculo='recalculo',
    // fijado por el bloque principal).
    if ($rango !== null && $rango['modo'] === 'rango' && !$rango['alineado']) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        $rows = OeeHorario::magnitudesPorClave($fdesde, $fhasta, '', '', $turnos, [], 'maquina_producto',
                                               [$rango['desde_dt'], $rango['hasta_dt']]);
        return _refsRendimientoConsolidar($rows, $secciones, $todasSec, $grupo);
    }
    // Filtro horario (franja diaria legado): recálculo por franja (por producto+máquina) desde tablas base.
    $hDesde = $rango !== null ? $rango['hora_desde'] : (string) getParam('hora_desde', '');
    $hHasta = $rango !== null ? $rango['hora_hasta'] : (string) getParam('hora_hasta', '');
    if ($hDesde !== '' && $hHasta !== '' && $hDesde !== $hHasta) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        $rows = OeeHorario::magnitudesPorClave($fdesde, $fhasta, $hDesde, $hHasta, $turnos, [], 'maquina_producto');
        return _refsRendimientoConsolidar($rows, $secciones, $todasSec, $grupo);
    }
    // Modo jornada, o rango alineado: F_his_ct por las jornadas fdesde..fhasta (exacto).

    $where = [
        "CAST(oee.TimePeriod AS DATE) BETWEEN ? AND ?",
        "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')",
        "LTRIM(RTRIM(oee.Cod_producto)) <> ''",
        "LTRIM(RTRIM(oee.Cod_producto)) <> '--'",
        "oee.Cod_producto IS NOT NULL",
    ];
    $params = [$fdesde, $fhasta];
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "oee.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    // Para asignar sección necesitamos la máquina; agrupamos por (producto, máquina)
    // y luego consolidamos por producto sumando solo las máquinas de la sección.
    $sql = "
        SELECT
            LTRIM(RTRIM(oee.Cod_producto)) AS cod_referencia,
            MAX(oee.Desc_producto)         AS referencia,
            oee.WorkGroup                  AS cod_maquina,
            mq.Desc_maquina                AS maquina,
            SUM(oee.M)           AS M,
            SUM(oee.M_Teo)       AS M_Teo,
            SUM(oee.M_OKNOK_TEO) AS M_OKNOK_TEO,
            SUM(oee.M_OK_TEO)    AS M_OK_TEO,
            SUM(oee.PPERF)       AS PPERF,
            SUM(oee.PCALIDAD)    AS PCALIDAD,
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO,
            SUM(oee.DCALIDAD)    AS DCALIDAD,
            SUM(oee.PNP)         AS PNP
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, WO, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE " . implode(' AND ', $where) . "
        GROUP BY LTRIM(RTRIM(oee.Cod_producto)), oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) > 0
    ";
    $rows = fetchAll('mapex', $sql, array_merge([$fdesde, $fhasta], $params));
    return _refsRendimientoConsolidar($rows, $secciones, $todasSec, $grupo);
}

/**
 * Consolida filas (F_his_ct o recálculo horario) por referencia, sumando solo las
 * máquinas de las secciones pedidas, y devuelve el rendimiento por referencia.
 * Usado por _refsRendimiento en ambas ramas (día / franja horaria).
 */
function _refsRendimientoConsolidar(array $rows, array $secciones, bool $todasSec, ?string $grupo = null): array
{
    $acc = [];
    foreach ($rows as $r) {
        if (!PlanAttainmentAgg::maquinaPasaFiltroSeccion(_seccion($r['maquina']), $secciones, $todasSec, $r['maquina'] ?: '', $grupo)) continue;
        $cod = (string) $r['cod_referencia'];
        if ($cod === '' || $cod === '--') continue;   // sin producto identificado
        if (!isset($acc[$cod])) {
            $acc[$cod] = ['ref' => (string)($r['referencia'] ?: $cod),
                'M'=>0,'MT'=>0,'MOT'=>0,'MOKT'=>0,'PP'=>0,'PC'=>0,'PNP'=>0,'MR'=>0,'DC'=>0];
        }
        $acc[$cod]['M']   += (float)$r['M'];
        $acc[$cod]['MT']  += (float)$r['M_Teo'];
        $acc[$cod]['MOT'] += (float)$r['M_OKNOK_TEO'];
        $acc[$cod]['MOKT']+= (float)$r['M_OK_TEO'];
        $acc[$cod]['PP']  += (float)$r['PPERF'];
        $acc[$cod]['PC']  += (float)$r['PCALIDAD'];
        $acc[$cod]['PNP'] += (float)$r['PNP'];
        // DCALIDAD solo en F_his_ct; en el recálculo (OeeHorario) equivale a M_OKNOK_TEO + PCALIDAD.
        $acc[$cod]['MR']  += (float)($r['M_REPRO_TEO'] ?? 0);
        $acc[$cod]['DC']  += isset($r['DCALIDAD']) ? (float)$r['DCALIDAD'] : (float)$r['M_OKNOK_TEO'] + (float)$r['PCALIDAD'];
    }
    $out = [];
    foreach ($acc as $cod => $v) {
        $drc = _drc($v['M'], $v['MT'], $v['MOT'], $v['MOKT'], $v['PP'], $v['PC'], $v['PNP'], $v['MR'], $v['DC']);
        $out[] = [
            'cod_maquina' => $cod,                 // reusa campo para el render
            'maquina'     => $v['ref'],
            'valor'       => $drc['rendimiento'],
        ];
    }
    usort($out, fn($a, $b) => $a['valor'] <=> $b['valor']); // peores primero
    return $out;
}

/**
 * Listado superior cuando el toggle Máquina/Referencia está en "Referencia":
 * agrega TODOS los paros (cualquier motivo) por referencia producida y devuelve
 * el listado con horas acumuladas como "valor". El campo cod_maquina/maquina se
 * usa para que el render del cliente lo trate como una "fila" más sin duplicar
 * código. Sólo entran paros con producto identificado (no '--').
 */
function _refsParos(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];

    // Con $rango: modo jornada → Dia_productivo (SQL idéntico al histórico); modo rango →
    // hpp.Fecha_ini en [desde_dt, hasta_dt). Sin $rango (null) → comportamiento histórico.
    [$fSql, $fParams] = $rango !== null
        ? filtroJornadaOrRango('hp.Dia_productivo', 'hpp.Fecha_ini', $rango)
        : ["CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?", [$fdesde, $fhasta]];
    $where = [
        $fSql,
        "cp.Cod_paro <> 11",
        "hpp.Fecha_fin IS NOT NULL",
        "prod.Cod_producto IS NOT NULL",
        "prod.Cod_producto <> '--'",
    ];
    $params = $fParams;

    // Filtro horario opcional sobre la hora real del paro (hpp.Fecha_ini); franja
    // diaria legado, vacía cuando llega `modo`.
    $hDesde = $rango !== null ? $rango['hora_desde'] : (string) getParam('hora_desde', '');
    $hHasta = $rango !== null ? $rango['hora_hasta'] : (string) getParam('hora_hasta', '');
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
    $ph = implode(',', array_fill(0, count($codMaqs), '?'));
    $where[] = "mq.Cod_maquina IN ($ph)";
    $params = array_merge($params, $codMaqs);

    $sql = "
        SELECT
            prod.Cod_producto       AS cod_referencia,
            MAX(prod.Desc_producto) AS referencia,
            SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS segundos
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro     cp   ON cp.Id_paro      = hpp.Id_paro
        INNER JOIN his_prod     hp   ON hp.Id_his_prod  = hpp.Id_his_prod
        INNER JOIN cfg_maquina  mq   ON mq.Id_maquina   = hp.Id_maquina
        INNER JOIN cfg_turno    ct   ON ct.Id_turno     = hp.Id_turno
        LEFT  JOIN his_fase     fa   ON fa.Id_his_fase  = hp.Id_his_fase
        LEFT  JOIN his_of       o    ON o.Id_his_of     = fa.Id_his_of
        LEFT  JOIN cfg_producto prod ON prod.Id_producto = o.Id_producto
        WHERE " . implode(' AND ', $where) . "
        GROUP BY prod.Cod_producto
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
        ORDER BY segundos DESC
    ";
    $rows = fetchAll('mapex', $sql, $params);

    $out = [];
    foreach ($rows as $r) {
        $seg = (int) $r['segundos'];
        $cod = (string) $r['cod_referencia'];
        $des = (string) ($r['referencia'] ?: $cod);
        $out[] = [
            // Reusa los campos cod_maquina/maquina para compatibilidad con el render
            'cod_maquina'    => $cod,
            'maquina'        => $des,
            'cod_referencia' => $cod,
            'referencia'     => $des,
            'valor'          => round($seg / 3600, 2), // horas
        ];
    }
    return $out;
}

function _motivosCalidad(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?string $codMaq, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];

    // Con $rango: modo jornada → Dia_productivo (SQL idéntico al histórico); modo rango →
    // el defecto no tiene timestamp propio, así que se recorta por el registro de
    // producción asociado (hp.Fecha_ini en [desde_dt, hasta_dt)). Sin $rango → histórico.
    [$fSql, $fParams] = $rango !== null
        ? filtroJornadaOrRango('hp.Dia_productivo', 'hp.Fecha_ini', $rango)
        : ["CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?", [$fdesde, $fhasta]];
    $where = [
        $fSql,
        "hpd.Activo = 1",
        "df.esNOK = 1",
    ];
    $params = $fParams;

    // Filtro horario opcional (franja diaria legado, vacía cuando llega `modo`). El
    // defecto no tiene timestamp propio, así que se filtra por la hora del registro
    // de producción asociado (hp.Fecha_ini).
    $hDesde = $rango !== null ? $rango['hora_desde'] : (string) getParam('hora_desde', '');
    $hHasta = $rango !== null ? $rango['hora_hasta'] : (string) getParam('hora_hasta', '');
    if ($hDesde !== '' && $hHasta !== '' && $hDesde !== $hHasta) {
        [$hSql, $hParams] = filtroFechaHora('hp.Fecha_ini', $fdesde, $fhasta, $hDesde, $hHasta);
        $where[]  = $hSql;
        $params   = array_merge($params, $hParams);
    }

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

    $whereSQL = implode(' AND ', $where);
    $sql = "
        SELECT
            df.Desc_defecto AS motivo,
            SUM(hpd.Unidades) AS unidades
        FROM his_prod_defecto hpd
        INNER JOIN cfg_defecto df ON df.Id_defecto = hpd.Id_defecto
        INNER JOIN his_prod hp ON hp.Id_his_prod = hpd.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina = hp.Id_maquina
        INNER JOIN cfg_turno ct ON ct.Id_turno = hp.Id_turno
        WHERE $whereSQL
        GROUP BY df.Desc_defecto
        HAVING SUM(hpd.Unidades) > 0
        ORDER BY unidades DESC
    ";
    $rows = fetchAll('mapex', $sql, $params);

    $totU = 0;
    foreach ($rows as $r) $totU += (int)$r['unidades'];

    $out = [];
    $acum = 0;
    foreach ($rows as $r) {
        $u = (int)$r['unidades'];
        $pct = $totU > 0 ? $u / $totU * 100 : 0;
        $acum += $pct;
        $out[] = [
            'motivo'   => $r['motivo'] ?: '(sin nombre)',
            'unidades' => $u,
            'pct'      => round($pct, 2),
            'pct_acum' => round(min($acum, 100), 2),
        ];
    }
    return $out;
}

function _motivosRendimiento(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?string $codMaq, ?array $rango = null): array
{
    if (empty($codMaqs)) return [];

    // Modo rango no alineado a jornadas: F_his_ct no desglosa por hora → recálculo desde
    // tablas base recortando por Fecha_ini (misma rama de agregación que la franja legado).
    $rangoParcial = ($rango !== null && $rango['modo'] === 'rango' && !$rango['alineado']);
    // Filtro horario (franja diaria legado): pérdida de rendimiento por producto desde el recálculo por franja.
    $hDesde = $rango !== null ? $rango['hora_desde'] : (string) getParam('hora_desde', '');
    $hHasta = $rango !== null ? $rango['hora_hasta'] : (string) getParam('hora_hasta', '');
    if ($rangoParcial || ($hDesde !== '' && $hHasta !== '' && $hDesde !== $hHasta)) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        $mags = $rangoParcial
            ? OeeHorario::magnitudesPorClave($fdesde, $fhasta, '', '', $turnos, [], 'maquina_producto',
                                             [$rango['desde_dt'], $rango['hasta_dt']])
            : OeeHorario::magnitudesPorClave($fdesde, $fhasta, $hDesde, $hHasta, $turnos, [], 'maquina_producto');
        // Filtrar por máquina(s) pedidas y agregar pérdida (M − M_OKNOK_TEO) por producto.
        $accP = [];
        foreach ($mags as $r) {
            $cm = $r['cod_maquina'];
            $enFiltro = ($codMaq && in_array($codMaq, $codMaqs, true)) ? ($cm === $codMaq) : in_array($cm, $codMaqs, true);
            if (!$enFiltro) continue;
            $ref = (string)$r['cod_referencia'];
            if ($ref === '' || $ref === '--') continue;
            $perd = max(0, (float)$r['M'] - (float)$r['M_OKNOK_TEO']);
            if (!isset($accP[$ref])) $accP[$ref] = ['motivo'=>(string)($r['referencia'] ?: $ref), 'perdida_seg'=>0];
            $accP[$ref]['perdida_seg'] += $perd;
        }
        $rows = [];
        foreach ($accP as $ref => $v) if ($v['perdida_seg'] > 0) $rows[] = ['cod_articulo'=>$ref, 'motivo'=>$v['motivo'], 'perdida_seg'=>$v['perdida_seg']];
        usort($rows, fn($a,$b)=>$b['perdida_seg'] <=> $a['perdida_seg']);
    } else {
    $where = [
        "CAST(oee.TimePeriod AS DATE) BETWEEN ? AND ?",
        "oee.WorkGroup NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')",
        "oee.Cod_producto IS NOT NULL",
        "oee.Cod_producto <> '--'",
    ];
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

    $whereSQL = implode(' AND ', $where);
    $sql = "
        SELECT
            oee.Cod_producto AS cod_articulo,
            MAX(oee.Desc_producto) AS motivo,
            SUM(oee.M) - SUM(oee.M_OKNOK_TEO) AS perdida_seg
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE $whereSQL
        GROUP BY oee.Cod_producto
        HAVING SUM(oee.M) - SUM(oee.M_OKNOK_TEO) > 0
        ORDER BY perdida_seg DESC
    ";
    $allParams = array_merge([$fdesde, $fhasta], $params);
    $rows = fetchAll('mapex', $sql, $allParams);
    }

    $totSeg = 0;
    foreach ($rows as $r) $totSeg += (float)$r['perdida_seg'];

    $out = [];
    $acum = 0;
    foreach ($rows as $r) {
        $seg = (float)$r['perdida_seg'];
        $pct = $totSeg > 0 ? $seg / $totSeg * 100 : 0;
        $acum += $pct;
        $desc = $r['motivo'] ?: $r['cod_articulo'];
        $out[] = [
            'motivo'   => $desc,
            'horas'    => round($seg / 3600, 2),
            'minutos'  => round($seg / 60, 1),
            'pct'      => round($pct, 2),
            'pct_acum' => round(min($acum, 100), 2),
        ];
    }
    return $out;
}
