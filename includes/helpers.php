<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function jsonOk($data) {
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK);
    exit;
}

function jsonError($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function getParam($name, $default = null, $filter = FILTER_DEFAULT) {
    if (!isset($_GET[$name]) || $_GET[$name] === '') return $default;
    $raw = $_GET[$name];
    if (is_array($raw)) return $default; // protege contra ?x[]=foo cuando se espera escalar
    // Elimina caracteres de control (incluidos NUL, CR, LF, DEL); evita
    // ataques tipo header injection si el valor se reutiliza en cabeceras.
    $raw = preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$raw) ?? '';
    $value = filter_var($raw, $filter);
    return ($value === false) ? $default : $value;
}

/**
 * Parse a multi-value parameter from $_GET. Accepts either a CSV string or an array.
 * Returns a deduplicated array of trimmed non-empty string values.
 */
function getListParam(string $name): array {
    $raw = $_GET[$name] ?? null;
    if ($raw === null || $raw === '') return [];
    $list = is_array($raw)
        ? $raw
        : array_filter(array_map('trim', explode(',', (string)$raw)));
    return array_values(array_unique(array_filter($list, fn($v) => $v !== '')));
}

/**
 * Resuelve la lista de turnos a aplicar en un endpoint.
 * Acepta:
 *   - turnos=M,T,N  (CSV, preferido)
 *   - turnos[]=M&turnos[]=T  (array)
 *   - turno=M  (compat hacia atrás, único valor)
 * Si no se pasa nada, devuelve $defaultIfEmpty.
 * Sanitiza contra $allowed (por defecto M/T/N/C).
 */
function parseTurnos(array $allowed = ['M','T','N','C'], array $defaultIfEmpty = ['M','T','N']): array {
    $list = getListParam('turnos');
    if (!$list) {
        $single = getParam('turno');
        if ($single) $list = [$single];
    }
    $list = array_values(array_unique(array_filter(
        array_map(fn($t) => strtoupper((string)$t), $list),
        fn($t) => in_array($t, $allowed, true)
    )));
    return $list ?: $defaultIfEmpty;
}

/**
 * Horario oficial de los turnos de planta (regla de negocio, 2026-08-31):
 *   Noche 22:31–05:59 (noche anterior) · Mañana 06:00–14:15 · Tarde 14:16–22:30.
 * Los datos se asignan a turno por cfg_turno.Cod_turno de MAPEX, cuyos cortes
 * exactos son 06:00:00 / 14:15:00 / 22:30:00 (intervalos semiabiertos); la
 * 'leyenda' los expresa en minutos inclusivos tal y como los describe planta.
 * 'ini'/'fin' son los límites que usa el filtro horario (hora_desde/hora_hasta).
 * Fuente única para fronts y exports: el JS equivalente vive en
 * assets/js/common.js (TURNOS_HORARIO / leyendaTurnos) y en oee_unificado_v2.html.
 */
if (!defined('TURNOS_HORARIO')) {
    // Orden de jornada: la Noche (del día natural anterior) abre la jornada.
    define('TURNOS_HORARIO', [
        'N' => ['nombre' => 'Noche',  'ini' => '22:30', 'fin' => '06:00', 'leyenda' => '22:31–05:59 (noche anterior)'],
        'M' => ['nombre' => 'Mañana', 'ini' => '06:00', 'fin' => '14:15', 'leyenda' => '06:00–14:15'],
        'T' => ['nombre' => 'Tarde',  'ini' => '14:15', 'fin' => '22:30', 'leyenda' => '14:16–22:30'],
    ]);
}

/**
 * Actividad MAPEX de cada motivo de paro (cfg_paro.Id_paro → Actividad), fuente:
 * docs/Paros_Activos.xlsx (catálogo vigente, IDs 315-377). La Actividad es una
 * propiedad fija del motivo, NO depende de la máquina ni del tipo de máquina
 * (cfg_paro_tipomaquina solo dice qué motivos son ofrecibles en cada tipo de
 * máquina, algo distinto). Motivos con Id_paro fuera de esta tabla (legado,
 * ya no usado en el catálogo activo) no tienen Actividad asignada — ver
 * actividadDeParo(). CERRADA (Id_paro=315) queda fuera adrede: el módulo
 * GENERAL siempre la excluye antes de llegar aquí (cp.Cod_paro <> 11).
 * Colores del gráfico "Motivos de paro generales" (oee_unificado_v2.html):
 * PREPARACION=granate, PARO PLANIFICADO=naranja, AJUSTES EN PRODUCCION=azul
 * cielo, PRODUCCION=verde.
 */
if (!defined('PARO_ACTIVIDAD')) {
    define('PARO_ACTIVIDAD', [
        327 => 'PREPARACION', 328 => 'PREPARACION', 329 => 'PREPARACION', 330 => 'PREPARACION',
        331 => 'PREPARACION', 332 => 'PREPARACION', 333 => 'PREPARACION', 334 => 'PREPARACION',
        335 => 'PREPARACION', 336 => 'PREPARACION', 375 => 'PREPARACION',
        337 => 'PRODUCCION', 338 => 'PRODUCCION', 339 => 'PRODUCCION', 340 => 'PRODUCCION',
        341 => 'PRODUCCION', 342 => 'PRODUCCION', 343 => 'PRODUCCION', 344 => 'PRODUCCION',
        345 => 'PRODUCCION', 346 => 'PRODUCCION', 347 => 'PRODUCCION', 348 => 'PRODUCCION',
        349 => 'PRODUCCION', 350 => 'PRODUCCION',
        351 => 'AJUSTES EN PRODUCCION', 352 => 'AJUSTES EN PRODUCCION', 353 => 'AJUSTES EN PRODUCCION',
        354 => 'AJUSTES EN PRODUCCION', 355 => 'AJUSTES EN PRODUCCION', 356 => 'AJUSTES EN PRODUCCION',
        357 => 'AJUSTES EN PRODUCCION', 358 => 'AJUSTES EN PRODUCCION', 359 => 'AJUSTES EN PRODUCCION',
        360 => 'AJUSTES EN PRODUCCION', 361 => 'AJUSTES EN PRODUCCION', 362 => 'AJUSTES EN PRODUCCION',
        363 => 'AJUSTES EN PRODUCCION', 364 => 'AJUSTES EN PRODUCCION', 366 => 'AJUSTES EN PRODUCCION',
        372 => 'AJUSTES EN PRODUCCION', 376 => 'AJUSTES EN PRODUCCION', 377 => 'AJUSTES EN PRODUCCION',
        367 => 'PARO PLANIFICADO', 368 => 'PARO PLANIFICADO', 369 => 'PARO PLANIFICADO',
        370 => 'PARO PLANIFICADO', 371 => 'PARO PLANIFICADO',
    ]);
}

if (!function_exists('actividadDeParo')) {
    /** Actividad MAPEX del motivo (ver PARO_ACTIVIDAD), o null si el Id_paro no está catalogado. */
    function actividadDeParo(int $idParo): ?string {
        return PARO_ACTIVIDAD[$idParo] ?? null;
    }
}

if (!function_exists('leyendaTurnos')) {
    /**
     * Leyenda de horarios de los turnos filtrados, para cabeceras de informes.
     * $turnos vacío = todos (N, M, T). Siempre en orden de jornada N, M, T; códigos sin
     * horario oficial (p.ej. 'C') se omiten.
     * Ej.: "Noche 22:31–05:59 (noche anterior) · Mañana 06:00–14:15 · Tarde 14:16–22:30"
     */
    function leyendaTurnos(array $turnos = []): string {
        $codes = array_keys(TURNOS_HORARIO);
        if ($turnos) {
            $sel = array_map(fn($t) => strtoupper((string)$t), $turnos);
            $codes = array_values(array_filter($codes, fn($c) => in_array($c, $sel, true))) ?: $codes;
        }
        $parts = [];
        foreach ($codes as $c) {
            $t = TURNOS_HORARIO[$c];
            $parts[] = $t['nombre'] . ' ' . $t['leyenda'];
        }
        return implode(' · ', $parts);
    }
}

/**
 * Resuelve la lista de secciones a aplicar en un endpoint (selección múltiple).
 * Acepta:
 *   - seccion=VARILLAS,TROQUELADOS  (CSV, preferido)
 *   - seccion[]=VARILLAS&seccion[]=TROQUELADOS  (array)
 *   - seccion=VARILLAS  (un único valor, compat hacia atrás)
 *   - seccion=TODAS | seccion=''  → array vacío = SIN filtro (todas las secciones)
 * Sanitiza contra $allowed (por defecto VARILLAS/TROQUELADOS/OTROS), normaliza a mayúsculas.
 * IMPORTANTE: un array vacío significa "todas" (comportamiento histórico de cada endpoint),
 * NO "ninguna". Por eso los endpoints deben filtrar solo cuando el array NO está vacío.
 */
function parseSecciones(array $allowed = ['VARILLAS','TROQUELADOS','OTROS']): array {
    $list = getListParam('seccion');
    // 'TODAS' (en cualquier posición) equivale a no filtrar.
    if (in_array('TODAS', array_map(fn($s) => strtoupper((string)$s), $list), true)) {
        return [];
    }
    return array_values(array_unique(array_filter(
        array_map(fn($s) => strtoupper((string)$s), $list),
        fn($s) => in_array($s, $allowed, true)
    )));
}

/**
 * True si la petición debe tratarse como "todas las secciones, sin filtro"
 * (comportamiento histórico de parseSecciones() con $secciones vacío). Solo es
 * el caso cuando el parámetro `seccion` NO llegó, o llegó vacío, o llegó como
 * 'TODAS'. Si llegó con un valor explícito que se sanitizó a "ninguna sección
 * reconocida" (p.ej. `seccion=NINGUNA`, usado por el frontend cuando los tres
 * checks Varillas/Troquelados/Soldadoras se combinan y solo Soldadoras queda
 * marcado), NO es "todas": es "ninguna sección", y el llamador debe filtrar
 * a partir de $secciones (vacío) + el subgrupo (?grupo=), no ignorarlo.
 * Uso: $secciones = parseSecciones(); $todasSec = empty($secciones) && seccionEsTodas();
 */
function seccionEsTodas(): bool {
    $raw = trim((string)($_GET['seccion'] ?? ''));
    return $raw === '' || strtoupper($raw) === 'TODAS';
}

/**
 * Resuelve el subgrupo de máquinas a aplicar (?grupo=SOLDADORAS), como filtro
 * INDEPENDIENTE de parseSecciones(): las máquinas del subgrupo se incluyen
 * siempre que se pida, sea cual sea la combinación de secciones marcadas
 * (igual que en el frontend: los tres checks son independientes y se unen).
 * Devuelve null si no se pidió ningún subgrupo (comportamiento histórico:
 * el filtro de sección decide solo).
 */
function parseGrupoMaquina(array $secciones, bool $todasSec): ?string {
    $grupo = strtoupper((string)getParam('grupo', ''));
    if ($grupo !== 'SOLDADORAS') return null;
    return 'SOLDADORAS';
}

if (!function_exists('horasCerradaPorMaquina')) {
    /**
     * Segundos de paro tipo CERRADA (cp.Cod_paro = 11) por máquina en el rango.
     * CERRADA representa tiempo con la máquina cerrada/fuera de turno, no un
     * paro productivo real, así que se resta del PNP para que Disponibilidad
     * (y el resto de gráficos derivados de PNP) no la penalice.
     * Los paros aún sin Fecha_fin se acotan al fin del rango consultado, igual
     * que el resto de agregados de paros de este proyecto.
     *
     * @return array<string,int> cod_maquina => segundos
     */
    function horasCerradaPorMaquina(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?array $rango = null): array
    {
        if (empty($codMaqs)) return [];

        // Con $rango (resolverRango): modo jornada → Dia_productivo (como siempre) y franja
        // diaria legado solo si viene en $rango; modo rango → Fecha_ini en [desde_dt, hasta_dt).
        // En modo rango los paros abiertos se acotan a hasta_dt; en modo jornada se mantiene
        // el tope histórico (fhasta 23:59:59). Sin $rango: comportamiento histórico intacto.
        if ($rango !== null && $rango['modo'] === 'rango') {
            [$fSql, $fParams] = filtroRangoDt('hpp.Fecha_ini', $rango);
            $where  = [$fSql, "cp.Cod_paro = 11"];
            $params = $fParams;
        } else {
            $where = [
                "CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?",
                "cp.Cod_paro = 11",
            ];
            $params = [$fdesde, $fhasta];
            $hDesde = $rango !== null ? $rango['hora_desde'] : (string) getParam('hora_desde', '');
            $hHasta = $rango !== null ? $rango['hora_hasta'] : (string) getParam('hora_hasta', '');
            if ($hDesde !== '' && $hHasta !== '' && $hDesde !== $hHasta) {
                [$hSql, $hParams] = filtroFechaHora('hpp.Fecha_ini', $fdesde, $fhasta, $hDesde, $hHasta);
                $where[]  = $hSql;
                $params   = array_merge($params, $hParams);
            }
        }

        if (!empty($turnos)) {
            $ph = implode(',', array_fill(0, count($turnos), '?'));
            $where[] = "ct.Cod_turno IN ($ph)";
            $params = array_merge($params, $turnos);
        }

        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $where[] = "mq.Cod_maquina IN ($ph)";
        $params = array_merge($params, $codMaqs);
        // Solo paros cerrados: es lo que OeeHorario suma en el PNP del que se resta este
        // valor. Contar una CERRADA aún abierta restaría algo que el PNP nunca incluyó.
        $where[] = "hpp.Fecha_fin IS NOT NULL";

        $finAcotado = "ISNULL(hpp.Fecha_fin, ?)";
        $finRango = ($rango !== null && $rango['modo'] === 'rango') ? $rango['hasta_dt'] : $fhasta . ' 23:59:59';
        $whereSQL = implode(' AND ', $where);
        $sql = "
            SELECT
                mq.Cod_maquina AS cod_maquina,
                SUM(DATEDIFF(SECOND, hpp.Fecha_ini, $finAcotado)) AS segundos
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro cp ON cp.Id_paro = hpp.Id_paro
            INNER JOIN his_prod hp ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq ON mq.Id_maquina = hp.Id_maquina
            INNER JOIN cfg_turno ct ON ct.Id_turno = hp.Id_turno
            WHERE $whereSQL
            GROUP BY mq.Cod_maquina
            HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, $finAcotado)) > 0
        ";
        $paramsSql = array_merge([$finRango], $params, [$finRango]);
        $rows = fetchAll('mapex', $sql, $paramsSql);

        $out = [];
        foreach ($rows as $r) $out[$r['cod_maquina']] = (int)$r['segundos'];
        return $out;
    }
}

if (!function_exists('filtroFechaHora')) {
    /**
     * Fragmento WHERE + params para filtrar una columna datetime por rango de
     * fechas y (opcional) franja horaria. Soporta franja que cruza medianoche.
     * Sin horas válidas → solo filtro de fecha (equivalente al filtro actual).
     *
     * @param string $col    columna datetime cualificada (p.ej. "hpp.Fecha_ini")
     * @param string $fdesde YYYY-MM-DD
     * @param string $fhasta YYYY-MM-DD
     * @param string $hDesde HH:MM o '' (sin filtro horario)
     * @param string $hHasta HH:MM o ''
     * @return array{0:string,1:array}  [sqlFragment, params]
     */
    function filtroFechaHora(string $col, string $fdesde, string $fhasta, string $hDesde = '', string $hHasta = ''): array
    {
        $horaOk = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hDesde)
               && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hHasta)
               && $hDesde !== $hHasta;
        if (!$horaOk) {
            return ["CAST($col AS DATE) BETWEEN ? AND ?", [$fdesde, $fhasta]];
        }
        $hh = "CONVERT(varchar(5), $col, 108)";
        if ($hDesde < $hHasta) {
            return [
                "(CAST($col AS DATE) BETWEEN ? AND ? AND $hh >= ? AND $hh < ?)",
                [$fdesde, $fhasta, $hDesde, $hHasta],
            ];
        }
        // Cruza medianoche (p.ej. 22:30 → 06:00): es la NOCHE del día productivo.
        // La parte "≥ hDesde" (22:30) ocurre la tarde-noche del día ANTERIOR
        // (fdesde-1 .. fhasta-1) y la parte "< hHasta" (06:00) la madrugada del
        // propio día (fdesde .. fhasta). Coincide con Dia_productivo.
        $fdesdeM1 = date('Y-m-d', strtotime($fdesde . ' -1 day'));
        $fhastaM1 = date('Y-m-d', strtotime($fhasta . ' -1 day'));
        return [
            "((CAST($col AS DATE) BETWEEN ? AND ? AND $hh >= ?)"
            . " OR (CAST($col AS DATE) BETWEEN ? AND ? AND $hh < ?))",
            [$fdesdeM1, $fhastaM1, $hDesde, $fdesde, $fhasta, $hHasta],
        ];
    }
}

/* =====================================================================
 * Rango temporal de los endpoints: modo JORNADA y modo RANGO continuo.
 * Diseño: docs/superpowers/specs/2026-08-31-modos-filtrado-jornada-rango-design.md
 *
 * La jornada laboral D empieza con el turno de Noche a las 22:30 del día
 * natural D-1 y termina a las 22:30 de D (verificado: his_prod.Dia_productivo
 * y F_his_ct 'DAY' cortan exactamente a las 22:30:00).
 * ===================================================================== */
if (!defined('JORNADA_INICIO')) {
    define('JORNADA_INICIO', '22:30');
}

if (!function_exists('jornadaDe')) {
    /** Jornada ('Y-m-d') a la que pertenece un instante 'Y-m-d H:i[:s]'. */
    function jornadaDe(string $dt): string {
        $ts = strtotime($dt);
        $d  = date('Y-m-d', $ts);
        return date('H:i', $ts) >= JORNADA_INICIO ? date('Y-m-d', strtotime($d . ' +1 day')) : $d;
    }

    /** Rango datetime [desde, hasta) que cubre las jornadas fdesde..fhasta. */
    function rangoDeJornadas(string $fdesde, string $fhasta): array {
        return [
            date('Y-m-d', strtotime($fdesde . ' -1 day')) . ' ' . JORNADA_INICIO . ':00',
            $fhasta . ' ' . JORNADA_INICIO . ':00',
        ];
    }

    /** Normaliza 'YYYY-MM-DD HH:MM[:SS]' o 'YYYY-MM-DDTHH:MM' a 'Y-m-d H:i:s'; null si no es válido. */
    function normalizarDt(?string $v): ?string {
        $v = trim((string)$v);
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T]([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $v, $m)) return null;
        $dt = "{$m[1]} {$m[2]}:{$m[3]}:" . ($m[4] ?? '00');
        return checkdate((int)substr($m[1], 5, 2), (int)substr($m[1], 8, 2), (int)substr($m[1], 0, 4)) ? $dt : null;
    }

    /**
     * Lee de $_GET el filtro temporal de un endpoint y lo normaliza.
     *   modo=jornada (defecto): fecha_desde/fecha_hasta = jornadas, turnos CSV (vacío = todos).
     *   modo=rango: desde_dt/hasta_dt ('YYYY-MM-DD HH:MM', hasta exclusivo); turnos opcional.
     *   hora_desde/hora_hasta (franja diaria, legado): solo se conservan si NO viene modo.
     * $opts: fdesde_default / fhasta_default (por defecto hoy).
     * Devuelve: modo, fdesde, fhasta (jornadas cubiertas), desde_dt, hasta_dt ('Y-m-d H:i:s'),
     *   turnos, alineado (rango = jornadas completas), hora_desde, hora_hasta, calculo, etiqueta.
     * En modo rango con parámetros inválidos responde 400 y termina (jsonError).
     */
    function resolverRango(array $opts = []): array {
        $modoParam = strtolower((string)getParam('modo', ''));
        $modo = $modoParam === 'rango' ? 'rango' : 'jornada';
        $turnos = array_values(array_unique(array_filter(
            array_map(fn($t) => strtoupper((string)$t), getListParam('turnos')),
            fn($t) => in_array($t, ['M', 'T', 'N'], true)
        )));
        $r = ['modo' => $modo, 'turnos' => $turnos, 'hora_desde' => '', 'hora_hasta' => '', 'calculo' => 'exacto'];

        if ($modo === 'rango') {
            $desde = normalizarDt(getParam('desde_dt'));
            $hasta = normalizarDt(getParam('hasta_dt'));
            if ($desde === null || $hasta === null) {
                jsonError('Modo rango: desde_dt y hasta_dt son obligatorios (YYYY-MM-DD HH:MM)');
            }
            if ($hasta <= $desde) {
                jsonError('Modo rango: hasta_dt debe ser posterior a desde_dt');
            }
            $r['desde_dt'] = $desde;
            $r['hasta_dt'] = $hasta;
            $r['fdesde']   = jornadaDe($desde);
            $r['fhasta']   = jornadaDe(date('Y-m-d H:i:s', strtotime($hasta) - 1));
            // Alineado = ambos extremos exactamente al inicio de jornada (segundos incluidos).
            $r['alineado'] = substr($desde, 11, 8) === JORNADA_INICIO . ':00' && substr($hasta, 11, 8) === JORNADA_INICIO . ':00';
        } else {
            $hoy = date('Y-m-d');
            $r['fdesde'] = (string)getParam('fecha_desde', $opts['fdesde_default'] ?? $hoy);
            $r['fhasta'] = (string)getParam('fecha_hasta', $opts['fhasta_default'] ?? $hoy);
            [$r['desde_dt'], $r['hasta_dt']] = rangoDeJornadas($r['fdesde'], $r['fhasta']);
            $r['alineado'] = true;
            if ($modoParam === '') {
                // Legado: franja horaria diaria (misma validación que filtroFechaHora).
                $hd = (string)getParam('hora_desde', '');
                $hh = (string)getParam('hora_hasta', '');
                $ok = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hd)
                   && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hh) && $hd !== $hh;
                if ($ok) { $r['hora_desde'] = $hd; $r['hora_hasta'] = $hh; }
            }
        }
        $r['etiqueta'] = etiquetaRango($r);
        return $r;
    }

    /** "$col >= ? AND $col < ?" sobre el rango datetime continuo. */
    function filtroRangoDt(string $col, array $rango): array {
        return ["$col >= ? AND $col < ?", [$rango['desde_dt'], $rango['hasta_dt']]];
    }

    /**
     * Filtro de fechas de una consulta sobre his_prod según el modo:
     *   jornada → "CAST($colDiaProd AS DATE) BETWEEN ? AND ?"  (SQL idéntico al histórico)
     *   rango   → "$colFechaIni >= ? AND $colFechaIni < ?"
     */
    function filtroJornadaOrRango(string $colDiaProd, string $colFechaIni, array $rango): array {
        if ($rango['modo'] === 'rango') return filtroRangoDt($colFechaIni, $rango);
        return ["CAST($colDiaProd AS DATE) BETWEEN ? AND ?", [$rango['fdesde'], $rango['fhasta']]];
    }

    /** dd/mm/yyyy HH:MM */
    function fmtDt(string $dt): string { return date('d/m/Y H:i', strtotime($dt)); }

    /**
     * Texto del rango efectivo de la búsqueda, p.ej.
     *   "Desde 29/08/2026 22:30 hasta 30/08/2026 22:30 · jornada 30/08/2026 · turnos N, M, T"
     *   "Desde 30/08/2026 06:00 hasta 30/08/2026 22:30 · jornada 30/08/2026 · turnos M, T (06:00–22:30 de cada jornada)"
     *   "Desde 29/08/2026 14:00 hasta 30/08/2026 10:30"  (modo rango)
     * En modo jornada con subconjunto de turnos, las horas son la envolvente del primer
     * y último turno seleccionados (orden de jornada N, M, T); con turnos no contiguos
     * (N y T) se indica.
     */
    function etiquetaRango(array $r): string {
        if ($r['modo'] === 'rango') {
            return 'Desde ' . fmtDt($r['desde_dt']) . ' hasta ' . fmtDt($r['hasta_dt']);
        }
        $orden = ['N', 'M', 'T'];
        $sel = array_values(array_filter($orden, fn($t) => in_array($t, $r['turnos'], true)));
        $todos = count($sel) === 0 || count($sel) === 3;
        $jorn = $r['fdesde'] === $r['fhasta']
            ? 'jornada ' . date('d/m/Y', strtotime($r['fdesde']))
            : 'jornadas ' . date('d/m/Y', strtotime($r['fdesde'])) . ' → ' . date('d/m/Y', strtotime($r['fhasta']));
        if ($todos) {
            return 'Desde ' . fmtDt($r['desde_dt']) . ' hasta ' . fmtDt($r['hasta_dt']) . " · $jorn · turnos N, M, T";
        }
        // Envolvente: inicio del primer turno seleccionado en fdesde, fin del último en fhasta.
        $ini = ['N' => date('Y-m-d', strtotime($r['fdesde'] . ' -1 day')) . ' ' . TURNOS_HORARIO['N']['ini'],
                'M' => $r['fdesde'] . ' ' . TURNOS_HORARIO['M']['ini'],
                'T' => $r['fdesde'] . ' ' . TURNOS_HORARIO['T']['ini']];
        $fin = ['N' => $r['fhasta'] . ' ' . TURNOS_HORARIO['N']['fin'],
                'M' => $r['fhasta'] . ' ' . TURNOS_HORARIO['M']['fin'],
                'T' => $r['fhasta'] . ' ' . TURNOS_HORARIO['T']['fin']];
        $primero = $sel[0]; $ultimo = $sel[count($sel) - 1];
        $contiguo = count($sel) === 1 || (count($sel) === 2 && array_search($ultimo, $orden) - array_search($primero, $orden) === 1);
        $franja = $contiguo
            ? ' (' . TURNOS_HORARIO[$primero]['ini'] . '–' . TURNOS_HORARIO[$ultimo]['fin'] . ' de cada jornada)'
            : ' (no contiguos)';
        return 'Desde ' . fmtDt($ini[$primero]) . ' hasta ' . fmtDt($fin[$ultimo]) . " · $jorn · turno"
            . (count($sel) > 1 ? 's ' : ' ') . implode(', ', $sel) . $franja;
    }

    /** Bloque `rango_efectivo` para las respuestas JSON. */
    function rangoEfectivoJson(array $r): array {
        return [
            'modo'     => $r['modo'],
            'desde_dt' => $r['desde_dt'],
            'hasta_dt' => $r['hasta_dt'],
            'fdesde'   => $r['fdesde'],
            'fhasta'   => $r['fhasta'],
            'turnos'   => $r['turnos'] ?: ['N', 'M', 'T'],
            'alineado' => $r['alineado'],
            'calculo'  => $r['calculo'],
            'etiqueta' => $r['etiqueta'],
        ];
    }
}
