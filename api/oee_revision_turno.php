<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';

/**
 * "Revisión de Operaciones" (módulo oculto tras "Rango") — pestaña "Reunión de turno".
 * Equivalente en vivo de Revision_turno/Doblado_CNC/Soldadura/Termoconformado del Excel
 * de referencia, más dos grupos añadidos el 2026-11-24:
 *   - TROQUELADOS: máquinas MAPEX de la sección (mismo criterio que "Análisis del periodo":
 *     PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT) + Lectra/Sysco/Kiss, que NO registran en
 *     MAPEX y solo tienen datos en Whales (mode=whales).
 *   - AUXILIARES: solo Whales (sin máquinas MAPEX).
 *
 * mode=whales → producción Whales del turno/jornada por fuente: fabricado = movimientos
 * U05 (trasvase de la ubicación de la célula a almacén), rechazo = movimientos C11
 * (CALIDAD → CALIDAD_NOK) de bultos (idHu o su idHuOrigen) que esa célula fabricó con un U05 anterior,
 * contados por la fecha del C11; inventario = fabricado − rechazo; más la media diaria
 * de los 7 días. (El usuario dijo primero U10 y luego C10; en Whales U10 = ABASTECER y
 * C10 = MATERIAL OK, así que se confirmó C11 = MATERIAL NOK el 2026-11-24.)
 *
 * mode=matriz_planta → tabla de la vista Planta: una fila por grupo (Doblado CNC,
 * Soldadura, Termoconformado, Troquelados, Auxiliares) + Total planta, con Plan
 * Attainment, OEE, % mano de obra y PNP del turno/jornada.
 * Whales es SOLO LECTURA y se consulta únicamente al abrir la pastilla (decisión del
 * usuario 2026-11-24), nunca en segundo plano.
 */

const GRUPOS_TURNO_VALIDOS = ['PLANTA', 'DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO', 'TROQUELADOS', 'AUXILIARES'];

/**
 * Fuentes Whales por grupo (verificado contra Whales el 2026-11-24):
 *  - ubicacion: Whales.movimientos.ubicacionOrigen de los U05 de esa célula. Sysco y Kiss
 *    no tienen ubicación propia: comparten la ubicación TROQUELADOS (confirmado por el
 *    usuario), así que se separan por la REFERENCIA fabricada según el listado
 *    config/troquelados_referencias_maquina.json ('refs' = clave de ese fichero). 'refs' =
 *    '*RESTO' recoge lo de esa ubicación que no está en el listado (solo se muestra si hay datos).
 *  - celulas: Whales.produccionCelulas.celula equivalente (CORT001=LECTRA, TROQ1=KISS,
 *    TROQ2=SYSCO, AUX000=AUXILIAR); solo informativo.
 */
const WHALES_FUENTES_GRUPO = [
    'TROQUELADOS' => [
        ['clave' => 'LECTRA',      'etiqueta' => 'Lectra',       'ubicacion' => 'LECTRA',      'celulas' => ['CORT001'], 'bloque' => 'LECTRA'],
        ['clave' => 'SYSCO',       'etiqueta' => 'Sysco',        'ubicacion' => 'TROQUELADOS', 'celulas' => ['TROQ2'], 'refs' => 'SYSCO', 'bloque' => 'SYSCO'],
        ['clave' => 'KISS',        'etiqueta' => 'Kiss',         'ubicacion' => 'TROQUELADOS', 'celulas' => ['TROQ1'], 'refs' => 'KISS', 'bloque' => 'KISS'],
        ['clave' => 'TROQ_RESTO',  'etiqueta' => 'Troquelados sin asignar', 'ubicacion' => 'TROQUELADOS', 'celulas' => [], 'refs' => '*RESTO'],
    ],
    // Auxiliares: U05 con ubicacionOrigen COMPRAVENTA o MONTAJEEPDM (definido por el usuario
    // 2026-11-24; sustituye a AUX-0N, que solo tenía salidas S15 y ningún U05).
    'AUXILIARES' => [
        ['clave' => 'COMPRAVENTA', 'etiqueta' => 'Compraventa',  'ubicacion' => 'COMPRAVENTA', 'celulas' => ['AUX000'], 'bloque' => 'TRASVASE'],
        ['clave' => 'MONTAJEEPDM', 'etiqueta' => 'Montaje EPDM', 'ubicacion' => 'MONTAJEEPDM', 'celulas' => ['AUX000'], 'bloque' => 'TRASVASE'],
    ],
];
/**
 * Plan del Excel de planificación diaria por grupo Whales: bloque de la hoja PLANIFICACIÓN
 * (col A) cuyas referencias se comparan con lo fabricado. Auxiliares = TRASVASE (verificado
 * 2026-11-24: las 19 referencias de COMPRAVENTA/MONTAJEEPDM presentes en el Excel están todas
 * en el bloque TRASVASE y en ningún otro).
 */
const WHALES_PLAN_BLOQUE = ['AUXILIARES' => 'TRASVASE'];
const WHALES_CODIGO_FABRICADO = 'U05';
/** Máquinas MAPEX de la pastilla Troquelados (Desc_maquina): solo el robot de acas. */
const TROQUELADOS_MAQUINAS_MAPEX = ['MONTAJE AUTOMATICO'];
const WHALES_CODIGO_RECHAZO = 'C11';

/** Listado referencia → máquina (KISS/SYSCO) de config/troquelados_referencias_maquina.json. */
function _whalesRefsMaquina(): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $j = json_decode((string)@file_get_contents(__DIR__ . '/../config/troquelados_referencias_maquina.json'), true);
    foreach ((array)$j as $maq => $refs) {
        if (!is_array($refs) || $maq[0] === '_') continue;
        foreach ($refs as $r) $map[strtoupper(trim((string)$r))] = $maq;
    }
    return $map;
}

/** Clave de fuente para un (ubicacion, referencia) según WHALES_FUENTES_GRUPO del grupo. */
function _whalesFuenteDe(array $fuentes, string $ubi, string $ref): ?string {
    $maqRef = _whalesRefsMaquina()[strtoupper(trim($ref))] ?? null;
    $resto = null;
    foreach ($fuentes as $f) {
        if (strtoupper($f['ubicacion']) !== strtoupper(trim($ubi))) continue;
        $refs = $f['refs'] ?? null;
        if ($refs === null) return $f['clave'];
        if ($refs === '*RESTO') { $resto = $f['clave']; continue; }
        if ($maqRef === $refs) return $f['clave'];
    }
    return $resto;
}

/**
 * Máquinas EXCLUIDAS TEMPORALMENTE de la Reunión de turno (petición del usuario 2026-11-30):
 * los "CENTRO DE TRABAJO MANUAL" (CTM1–CTM6, tipo Auxiliares) no computan en ningún resultado
 * (pastillas, top PNP/rendimiento, matriz de Planta y Total planta). CTM1 registra tiempo en
 * marcha negativo en F_his_ct. Prefijos de Desc_maquina; para reactivarlas, vaciar la lista.
 */
const REUNION_EXCLUIR_MAQUINAS_DESC = ['CENTRO DE TRABAJO MANUAL'];

function _maquinaExcluidaReunion(string $desc): bool {
    $d = mb_strtoupper(trim($desc), 'UTF-8');
    foreach (REUNION_EXCLUIR_MAQUINAS_DESC as $pref) if (strpos($d, $pref) === 0) return true;
    return false;
}

/** Máquinas activas excluidas de la Reunión de turno (para avisarlo en pantalla y PDF). */
function _maquinasExcluidasReunion(): array {
    $out = [];
    foreach (fetchAll('mapex', "SELECT Cod_maquina, Desc_maquina FROM cfg_maquina WHERE Activo = 1") as $r)
        if (_maquinaExcluidaReunion((string)($r['Desc_maquina'] ?? ''))) $out[] = ['cod' => (string)$r['Cod_maquina'], 'desc' => trim((string)$r['Desc_maquina'])];
    return $out;
}

function _codMaquinasDeGrupoTurno(string $grupo): array {
    if ($grupo === 'AUXILIARES') return []; // solo Whales
    // NOTA: cfg_maquina no tiene columna 'Activa' (confirmado contra el esquema real en
    // Task 3 vía INFORMATION_SCHEMA.COLUMNS) — la columna correcta es 'Activo'.
    $rows = array_values(array_filter(
        fetchAll('mapex', "SELECT Cod_maquina, Desc_maquina FROM cfg_maquina WHERE Activo = 1"),
        fn($r) => !_maquinaExcluidaReunion((string)($r['Desc_maquina'] ?? ''))
    ));
    if ($grupo === 'PLANTA') return array_column($rows, 'Cod_maquina');
    $out = [];
    foreach ($rows as $r) {
        if ($grupo === 'TROQUELADOS') {
            // Solo el Montaje Automático (robot de acas): las prensas 3D son Termoconformado y
            // Lectra/Sysco/Kiss solo están en Whales (decisión del usuario 2026-11-25).
            if (in_array(trim((string)($r['Desc_maquina'] ?? '')), TROQUELADOS_MAQUINAS_MAPEX, true)) $out[] = $r['Cod_maquina'];
            continue;
        }
        if (PlanAttainmentAgg::maquinaEnGrupoReunion((string)$r['Cod_maquina']) === $grupo) $out[] = $r['Cod_maquina'];
    }
    return $out;
}

/**
 * Intervalos [ini, fin) de reloj de los turnos pedidos para la jornada $fecha, según
 * TURNOS_HORARIO (la Noche empieza a las 22:30 del día natural anterior).
 * @return array<array{0:string,1:string}> pares 'Y-m-d H:i:s'
 */
function _intervalosTurnos(string $fecha, array $turnos): array {
    $out = [];
    foreach (['N', 'M', 'T'] as $c) {
        if (!in_array($c, $turnos, true)) continue;
        $h = TURNOS_HORARIO[$c];
        $diaIni = $c === 'N' ? date('Y-m-d', strtotime($fecha . ' -1 day')) : $fecha;
        $out[] = ["$diaIni {$h['ini']}:00", "$fecha {$h['fin']}:00"];
    }
    return $out;
}

/** Máximo de jornadas que admite un periodo de la Reunión de turno (filtros rápidos: mes ≤ 31). */
const RANGO_MAX_DIAS = 93;

/** Jornadas (Y-m-d) de $desde a $hasta, ambas incluidas. */
function _diasRango(string $desde, string $hasta): array {
    $out = [];
    for ($t = strtotime($desde), $fin = strtotime($hasta); $t <= $fin; $t = strtotime('+1 day', $t)) $out[] = date('Y-m-d', $t);
    return $out;
}

/**
 * Intervalos de reloj de los turnos pedidos en todas las jornadas de $desde a $hasta, en
 * orden y fusionando los contiguos (N→M→T→N de la jornada siguiente comparten frontera):
 * 'Todo el día' de un mes queda en un único intervalo y la consulta Whales no crece con el rango.
 */
function _intervalosRango(string $desde, string $hasta, array $turnos): array {
    $out = [];
    foreach (_diasRango($desde, $hasta) as $f) {
        foreach (_intervalosTurnos($f, $turnos) as $p) {
            $n = count($out);
            if ($n && $out[$n - 1][1] === $p[0]) $out[$n - 1][1] = $p[1];
            else $out[] = $p;
        }
    }
    return $out;
}

/**
 * Periodo con el que se comparan las pastillas (decisión del usuario 2026-11-30):
 *  - una sola jornada → los 7 días que acaban en ella ("media 7 días", como siempre);
 *  - un rango → el periodo anterior equivalente en calendario (mes previo o mismo tramo
 *    semanas atrás, ver abajo), con etiqueta 'mes anterior' / 'semana anterior' / 'periodo anterior'.
 * Los valores aditivos (PNP, piezas) de la comparativa se escalan a la duración del periodo
 * visto (× dias / dias_comparativa), así un día se compara con la media diaria de la semana
 * y un mes de 30 días con el mes previo de 31 llevado a 30.
 * @return array{desde:string,hasta:string,dias:int,etiqueta:string}
 */
function _periodoComparativo(string $desde, string $hasta): array {
    $dias = count(_diasRango($desde, $hasta));
    $mk = fn(string $d, string $h, string $etq) => ['desde' => $d, 'hasta' => $h, 'dias' => count(_diasRango($d, $h)), 'etiqueta' => $etq];
    if ($dias === 1) return $mk(date('Y-m-d', strtotime("$hasta -6 days")), $hasta, 'media 7 días');
    // Alineado con el calendario para que la comparativa tenga la misma composición de días
    // laborables y fines de semana (corregido 2026-11-30):
    //  - periodo que empieza el día 1 dentro de un mes (Mes anterior / Mes actual) → mismo
    //    tramo del mes previo (mes completo si el periodo llega a fin de mes);
    if (substr($desde, 8, 2) === '01' && substr($desde, 0, 7) === substr($hasta, 0, 7)) {
        $iniPrev = date('Y-m-01', strtotime("$desde -1 month"));
        $finPrev = date('Y-m-t', strtotime($iniPrev));
        $finMes = $hasta === date('Y-m-t', strtotime($hasta));
        $hPrev = $finMes ? $finPrev : min($finPrev, substr($iniPrev, 0, 8) . substr($hasta, 8, 2));
        return $mk($iniPrev, $hPrev, 'mes anterior');
    }
    //  - cualquier otro → el mismo tramo desplazado semanas enteras (Semana anterior Lun–Sáb
    //    → Lun–Sáb previo): k = semanas necesarias para no solapar.
    $k = (int)ceil($dias / 7) * 7;
    return $mk(date('Y-m-d', strtotime("$desde -$k days")), date('Y-m-d', strtotime("$hasta -$k days")),
               $k === 7 ? 'semana anterior' : 'periodo anterior');
}

/**
 * Producción Whales de las fuentes de $grupo para las jornadas $desde..$hasta (turnos
 * pedidos) y su comparativa (_periodoComparativo: media 7 días o periodo anterior), en
 * 'media_7d' (nombre histórico de la clave) escalada a la duración del periodo.
 */
function _whalesGrupo(string $grupo, string $desde, string $hasta, array $turnos): array {
    $fuentes = WHALES_FUENTES_GRUPO[$grupo] ?? [];
    if (empty($fuentes)) return ['fuentes' => [], 'total' => null];

    // Intervalos del periodo y de la comparativa. Con una sola jornada la comparativa
    // (7 días) contiene al periodo; con un rango son disjuntos: se leen ambos a la vez.
    $dias = count(_diasRango($desde, $hasta));
    $cmp = _periodoComparativo($desde, $hasta);
    $intDia = _intervalosRango($desde, $hasta, $turnos);
    $int7 = _intervalosRango($cmp['desde'], $cmp['hasta'], $turnos);
    $ini7 = min($int7[0][0], $intDia[0][0]);
    $fin7 = max(end($int7)[1], end($intDia)[1]);
    $condDia = implode(' OR ', array_fill(0, count($intDia), '(fecha >= ? AND fecha < ?)'));
    $condCmp = implode(' OR ', array_fill(0, count($int7), '(fecha >= ? AND fecha < ?)'));
    $cond7 = "$condDia OR $condCmp";
    $pDia = array_merge(...$intDia);
    $pCmp = array_merge(...$int7);
    $p7 = array_merge($pDia, $pCmp);

    // Fabricado (U05 desde la ubicación de la célula).
    $ubis = array_values(array_unique(array_column($fuentes, 'ubicacion')));
    $phU = implode(',', array_fill(0, count($ubis), '?'));
    $rowsFab = fetchAll('whales', "
        SELECT m.ubicacionOrigen AS ubicacion, LTRIM(RTRIM(ISNULL(rf.referencia, ''))) AS referencia,
               SUM(CASE WHEN " . str_replace('fecha', 'm.fecha', $condDia) . " THEN m.piezas ELSE 0 END) AS dia,
               SUM(CASE WHEN " . str_replace('fecha', 'm.fecha', $condCmp) . " THEN m.piezas ELSE 0 END) AS sem
        FROM movimientos m WITH (NOLOCK)
        LEFT JOIN referencias rf ON rf.idReferencia = m.idReferencia
        WHERE m.codigo = ? AND ISNULL(m.cancelar, 0) = 0
          AND m.ubicacionOrigen IN ($phU)
          AND m.fecha >= ? AND m.fecha < ? AND (" . str_replace('fecha', 'm.fecha', $cond7) . ")
        GROUP BY m.ubicacionOrigen, LTRIM(RTRIM(ISNULL(rf.referencia, '')))
    ", array_merge($pDia, $pCmp, [WHALES_CODIGO_FABRICADO], $ubis, [$ini7, $fin7], $p7));
    $fab = []; // clave de fuente → ['dia','sem']
    $fabRef = []; // REFERENCIA → piezas fabricadas en los turnos pedidos (para Planificado vs Fabricado)
    $fabFR = [];  // clave de fuente → REFERENCIA → piezas U05 en los turnos pedidos
    foreach ($rowsFab as $r) {
        $k = _whalesFuenteDe($fuentes, (string)$r['ubicacion'], (string)$r['referencia']);
        if ($k === null) continue;
        $refU = mb_strtoupper(trim((string)$r['referencia']), 'UTF-8');
        if ($refU !== '' && (float)$r['dia'] != 0) {
            $fabRef[$refU] = ($fabRef[$refU] ?? 0.0) + (float)$r['dia'];
            $fabFR[$k][$refU] = ($fabFR[$k][$refU] ?? 0.0) + (float)$r['dia'];
        }
        $fab[$k]['dia'] = ($fab[$k]['dia'] ?? 0.0) + (float)$r['dia'];
        $fab[$k]['sem'] = ($fab[$k]['sem'] ?? 0.0) + (float)$r['sem'];
    }

    // Rechazo: C11 (material NOK en calidad) de bultos fabricados por la célula (U05 previo
    // desde su ubicación). Al rechazar, Whales separa el NOK a un bulto nuevo y deja el
    // original en idHuOrigen, así que se busca el U05 en idHu o idHuOrigen (verificado
    // 2026-11-24: así se atribuyen ~70% de los C11). TOP 1 evita contar dos veces.
    $condDiaC = str_replace('fecha', 'c.fecha', $condDia);
    $condCmpC = str_replace('fecha', 'c.fecha', $condCmp);
    $cond7C = str_replace('fecha', 'c.fecha', $cond7);
    $rowsRec = fetchAll('whales', "
        SELECT x.ubicacion, LTRIM(RTRIM(ISNULL(rf.referencia, ''))) AS referencia,
               SUM(CASE WHEN $condDiaC THEN c.piezas ELSE 0 END) AS dia,
               SUM(CASE WHEN $condCmpC THEN c.piezas ELSE 0 END) AS sem
        FROM movimientos c WITH (NOLOCK)
        LEFT JOIN referencias rf ON rf.idReferencia = c.idReferencia
        CROSS APPLY (
            SELECT TOP 1 u.ubicacionOrigen AS ubicacion
            FROM movimientos u WITH (NOLOCK)
            WHERE u.idHu IN (c.idHu, c.idHuOrigen) AND u.codigo = ? AND ISNULL(u.cancelar, 0) = 0
              AND u.ubicacionOrigen IN ($phU) AND u.fecha <= c.fecha
            ORDER BY u.fecha DESC
        ) x
        WHERE c.codigo = ? AND ISNULL(c.cancelar, 0) = 0
          AND c.fecha >= ? AND c.fecha < ? AND ($cond7C)
        GROUP BY x.ubicacion, LTRIM(RTRIM(ISNULL(rf.referencia, '')))
    ", array_merge($pDia, $pCmp, [WHALES_CODIGO_FABRICADO], $ubis, [WHALES_CODIGO_RECHAZO, $ini7, $fin7], $p7));
    $rec = [];
    $recFR = []; // clave de fuente → REFERENCIA → piezas C11 en los turnos pedidos
    foreach ($rowsRec as $r) {
        $k = _whalesFuenteDe($fuentes, (string)$r['ubicacion'], (string)$r['referencia']);
        if ($k === null) continue;
        $refU = mb_strtoupper(trim((string)$r['referencia']), 'UTF-8');
        if ($refU !== '' && (float)$r['dia'] != 0) $recFR[$k][$refU] = ($recFR[$k][$refU] ?? 0.0) + (float)$r['dia'];
        $rec[$k]['dia'] = ($rec[$k]['dia'] ?? 0.0) + (float)$r['dia'];
        $rec[$k]['sem'] = ($rec[$k]['sem'] ?? 0.0) + (float)$r['sem'];
    }

    // Comparativa escalada a la duración del periodo: 1 jornada → media diaria de 7 días;
    // periodo → total del periodo anterior equivalente × dias / dias_comparativa.
    $esc = $dias / $cmp['dias'];
    $mk = function (float $f, float $r, float $f7, float $r7) use ($esc): array {
        return [
            'fabricado' => (int)round($f), 'rechazo' => (int)round($r), 'inventario' => (int)round($f - $r),
            'media_7d' => ['fabricado' => round($f7 * $esc, 1), 'rechazo' => round($r7 * $esc, 1), 'inventario' => round(($f7 - $r7) * $esc, 1)],
        ];
    };
    $out = []; $tf = $tr = $tf7 = $tr7 = 0.0;
    foreach ($fuentes as $f) {
        $fd = $fab[$f['clave']] ?? ['dia' => 0.0, 'sem' => 0.0];
        $rd = $rec[$f['clave']]['dia'] ?? 0.0;
        $r7 = $rec[$f['clave']]['sem'] ?? 0.0;
        // La fila "sin asignar" solo aparece si tiene datos (en el turno o en los 7 días).
        if (($f['refs'] ?? null) === '*RESTO' && $fd['dia'] == 0 && $fd['sem'] == 0 && $rd == 0 && $r7 == 0) continue;
        $out[] = ['clave' => $f['clave'], 'etiqueta' => $f['etiqueta'], 'ubicacion' => $f['ubicacion'],
                  'celulas' => $f['celulas']] + $mk($fd['dia'], $rd, $fd['sem'], $r7);
        $tf += $fd['dia']; $tr += $rd; $tf7 += $fd['sem']; $tr7 += $r7;
    }
    return [
        'fuentes' => $out,
        'total' => $mk($tf, $tr, $tf7, $tr7),
        'intervalos' => array_map(fn($p) => ['desde' => $p[0], 'hasta' => $p[1]], $intDia),
        'codigo_fabricado' => WHALES_CODIGO_FABRICADO,
        'codigo_rechazo' => WHALES_CODIGO_RECHAZO,
        'comparativa' => $cmp,
        'plan' => isset(WHALES_PLAN_BLOQUE[$grupo]) ? _planVsFabricado(WHALES_PLAN_BLOQUE[$grupo], $desde, $hasta, $turnos, $fabRef) : null,
        'maquinas' => _whalesMaquinas($fuentes, $desde, $hasta, $turnos, $fabFR, $recFR),
    ];
}

/**
 * Tabla "por máquina y referencia" de la pastilla (decisión del usuario 2026-11-25):
 *  - Fabricado NOK = C11 (material NOK en calidad) de bultos de esa máquina, por la fecha del C11.
 *  - Fabricado OK  = U05 − NOK de la referencia (mín. 0): el U05 lleva al almacén todo lo
 *    fabricado y el C11 aparta después lo rechazado.
 *  - Previsto = Excel de planificación diaria, hoja PLANIFICACIÓN, bloque de la máquina
 *    ('bloque' de WHALES_FUENTES_GRUPO), cantidad diaria prevista I+J × horas del turno / 24,
 *    con el mismo convenio de fichero que el Plan Attainment. Si varias máquinas comparten
 *    bloque (Auxiliares → TRASVASE), cada referencia planificada va a la máquina que la
 *    fabricó en el turno o, si no se fabricó, a la que más la ha fabricado en 90 días.
 */
function _whalesMaquinas(array $fuentes, string $desde, string $hasta, array $turnos, array $fabFR, array $recFR): array {
    // Plan por bloque y referencia de los turnos pedidos, según el GANTT del Excel (cuándo
    // está programada cada referencia), igual que el Plan Attainment de las máquinas MAPEX.
    // Corregido 2026-11-27: antes se repartía la cantidad diaria × horas/24 entre los 3 turnos,
    // y una referencia programada para la mañana siguiente (p. ej. 54159301 en Lectra) salía
    // en la tarde de la jornada anterior. Solo si la máquina no tiene ninguna programación en el
    // GANT del fichero se usa el reparto proporcional (se indica en 'reparto').
    $planBloque = []; $faltan = []; $ficheros = []; $reparto = [];
    $bloques = array_values(array_unique(array_filter(array_map(fn($f) => $f['bloque'] ?? null, $fuentes))));
    // Un periodo recorre cada jornada × turno; el fichero (dmy) se repite entre turnos y
    // jornadas contiguas, así que su lectura (bloques + schedule) se memoriza por petición.
    $memoFich = [];
    foreach (_diasRango($desde, $hasta) as $fecha) foreach ($turnos as $c) {
        $dmy = PlanExcelReader::excelDateForShift($fecha, $c);
        if (!array_key_exists($dmy, $memoFich)) {
            $pb = PlanExcelReader::cantidadDiariaPorBloque($dmy);
            $sc = [];
            if ($pb !== null) {
                $local = PlanExcelReader::ensureLocalCopy($dmy);
                $sc = $local ? (PlanExcelReader::parseExcel($local, $dmy)['schedule'] ?? []) : [];
            }
            $memoFich[$dmy] = [$pb, $sc];
        }
        [$porBloque, $sched] = $memoFich[$dmy];
        if ($porBloque === null) { $faltan[$dmy] = true; continue; }
        $ficheros[$dmy] = true;
        [$ini, $fin] = _intervalosTurnos($fecha, [$c])[0];
        $gantt = PlanExcelReader::getPlanPorHora($fecha, $c, [['ini' => $ini, 'fin' => $fin, 'hora' => 0]]);
        foreach ($bloques as $b) {
            $maqDesc = PlanExcelReader::normalizeDesc($b);
            if (isset($sched[$maqDesc])) {
                $reparto[$b]['gantt'] = true;
                foreach ($gantt as $g) {
                    if ($g['maquina'] !== $maqDesc) continue;
                    $ref = mb_strtoupper(trim((string)$g['cod_articulo']), 'UTF-8');
                    $planBloque[$b][$ref] = ($planBloque[$b][$ref] ?? 0.0) + (float)$g['ud'];
                }
            } elseif (!empty($porBloque[$b])) {
                $reparto[$b]['diario'] = true;
                $frac = _horasTurnos([$c]) / 24;
                foreach ($porBloque[$b] as $ref => $ud)
                    $planBloque[$b][(string)$ref] = ($planBloque[$b][(string)$ref] ?? 0.0) + $ud * $frac;
            }
        }
    }
    // Reparto del plan entre las máquinas de cada bloque.
    $planFR = [];
    $porBloque = [];
    foreach ($fuentes as $f) if (!empty($f['bloque'])) $porBloque[$f['bloque']][] = $f;
    foreach ($porBloque as $b => $fs) {
        $refs = $planBloque[$b] ?? [];
        if (!$refs) continue;
        if (count($fs) === 1) { $planFR[$fs[0]['clave']] = $refs; continue; }
        $sinFab = [];
        foreach ($refs as $ref => $v) {
            $dueno = null;
            foreach ($fs as $f) if (isset($fabFR[$f['clave']][$ref])) { $dueno = $f['clave']; break; }
            if ($dueno === null) { $sinFab[] = (string)$ref; continue; }
            $planFR[$dueno][$ref] = $v;
        }
        if ($sinFab) {
            $ubiClave = [];
            foreach ($fs as $f) $ubiClave[strtoupper($f['ubicacion'])] = $f['clave'];
            $hist = [];
            try {
                $phR = implode(',', array_fill(0, count($sinFab), '?'));
                $phU = implode(',', array_fill(0, count($ubiClave), '?'));
                foreach (fetchAll('whales', "
                    SELECT LTRIM(RTRIM(rf.referencia)) AS ref, m.ubicacionOrigen AS ubi, SUM(m.piezas) AS p
                    FROM movimientos m WITH (NOLOCK) JOIN referencias rf ON rf.idReferencia = m.idReferencia
                    WHERE m.codigo = ? AND ISNULL(m.cancelar, 0) = 0 AND m.fecha >= ?
                      AND m.ubicacionOrigen IN ($phU) AND LTRIM(RTRIM(rf.referencia)) IN ($phR)
                    GROUP BY LTRIM(RTRIM(rf.referencia)), m.ubicacionOrigen
                ", array_merge([WHALES_CODIGO_FABRICADO, date('Y-m-d', strtotime("$hasta -90 days"))], array_keys($ubiClave), $sinFab)) as $r) {
                    $ref = mb_strtoupper((string)$r['ref'], 'UTF-8');
                    if (!isset($hist[$ref]) || (float)$r['p'] > $hist[$ref][1])
                        $hist[$ref] = [$ubiClave[strtoupper(trim((string)$r['ubi']))] ?? null, (float)$r['p']];
                }
            } catch (\Throwable $e) { /* sin histórico: va a la primera máquina */ }
            foreach ($sinFab as $ref) {
                $dueno = $hist[$ref][0] ?? $fs[0]['clave'];
                $planFR[$dueno][$ref] = $refs[$ref];
            }
        }
    }

    // Descripciones (Whales, una consulta).
    $todas = [];
    foreach ([$fabFR, $recFR, $planFR] as $src) foreach ($src as $m) foreach ($m as $ref => $_) $todas[(string)$ref] = true;
    $desc = [];
    foreach (array_chunk(array_keys($todas), 500) as $ch) {
        $ph = implode(',', array_fill(0, count($ch), '?'));
        foreach (fetchAll('whales', "SELECT LTRIM(RTRIM(referencia)) AS ref, MAX(ISNULL(descripcion, '')) AS d
            FROM referencias WITH (NOLOCK) WHERE LTRIM(RTRIM(referencia)) IN ($ph) GROUP BY LTRIM(RTRIM(referencia))", $ch) as $r)
            $desc[mb_strtoupper((string)$r['ref'], 'UTF-8')] = (string)$r['d'];
    }

    $out = [];
    foreach ($fuentes as $f) {
        $k = $f['clave'];
        $refs = array_unique(array_merge(array_keys($fabFR[$k] ?? []), array_keys($recFR[$k] ?? []), array_keys($planFR[$k] ?? [])));
        if (($f['refs'] ?? null) === '*RESTO' && !$refs) continue;
        $filas = []; $tP = $tOk = $tNok = 0.0;
        foreach ($refs as $ref) {
            $ref = (string)$ref;
            $fab = $fabFR[$k][$ref] ?? 0.0; $nok = $recFR[$k][$ref] ?? 0.0; $p = $planFR[$k][$ref] ?? null;
            $ok = max(0.0, $fab - $nok);
            $filas[] = ['referencia' => $ref, 'descripcion' => $desc[mb_strtoupper($ref, 'UTF-8')] ?? '',
                        'previsto' => $p === null ? null : (int)round($p), 'ok' => (int)round($ok), 'nok' => (int)round($nok)];
            $tP += $p ?? 0.0; $tOk += $ok; $tNok += $nok;
        }
        usort($filas, fn($a, $b) => [($b['previsto'] ?? -1), $b['ok']] <=> [($a['previsto'] ?? -1), $a['ok']]);
        $out[] = ['clave' => $k, 'etiqueta' => $f['etiqueta'], 'bloque' => $f['bloque'] ?? null,
                  'con_plan' => !empty($planBloque[$f['bloque'] ?? ''] ?? []) || !empty($reparto[$f['bloque'] ?? '']['gantt']),
                  'reparto' => array_keys($reparto[$f['bloque'] ?? ''] ?? []),
                  'previsto' => (int)round($tP), 'ok' => (int)round($tOk), 'nok' => (int)round($tNok), 'referencias' => $filas];
    }
    return ['filas' => $out, 'ficheros' => array_keys($ficheros), 'ficheros_faltan' => array_keys($faltan)];
}

/**
 * Planificado (Excel de planificación diaria, bloque $bloque, "cantidad diaria prevista" I+J)
 * contra Fabricado (U05 de Whales) por referencia, para la jornada $fecha y los turnos pedidos.
 *  - Fichero de cada turno: el mismo convenio que el Plan Attainment (Tarde X → fichero X;
 *    Mañana y Noche X → fichero X-1; PlanExcelReader::excelDateForShift).
 *  - El bloque no tiene parrilla horaria (cantidad del día), así que el plan del turno es la
 *    cantidad diaria × horas del turno / 24 (los 3 turnos suman un día completo).
 *  - Atendido por referencia = min(fabricado, planificado), con el mismo emparejamiento de
 *    variantes de referencia que el Plan Attainment (attainWithFuzzyMatch).
 *  - Plan Attainment = Σ atendido / Σ planificado.
 */
// NOTA (revisión 2026-11-30): en un periodo de varias jornadas el atendido es min(Σfabricado,
// Σplan) del periodo, no Σ min() por jornada×turno como PlanAttainmentAgg, así que puede salir
// optimista. El bloque 'plan' no se muestra hoy ni en pantalla ni en el PDF; si se usa, desglosar
// $fabRef por jornada×turno antes.
function _planVsFabricado(string $bloque, string $desde, string $hasta, array $turnos, array $fabRef): array {
    $plan = []; $ficheros = []; $faltan = [];
    foreach (_diasRango($desde, $hasta) as $fecha) foreach ($turnos as $c) {
        $dmy = PlanExcelReader::excelDateForShift($fecha, $c);
        $porBloque = PlanExcelReader::cantidadDiariaPorBloque($dmy);
        if ($porBloque === null) { $faltan[$dmy] = true; continue; }
        $ficheros[$dmy] = true;
        $frac = _horasTurnos([$c]) / 24;
        foreach ($porBloque[$bloque] ?? [] as $ref => $ud) $plan[$ref] = ($plan[$ref] ?? 0.0) + $ud * $frac;
    }
    $kPlan = []; $kProd = [];
    foreach ($plan as $ref => $v) $kPlan["X|$ref"] = $v;
    foreach ($fabRef as $ref => $v) $kProd["X|$ref"] = $v;
    $att = PlanAttainmentAgg::attainWithFuzzyMatch($kPlan, $kProd);

    // Descripciones desde Whales (solo lectura; una consulta).
    $refs = array_values(array_unique(array_merge(array_keys($plan), array_keys($fabRef))));
    $desc = [];
    if ($refs) {
        foreach (array_chunk($refs, 500) as $ch) {
            $ph = implode(',', array_fill(0, count($ch), '?'));
            foreach (fetchAll('whales', "SELECT LTRIM(RTRIM(referencia)) AS ref, MAX(ISNULL(descripcion, '')) AS d
                FROM referencias WITH (NOLOCK) WHERE LTRIM(RTRIM(referencia)) IN ($ph) GROUP BY LTRIM(RTRIM(referencia))", $ch) as $r)
                $desc[mb_strtoupper((string)$r['ref'], 'UTF-8')] = (string)$r['d'];
        }
    }
    $filas = []; $tP = $tA = $tFabPlan = $tFabSin = 0.0;
    foreach ($refs as $ref) {
        $p = $plan[$ref] ?? 0.0; $f = $fabRef[$ref] ?? 0.0; $a = $att["X|$ref"] ?? 0.0;
        $filas[] = ['referencia' => (string)$ref, 'descripcion' => $desc[$ref] ?? '',
                    'planificado' => (int)round($p), 'fabricado' => (int)round($f), 'atendido' => (int)round($a),
                    'cumplimiento' => $p > 0 ? round($a / $p, 4) : null, 'en_plan' => $p > 0];
        $tP += $p; $tA += $a;
        if ($p > 0) $tFabPlan += $f; else $tFabSin += $f;
    }
    // Primero lo planificado (mayor plan primero), después lo fabricado fuera de plan.
    usort($filas, fn($x, $y) => [$y['en_plan'], $y['planificado'], $y['fabricado']] <=> [$x['en_plan'], $x['planificado'], $x['fabricado']]);
    $pa = $tP > 0 ? round($tA / $tP, 4) : null;
    return [
        'bloque' => $bloque, 'ficheros' => array_keys($ficheros), 'ficheros_faltan' => array_keys($faltan),
        'planificado' => (int)round($tP), 'atendido' => (int)round($tA),
        'fabricado_en_plan' => (int)round($tFabPlan), 'fabricado_fuera_plan' => (int)round($tFabSin),
        'plan_attainment' => $pa, 'semaforo' => _semaforo('plan_attainment', $pa),
        'filas' => $filas,
    ];
}

/** D/Q/R/OEE de uno o varios turnos/grupo exacto, y PNP en horas. */
function _resumenTurno(string $desde, string $hasta, array $turnos, array $codMaqs): array {
    if (empty($codMaqs)) return ['pnp' => 0.0, 'num_paros' => 0, 'd' => 0.0, 'q' => 0.0, 'r' => 0.0, 'oee' => 0.0, 'uds_ok' => 0];
    $ph = implode(',', array_fill(0, count($codMaqs), '?'));
    $phT = implode(',', array_fill(0, count($turnos), '?'));
    $rowCt = fetchAll('mapex', "
        SELECT SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.M_OK_TEO) AS MOKT,
               SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC, SUM(oee.Unidades_OK) AS uds_ok
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE oee.WorkGroup IN ($ph) AND oee.Cod_turno IN ($phT)
    ", array_merge([$desde, $hasta], $codMaqs, $turnos));
    $rowPp = fetchAll('mapex', "
        SELECT SUM(CASE WHEN cp.Id_TipoparoOEE = 1 THEN DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) ELSE 0 END) AS pnp_seg,
               COUNT(*) AS num_paros
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND mq.Cod_maquina IN ($ph) AND ct.Cod_turno IN ($phT)
          AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
    ", array_merge([$desde, $hasta], $codMaqs, $turnos));
    $M = (float)($rowCt[0]['M'] ?? 0); $MOKNOKT = (float)($rowCt[0]['MOKNOKT'] ?? 0);
    $MOKT = (float)($rowCt[0]['MOKT'] ?? 0); $PP = (float)($rowCt[0]['PP'] ?? 0); $PC = (float)($rowCt[0]['PC'] ?? 0);
    $udsOk = (int)($rowCt[0]['uds_ok'] ?? 0);
    $pnpSeg = (float)($rowPp[0]['pnp_seg'] ?? 0); $numParos = (int)($rowPp[0]['num_paros'] ?? 0);
    $MPNP = $M + $pnpSeg; $NPERF = $MOKNOKT + $PP;
    $d = $MPNP > 0 ? $M / $MPNP : 0.0; $q = $NPERF > 0 ? $MOKT / $NPERF : 0.0; $r = $M > 0 ? $NPERF / $M : 0.0;
    return ['pnp' => round($pnpSeg / 3600, 2), 'num_paros' => $numParos,
            'd' => round($d, 4), 'q' => round($q, 4), 'r' => round($r, 4), 'oee' => round($d * $q * $r, 4),
            'uds_ok' => $udsOk];
}

/**
 * Filas de la tabla de la vista Planta: grupos de TIPOS DE MÁQUINA de MAPEX
 * (cfg_maquina.Id_tipomaquina), decisión del usuario 2026-11-24:
 *  - Doblado: todos los tipos de doblado (3 varillas, 1 con soldadura MAG, 4 con soldadura resistencia).
 *  - Soldadura: todas las estaciones (5 MAG, 7 MAG + Resistencia, 8 Resistencia).
 *  - Termoconformado (10).
 *  - Troquelados: Montaje Automático (9) junto con Lectra/Sysco/Kiss, que solo están en
 *    Whales ('whales' = rótulo informativo; sus valores no entran en la fila).
 *  - Auxiliares (6).
 * 'pastilla' = grupo de la Reunión de turno que se abre al hacer clic. Un tipo nuevo que no
 * esté listado sale como fila propia al final.
 */
const MATRIZ_PLANTA_GRUPOS = [
    ['clave' => 'DOBLADO',         'etiqueta' => 'Doblado',         'tipos' => [3, 1, 4], 'pastilla' => 'DOBLADO_CNC'],
    ['clave' => 'SOLDADURA',       'etiqueta' => 'Soldadura',       'tipos' => [5, 7, 8], 'pastilla' => 'SOLDADURA'],
    ['clave' => 'TERMOCONFORMADO', 'etiqueta' => 'Termoconformado', 'tipos' => [10],      'pastilla' => 'TERMOCONFORMADO'],
    ['clave' => 'TROQUELADOS',     'etiqueta' => 'Troquelados',     'tipos' => [9],       'pastilla' => 'TROQUELADOS', 'whales' => 'Lectra · Sysco · Kiss'],
    ['clave' => 'AUXILIARES',      'etiqueta' => 'Auxiliares',      'tipos' => [6],       'pastilla' => 'AUXILIARES'],
];

/**
 * Semáforo de la tabla de la vista Planta (definido por el usuario 2026-11-24), en % con
 * 1 decimal (lo mismo que se ve en pantalla):
 *  - OEE: verde ≥ 80, amarillo 70–79,9, rojo < 70.
 *  - Plan Attainment: verde ≥ 90, amarillo 80–89,9, rojo < 80.
 *  - % Mano de obra (teóricas/reales; >100% = más rápido que el estándar): mismo criterio que PA.
 *  - PNP en % del tiempo de turno de las máquinas del tipo (menos es mejor): verde ≤ 5,
 *    amarillo 5–10, rojo > 10. Es la pérdida que deja la Disponibilidad en ≥95% / ≥90%,
 *    coherente con los umbrales de OEE.
 * 'mayor' => [verde desde, amarillo desde]; 'menor' => [verde hasta, amarillo hasta].
 */
const SEMAFORO_MATRIZ = [
    'plan_attainment' => ['mayor' => [90.0, 80.0]],
    'oee'             => ['mayor' => [80.0, 70.0]],
    'pct_mo'          => ['mayor' => [90.0, 80.0]],
    'pnp_pct'         => ['menor' => [5.0, 10.0]],
    // Pastillas del resumen (mode=resumen), mismo criterio (2026-11-24). D = M/(M+PNP) va
    // sobre tiempo en marcha (no de turno): ≥90 / 85, coherente con las franjas del PNP;
    // R como Plan Attainment; Q más exigente (scrap).
    'd'               => ['mayor' => [90.0, 85.0]],
    'r'               => ['mayor' => [90.0, 80.0]],
    'q'               => ['mayor' => [98.0, 95.0]],
];

/**
 * Plan Attainment (Σattain / Σplan) de las máquinas $codMaqs entre dos jornadas; null si no
 * hay plan. $todas = true → todas las máquinas del Plan Attainment (Total planta, igual
 * que la fila total de la matriz). El PA va por nombre de máquina (Desc_maquina); DOBL6 y
 * DOBL7 se agrupan en él como 'BT'.
 */
function _planAttainmentGrupo(string $desde, string $hasta, array $turnos, array $codMaqs, bool $todas): ?float {
    $nombres = null;
    if (!$todas) {
        if (empty($codMaqs)) return null;
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $nombres = [];
        foreach (fetchAll('mapex', "SELECT Desc_maquina FROM cfg_maquina WHERE Cod_maquina IN ($ph)", $codMaqs) as $r)
            $nombres[trim((string)$r['Desc_maquina'])] = true;
        if (array_intersect($codMaqs, ['DOBL6', 'DOBL7'])) $nombres['BT'] = true;
    }
    $plan = $att = 0.0;
    foreach (PlanAttainmentAgg::rangeByMaquina($desde, $hasta, $turnos) as $r) {
        if ($nombres !== null && !isset($nombres[(string)$r['maquina']])) continue;
        $plan += (float)$r['plan_total']; $att += (float)$r['attain'];
    }
    return $plan > 0 ? round($att / $plan, 4) : null;
}

/** Añade plan_attainment, pnp_pct y semaforo a un bloque del resumen (turno o media_7d). */
function _resumenConSemaforo(array $b, ?float $pa, int $nMaq, float $horasTurno): array {
    $b['plan_attainment'] = $pa;
    $b['pnp_pct'] = ($nMaq > 0 && $horasTurno > 0) ? round((float)$b['pnp'] / ($nMaq * $horasTurno), 4) : null;
    $b['semaforo'] = [];
    foreach (['plan_attainment', 'oee', 'd', 'r', 'q', 'pnp_pct'] as $k) $b['semaforo'][$k] = _semaforo($k, $b[$k] ?? null);
    return $b;
}

/** 'verde' | 'amarillo' | 'rojo' | null para un ratio (0..1) según SEMAFORO_MATRIZ[$clave]. */
function _semaforo(string $clave, $ratio): ?string {
    if ($ratio === null) return null;
    $v = round((float)$ratio * 100, 1);
    $u = SEMAFORO_MATRIZ[$clave];
    if (isset($u['mayor'])) return $v >= $u['mayor'][0] ? 'verde' : ($v >= $u['mayor'][1] ? 'amarillo' : 'rojo');
    return $v <= $u['menor'][0] ? 'verde' : ($v <= $u['menor'][1] ? 'amarillo' : 'rojo');
}

/** Horas de reloj de los turnos pedidos (N 7,5 h; M y T 8,25 h) según TURNOS_HORARIO. */
function _horasTurnos(array $turnos): float {
    $h = 0.0;
    foreach ($turnos as $c) {
        $t = TURNOS_HORARIO[$c] ?? null;
        if (!$t) continue;
        [$hi, $mi] = array_map('intval', explode(':', $t['ini']));
        [$hf, $mf] = array_map('intval', explode(':', $t['fin']));
        $min = ($hf * 60 + $mf) - ($hi * 60 + $mi);
        if ($min <= 0) $min += 24 * 60;
        $h += $min / 60;
    }
    return $h;
}

/** Añade 'pnp_pct' (PNP / (máquinas × horas de turno)) y 'semaforo' a una fila de la matriz. */
function _conSemaforo(array $f, int $nMaq, float $horasTurno): array {
    $f['pnp_pct'] = ($f['pnp'] !== null && $nMaq > 0 && $horasTurno > 0)
        ? round($f['pnp'] / ($nMaq * $horasTurno), 4) : null;
    $f['semaforo'] = [];
    foreach (array_keys(SEMAFORO_MATRIZ) as $k) $f['semaforo'][$k] = _semaforo($k, $f[$k] ?? null);
    return $f;
}

/**
 * Tabla de la vista Planta: por tipo de máquina MAPEX y Total planta →
 *  - plan_attainment: PlanAttainmentAgg::rangeByMaquina (plan del Excel de planificación vs
 *    producido MAPEX), Σattain / Σplan de las máquinas del tipo.
 *  - oee / pnp: mismas fórmulas que _resumenTurno (F_his_ct + his_prod_paro, PNP sin CERRADA).
 *  - pct_mo: horas teóricas / horas reales de operario. Reales = Σ Seg_oper (MAPEX, incluye
 *    el tiempo de operario en paros). Teóricas = Σ Unidades_Total ÷ UnidadesHora ×
 *    %DedicacionOperario/100 de la ruta Sage (Logicclass Oper_Formula, operación PRD%,
 *    centro = Cod_maquina, artículo = Cod_producto; si hay varias PRD se toma la de mayor
 *    UnidadesHora). Las filas de producto SIN estándar (o con dedicación 0) se excluyen de
 *    numerador y denominador para no hundir el %, y se informa la cobertura en unidades.
 * Cada fila lleva 'pastilla': el grupo de la Reunión de turno que abre al hacer clic.
 */
function _matrizPlanta(string $desde, string $hasta, array $turnos): array {
    $maqs = fetchAll('mapex', "
        SELECT m.Cod_maquina, m.Desc_maquina, m.Activo, m.Id_tipomaquina, t.Desc_tipomaquina
        FROM cfg_maquina m LEFT JOIN cfg_tipomaquina t ON t.Id_tipomaquina = m.Id_tipomaquina");
    $codsTipo = [];     // tipo → [cod => true] (solo máquinas activas, igual que el resto de la pestaña)
    $nombreTipo = [];   // tipo → descripción
    $pastillasTipo = []; // tipo → [grupo de la Reunión de turno => true]
    $tipoPorDesc = [];  // Desc_maquina → tipo (para casar el Plan Attainment, que va por nombre)
    $todasActivas = [];
    $tipoDe = []; // cod → Id_tipomaquina (también respaldo del estándar de M.O. en máquinas gemelas)
    foreach ($maqs as $m) {
        $cod = (string)$m['Cod_maquina']; $desc = trim((string)($m['Desc_maquina'] ?? ''));
        if ($m['Id_tipomaquina'] === null) continue;
        $tp = (int)$m['Id_tipomaquina'];
        $tipoDe[$cod] = $tp;
        if ($desc !== '') $tipoPorDesc[$desc] = $tp;
        if ((int)$m['Activo'] !== 1) continue;
        if (_maquinaExcluidaReunion($desc)) continue; // excluida temporalmente (REUNION_EXCLUIR_MAQUINAS_DESC)
        $todasActivas[$cod] = true;
        $codsTipo[$tp][$cod] = true;
        $nombreTipo[$tp] = trim((string)($m['Desc_tipomaquina'] ?? '')) ?: "Tipo $tp";
        $g = PlanAttainmentAgg::maquinaEnGrupoReunion($cod)
            ?? ((PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null) === 'TROQUELADOS' ? 'TROQUELADOS'
            : (strpos($cod, 'AUX') === 0 ? 'AUXILIARES' : null));
        if ($g !== null) $pastillasTipo[$tp][$g] = true;
    }
    // PlanAttainmentAgg agrupa DOBL6 (BT 3.4 IZQDA) y DOBL7 (BT 3.4 DCHA) bajo el nombre
    // 'BT', que no existe en cfg_maquina: se asigna al tipo de DOBL6.
    if (isset($tipoDe['DOBL6'])) $tipoPorDesc['BT'] = $tipoDe['DOBL6'];
    $phT = implode(',', array_fill(0, count($turnos), '?'));

    // F_his_ct por máquina y producto (una sola llamada).
    $rowsCt = fetchAll('mapex', "
        SELECT oee.WorkGroup AS cod, LTRIM(RTRIM(oee.Cod_producto)) AS prod,
               SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.M_OK_TEO) AS MOKT,
               SUM(oee.PPERF) AS PP, SUM(oee.Seg_oper) AS seg_oper, SUM(oee.Unidades_Total) AS uds
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE oee.Cod_turno IN ($phT)
        GROUP BY oee.WorkGroup, LTRIM(RTRIM(oee.Cod_producto))
    ", array_merge([$desde, $hasta], $turnos));

    // PNP por máquina (sin CERRADA), mismo criterio que _resumenTurno.
    $pnpMaq = [];
    foreach (fetchAll('mapex', "
        SELECT mq.Cod_maquina AS cod, SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS pnp_seg
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND ct.Cod_turno IN ($phT)
          AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
        GROUP BY mq.Cod_maquina
    ", array_merge([$desde, $hasta], $turnos)) as $r) $pnpMaq[(string)$r['cod']] = (float)$r['pnp_seg'];

    // Estándar de mano de obra (Sage/Logicclass). Tolerante a fallo: sin Logicclass, pct_mo = null.
    $std = []; $stdOk = false;
    $arts = array_values(array_unique(array_filter(array_map(fn($r) => (string)$r['prod'], $rowsCt),
        fn($a) => $a !== '' && $a !== '--')));
    if (DB_LOGIC_HOST !== '' && !empty($arts)) {
        try {
            foreach (array_chunk($arts, 500) as $chunk) {
                $phA = implode(',', array_fill(0, count($chunk), '?'));
                foreach (fetchAll('logicclass', "
                    SELECT ct, art, uh, ded FROM (
                        SELECT LTRIM(RTRIM(CentroTrabajo)) AS ct, LTRIM(RTRIM(CodigoArticulo)) AS art,
                               CAST(UnidadesHora AS DECIMAL(18,4)) AS uh,
                               CAST([%DedicacionOperario] AS DECIMAL(9,4)) AS ded,
                               ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM(CentroTrabajo)), LTRIM(RTRIM(CodigoArticulo))
                                                  ORDER BY UnidadesHora DESC) AS rn
                        FROM Oper_Formula
                        WHERE CodigoEmpresa = 1 AND Operacion LIKE 'PRD%' AND CentroTrabajo <> ' '
                          AND UnidadesHora > 0 AND LTRIM(RTRIM(CodigoArticulo)) IN ($phA)
                    ) t WHERE rn = 1
                ", $chunk) as $r) $std[$r['ct'] . '|' . $r['art']] = ['uh' => (float)$r['uh'], 'ded' => (float)$r['ded']];
            }
            $stdOk = true;
        } catch (\Throwable $e) { /* Logicclass no disponible */ }
    }

    // Respaldo por tipo de máquina (mismo criterio que oee_unificado_art_analisis.php):
    // máquinas gemelas donde Logicclass solo define el estándar en una de ellas.
    $stdTipo = [];
    foreach ($std as $k => $v) {
        [$ct, $art] = explode('|', $k, 2);
        $tp = $tipoDe[$ct] ?? null;
        if ($tp === null) continue;
        if (!isset($stdTipo["$tp|$art"]) || $v['uh'] > $stdTipo["$tp|$art"]['uh']) $stdTipo["$tp|$art"] = $v;
    }

    // Acumulados por máquina.
    $acc = []; // cod → [M, MOKNOKT, MOKT, PP, seg_oper_mo, h_teo, uds, uds_std]
    foreach ($rowsCt as $r) {
        $cod = (string)$r['cod']; $prod = (string)$r['prod'];
        $a = $acc[$cod] ?? ['M' => 0.0, 'MOKNOKT' => 0.0, 'MOKT' => 0.0, 'PP' => 0.0, 'seg_mo' => 0.0, 'h_teo' => 0.0, 'uds' => 0.0, 'uds_std' => 0.0];
        $a['M'] += (float)$r['M']; $a['MOKNOKT'] += (float)$r['MOKNOKT'];
        $a['MOKT'] += (float)$r['MOKT']; $a['PP'] += (float)$r['PP'];
        $uds = (float)$r['uds']; $seg = (float)$r['seg_oper'];
        $a['uds'] += $uds;
        $sd = $std["$cod|$prod"] ?? (isset($tipoDe[$cod]) ? ($stdTipo[$tipoDe[$cod] . "|$prod"] ?? null) : null);
        if ($prod === '' || $prod === '--' || $uds <= 0) {
            $a['seg_mo'] += $seg; // operario en paro/sin producto: cuenta como hora real
        } elseif ($sd !== null && $sd['uh'] > 0 && $sd['ded'] > 0) {
            $a['seg_mo'] += $seg;
            $a['h_teo'] += $uds / $sd['uh'] * $sd['ded'] / 100;
            $a['uds_std'] += $uds;
        } // producto sin estándar: fuera de numerador y denominador
        $acc[$cod] = $a;
    }

    // Plan Attainment por máquina (por nombre).
    $paMaq = [];
    foreach (PlanAttainmentAgg::rangeByMaquina($desde, $hasta, $turnos) as $r) {
        $paMaq[(string)$r['maquina']] = ['plan' => (float)$r['plan_total'], 'attain' => (float)$r['attain']];
    }

    $calc = function (array $cods, ?array $tipos) use ($acc, $pnpMaq, $paMaq, $tipoPorDesc, $stdOk): array {
        $M = $MOKNOKT = $MOKT = $PP = $pnp = $segMo = $hTeo = $uds = $udsStd = 0.0;
        foreach ($cods as $cod) {
            $a = $acc[$cod] ?? null;
            if ($a) { $M += $a['M']; $MOKNOKT += $a['MOKNOKT']; $MOKT += $a['MOKT']; $PP += $a['PP'];
                      $segMo += $a['seg_mo']; $hTeo += $a['h_teo']; $uds += $a['uds']; $udsStd += $a['uds_std']; }
            $pnp += $pnpMaq[$cod] ?? 0.0;
        }
        $plan = $att = 0.0;
        foreach ($paMaq as $desc => $v) {
            if ($tipos !== null && !in_array($tipoPorDesc[$desc] ?? null, $tipos, true)) continue;
            $plan += $v['plan']; $att += $v['attain'];
        }
        $MPNP = $M + $pnp; $NPERF = $MOKNOKT + $PP;
        $d = $MPNP > 0 ? $M / $MPNP : 0.0; $q = $NPERF > 0 ? $MOKT / $NPERF : 0.0; $r = $M > 0 ? $NPERF / $M : 0.0;
        return [
            'plan_attainment' => $plan > 0 ? round($att / $plan, 4) : null,
            'plan' => round($plan), 'attain' => round($att),
            'oee' => $MPNP > 0 ? round($d * $q * $r, 4) : null,
            'pct_mo' => ($stdOk && $segMo > 0 && $hTeo > 0) ? round($hTeo / ($segMo / 3600), 4) : null,
            'horas_mo_real' => round($segMo / 3600, 2), 'horas_mo_teo' => round($hTeo, 2),
            'cobertura_mo' => $uds > 0 ? round($udsStd / $uds, 4) : null,
            'pnp' => round($pnp / 3600, 2),
        ];
    };

    $grupos = MATRIZ_PLANTA_GRUPOS;
    $listados = array_merge(...array_column($grupos, 'tipos'));
    foreach (array_keys($codsTipo) as $tp) {
        if (in_array($tp, $listados, true)) continue;
        $ps = array_keys($pastillasTipo[$tp] ?? []);
        $grupos[] = ['clave' => "TIPO_$tp", 'etiqueta' => $nombreTipo[$tp], 'tipos' => [$tp], 'pastilla' => count($ps) === 1 ? $ps[0] : null];
    }
    // Tiempo de referencia del % PNP: horas de los turnos × jornadas del periodo.
    $dias = count(_diasRango($desde, $hasta));
    $horasTurno = _horasTurnos($turnos);
    $horasPeriodo = $horasTurno * $dias;
    $filas = [];
    foreach ($grupos as $g) {
        $cods = [];
        foreach ($g['tipos'] as $tp) $cods = array_merge($cods, array_keys($codsTipo[$tp] ?? []));
        if (empty($cods) && empty($g['whales'])) continue;
        $tiposNombres = array_values(array_filter(array_map(fn($tp) => $nombreTipo[$tp] ?? null, $g['tipos'])));
        $filas[] = _conSemaforo(['grupo' => $g['clave'], 'etiqueta' => $g['etiqueta'], 'pastilla' => $g['pastilla'],
                    'maquinas' => count($cods), 'tipos' => $tiposNombres, 'whales' => $g['whales'] ?? null]
                    + $calc($cods, $g['tipos']), count($cods), $horasPeriodo);
    }
    $total = _conSemaforo(['grupo' => 'TOTAL', 'etiqueta' => 'Total planta', 'maquinas_total' => count($todasActivas)]
        + $calc(array_keys($todasActivas), null), count($todasActivas), $horasPeriodo);
    return ['filas' => $filas, 'total' => $total, 'mo_disponible' => $stdOk, 'horas_turno' => round($horasTurno, 2),
            'dias' => $dias, 'semaforo_umbrales' => SEMAFORO_MATRIZ, 'excluidas' => _maquinasExcluidasReunion()];
}

try {
    $mode = (string) getParam('mode', 'resumen');
    // Periodo de jornadas: fecha_desde/fecha_hasta (filtros rápidos y rango de la pestaña,
    // 2026-11-30). 'fecha' (una sola jornada) se mantiene como alias de compatibilidad.
    $fecha = (string) getParam('fecha', date('Y-m-d'));
    $desde = (string) getParam('fecha_desde', $fecha);
    $hasta = (string) getParam('fecha_hasta', $desde);
    // 'turnos' acepta una lista CSV (M,T,N) para analizar varios turnos conjuntamente —
    // mismo convenio que el filtro principal de la pantalla (parámetro `turnos`). Se
    // mantiene 'turno' (singular) como alias de compatibilidad con un único valor.
    $turnosParam = (string) getParam('turnos', (string) getParam('turno', 'M'));
    $turnos = array_values(array_unique(array_filter(
        array_map(fn($t) => strtoupper(trim($t)), explode(',', $turnosParam)),
        fn($t) => in_array($t, ['M', 'T', 'N'], true)
    )));
    $grupo = strtoupper((string) getParam('grupo', 'PLANTA'));

    $fechaOk = fn($f) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f, $mm) && checkdate((int)$mm[2], (int)$mm[3], (int)$mm[1]);
    if (!$fechaOk($desde) || !$fechaOk($hasta)) jsonError('fecha inválida');
    if ($desde > $hasta) jsonError('fecha_desde posterior a fecha_hasta');
    $dias = count(_diasRango($desde, $hasta));
    if ($dias > RANGO_MAX_DIAS) jsonError('periodo demasiado largo (máximo ' . RANGO_MAX_DIAS . ' jornadas)');
    if (empty($turnos)) jsonError('turno inválido');
    if (!in_array($grupo, GRUPOS_TURNO_VALIDOS, true)) jsonError('grupo inválido');

    if ($mode === 'whales') {
        if (!isset(WHALES_FUENTES_GRUPO[$grupo])) jsonOk(['fuentes' => [], 'total' => null]);
        jsonOk(_whalesGrupo($grupo, $desde, $hasta, $turnos));
    }

    if ($mode === 'matriz_planta') {
        jsonOk(_matrizPlanta($desde, $hasta, $turnos));
    }

    $codMaqs = _codMaquinasDeGrupoTurno($grupo);

    if ($mode === 'resumen') {
        $turnoRes = _resumenTurno($desde, $hasta, $turnos, $codMaqs);
        // Comparativa (_periodoComparativo): 1 jornada → 7 días que acaban en ella; periodo →
        // mes previo o mismo tramo semanas atrás. PNP = suma de la comparativa escalada a la duración del periodo
        // (1 jornada: media diaria de 7 días, como antes); D/Q/R/OEE como cociente de las
        // sumas (media ponderada), no media de cocientes. La clave sigue siendo 'media_7d'.
        $cmp = _periodoComparativo($desde, $hasta);
        $fecha7dDesde = $cmp['desde']; $fecha7dHasta = $cmp['hasta'];
        if (empty($codMaqs)) {
            $media7d = ['pnp' => 0.0, 'd' => 0.0, 'q' => 0.0, 'r' => 0.0, 'oee' => 0.0];
        } else {
            $ph = implode(',', array_fill(0, count($codMaqs), '?'));
            $phT = implode(',', array_fill(0, count($turnos), '?'));
            $rowCt7 = fetchAll('mapex', "
                SELECT SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.M_OK_TEO) AS MOKT,
                       SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC
                FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
                WHERE oee.WorkGroup IN ($ph) AND oee.Cod_turno IN ($phT)
            ", array_merge([$fecha7dDesde, $fecha7dHasta], $codMaqs, $turnos));
            $rowPp7 = fetchAll('mapex', "
                SELECT SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS pnp_seg
                FROM his_prod_paro hpp
                INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
                INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
                INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
                INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
                WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND mq.Cod_maquina IN ($ph) AND ct.Cod_turno IN ($phT)
                  AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
            ", array_merge([$fecha7dDesde, $fecha7dHasta], $codMaqs, $turnos));
            $M7 = (float)($rowCt7[0]['M'] ?? 0); $MOKNOKT7 = (float)($rowCt7[0]['MOKNOKT'] ?? 0);
            $MOKT7 = (float)($rowCt7[0]['MOKT'] ?? 0); $PP7 = (float)($rowCt7[0]['PP'] ?? 0);
            $pnp7 = (float)($rowPp7[0]['pnp_seg'] ?? 0);
            $MPNP7 = $M7 + $pnp7; $NPERF7 = $MOKNOKT7 + $PP7;
            $d7 = $MPNP7 > 0 ? $M7 / $MPNP7 : 0.0; $q7 = $NPERF7 > 0 ? $MOKT7 / $NPERF7 : 0.0;
            $r7 = $M7 > 0 ? $NPERF7 / $M7 : 0.0;
            $media7d = ['pnp' => round($pnp7 / 3600 / $cmp['dias'] * $dias, 2), 'd' => round($d7, 4), 'q' => round($q7, 4),
                        'r' => round($r7, 4), 'oee' => round($d7 * $q7 * $r7, 4)];
        }
        // Plan Attainment del grupo y semáforo (SEMAFORO_MATRIZ). PNP en % del tiempo de turno
        // de las máquinas del grupo; la media de 7 días ya es PNP diario medio.
        // PNP en % de horas de turno × jornadas del periodo (la comparativa ya está escalada).
        $horasTurno = _horasTurnos($turnos);
        $horasPeriodo = $horasTurno * $dias;
        $nMaq = count($codMaqs);
        $todas = $grupo === 'PLANTA';
        $pa = $pa7 = null;
        try {
            $pa = _planAttainmentGrupo($desde, $hasta, $turnos, $codMaqs, $todas);
            $pa7 = _planAttainmentGrupo($fecha7dDesde, $fecha7dHasta, $turnos, $codMaqs, $todas);
        } catch (\Throwable $e) { /* Plan Attainment no disponible: las pastillas muestran — */ }
        jsonOk(['turno' => _resumenConSemaforo($turnoRes, $pa, $nMaq, $horasPeriodo),
                'media_7d' => _resumenConSemaforo($media7d, $pa7, $nMaq, $horasPeriodo),
                'comparativa' => $cmp, 'fecha_desde' => $desde, 'fecha_hasta' => $hasta, 'dias' => $dias,
                'maquinas' => $nMaq, 'horas_turno' => round($horasTurno, 2)]);
    }

    if ($mode === 'top_pnp_causas') {
        if (empty($codMaqs)) jsonOk(['maquinas' => []]);
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $phT = implode(',', array_fill(0, count($turnos), '?'));
        $rowsPnp = fetchAll('mapex', "
            SELECT mq.Cod_maquina AS cod_maquina, mq.Desc_maquina AS maquina,
                   SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS pnp_seg
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
            WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND mq.Cod_maquina IN ($ph) AND ct.Cod_turno IN ($phT)
              AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
            GROUP BY mq.Cod_maquina, mq.Desc_maquina
            HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
            ORDER BY pnp_seg DESC
        ", array_merge([$desde, $hasta], $codMaqs, $turnos));
        $top5 = array_slice($rowsPnp, 0, 5);
        $maquinas = [];
        foreach ($top5 as $m) {
            $rowsCausas = fetchAll('mapex', "
                SELECT TOP 3 cp.Desc_paro AS motivo, SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS seg
                FROM his_prod_paro hpp
                INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
                INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
                INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
                INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
                WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND mq.Cod_maquina = ? AND ct.Cod_turno IN ($phT)
                  AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
                GROUP BY cp.Desc_paro
                ORDER BY seg DESC
            ", array_merge([$desde, $hasta, $m['cod_maquina']], $turnos));
            $maquinas[] = [
                'cod_maquina' => $m['cod_maquina'], 'maquina' => $m['maquina'] ?: $m['cod_maquina'],
                'pnp' => round(((float)$m['pnp_seg']) / 3600, 2),
                'causas' => array_map(fn($c) => ['motivo' => $c['motivo'], 'horas' => round(((float)$c['seg']) / 3600, 2)], $rowsCausas),
            ];
        }
        jsonOk(['maquinas' => $maquinas]);
    }

    if ($mode === 'top_rendimiento_causas') {
        if (empty($codMaqs)) jsonOk(['maquinas' => []]);
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $phT = implode(',', array_fill(0, count($turnos), '?'));
        $rowsR = fetchAll('mapex', "
            SELECT oee.WorkGroup AS cod_maquina, mq.Desc_maquina AS maquina,
                   SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.PPERF) AS PP
            FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
            LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
            WHERE oee.WorkGroup IN ($ph) AND oee.Cod_turno IN ($phT)
            GROUP BY oee.WorkGroup, mq.Desc_maquina
            HAVING SUM(oee.M) > 0
        ", array_merge([$desde, $hasta], $codMaqs, $turnos));
        foreach ($rowsR as &$r) {
            $M = (float)$r['M']; $NPERF = (float)$r['MOKNOKT'] + (float)$r['PP'];
            $r['_r'] = $M > 0 ? $NPERF / $M : 1.0; // sin producción = no "lenta", se excluye del ranking
        }
        usort($rowsR, fn($a, $b) => $a['_r'] <=> $b['_r']);
        $top5 = array_slice(array_filter($rowsR, fn($r) => $r['_r'] < 1.0), 0, 5);

        $maquinas = [];
        foreach ($top5 as $m) {
            $rowsProd = fetchAll('mapex', "
                SELECT LTRIM(RTRIM(oee.Cod_producto)) AS cod_producto, MAX(oee.Desc_producto) AS desc_producto,
                       SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.PPERF) AS PP,
                       SUM(oee.Unidades_Total) AS uds_total
                FROM F_his_ct('WORKCENTER','DAY','TURNOS, WO, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
                WHERE oee.WorkGroup = ? AND oee.Cod_turno IN ($phT)
                GROUP BY LTRIM(RTRIM(oee.Cod_producto))
                HAVING SUM(oee.M) > 0
            ", array_merge([$desde, $hasta, $m['cod_maquina']], $turnos));
            $peor = null; $peorBrecha = -1;
            foreach ($rowsProd as $p) {
                $Mp = (float)$p['M'];
                $NPERFp = (float)$p['MOKNOKT'] + (float)$p['PP']; // segundos, igual que M
                $Rp = $Mp > 0 ? $NPERFp / $Mp : 0.0; // rendimiento de ESTE producto en esta máquina/turno
                $udsHoraReal = $Mp > 0 ? (float)$p['uds_total'] / ($Mp / 3600) : 0.0;
                $udsHoraTeo = $Rp > 0 ? $udsHoraReal / $Rp : 0.0; // a ritmo teórico: uds/h real ÷ rendimiento
                $brecha = $udsHoraTeo - $udsHoraReal;
                if ($brecha > $peorBrecha) {
                    $peorBrecha = $brecha;
                    $peor = ['cod_producto' => $p['cod_producto'], 'desc_producto' => $p['desc_producto'] ?: '',
                             'uds_hora_real' => round($udsHoraReal, 1), 'uds_hora_teo' => round($udsHoraTeo, 1),
                             'brecha' => round($brecha, 1)];
                }
            }
            $maquinas[] = ['cod_maquina' => $m['cod_maquina'], 'maquina' => $m['maquina'] ?: $m['cod_maquina'],
                            'r' => round($m['_r'], 4), 'producto_causante' => $peor];
        }

        // Código SAGE (ReferenciaEdi_) del producto causante de cada máquina, igual patrón
        // que api/oee_unificado_informe_turno.php: se muestra en vez del código/descripción
        // de MAPEX, con fallback silencioso si SAGE no está disponible o no tiene esa
        // referencia (el frontend hace su propio fallback a desc_producto/cod_producto).
        $codsProd = array_values(array_unique(array_filter(
            array_map(fn($mm) => (string)($mm['producto_causante']['cod_producto'] ?? ''), $maquinas),
            fn($c) => $c !== ''
        )));
        if (!empty($codsProd)) {
            try {
                $phS = implode(',', array_fill(0, count($codsProd), '?'));
                $sageNom = [];
                foreach (fetchAll('sage',
                    "SELECT LTRIM(RTRIM(CodigoArticulo)) AS c, ReferenciaEdi_ AS edi
                     FROM Articulos WHERE LTRIM(RTRIM(CodigoArticulo)) IN ($phS)", $codsProd) as $a) {
                    $sageNom[(string)$a['c']] = trim((string)$a['edi']);
                }
                foreach ($maquinas as &$mm) {
                    if ($mm['producto_causante'] === null) continue;
                    $cod = (string)$mm['producto_causante']['cod_producto'];
                    $mm['producto_causante']['cod_sage'] = $sageNom[$cod] ?? '';
                }
                unset($mm);
            } catch (\Throwable $e) { /* SAGE no disponible */ }
        }

        jsonOk(['maquinas' => $maquinas]);
    }

    jsonError("mode no soportado: '$mode'", 400);
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
