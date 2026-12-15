<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/PlanExcelReader.php';
require_once __DIR__ . '/../lib/PlanAttainmentNL.php';
require_once __DIR__ . '/../lib/OeeNL.php';
require_once __DIR__ . '/../lib/Db.php';
require_once __DIR__ . '/../lib/ControlCosteMod.php';

// MAPEX y Whales guardan hora de pared de Madrid; el PHP del servidor corre en UTC, así que 'ahora',
// la jornada por defecto y las franjas futuras del Gantt iban 1 h (2 h en verano) atrasadas (2026-12-03).
date_default_timezone_set('Europe/Madrid');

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
 * Attainment, OEE, % coste MOD y PNP del turno/jornada.
 * Whales es SOLO LECTURA y se consulta al abrir la pastilla (decisión del usuario 2026-11-24)
 * y, desde 2026-12-03, al cargar la vista Planta para el Plan Attainment de las estaciones
 * manuales (petición de ingeniería), con caché por turno cerrado en cache/whales_pa.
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
/** Puestos de Auxiliares en la hoja PLANIFICACIÓN (col A), en orden; TRASVASE = ficheros anteriores al 24.11. */
const AUX_BLOQUES_EXCEL = ['AUX1', 'AUX2', 'AUX3', 'AUX4', 'AUX5', 'AUX6', 'TRASVASE'];
/** Bloque pseudo donde va lo fabricado por Auxiliares que ningún puesto planifica. */
const BLOQUE_FUERA_PLAN = 'FUERA DE PLAN';
const WHALES_GRUPO_ETIQUETA = ['TROQUELADOS' => 'Troquelados', 'AUXILIARES' => 'Auxiliares'];
const WHALES_FUENTES_GRUPO = [
    'TROQUELADOS' => [
        ['clave' => 'LECTRA',      'etiqueta' => 'Lectra',       'ubicacion' => 'LECTRA',      'celulas' => ['CORT001'], 'bloque' => 'LECTRA'],
        ['clave' => 'SYSCO',       'etiqueta' => 'Sysco',        'ubicacion' => 'TROQUELADOS', 'celulas' => ['TROQ2'], 'refs' => 'SYSCO', 'bloque' => 'SYSCO'],
        ['clave' => 'KISS',        'etiqueta' => 'Kiss',         'ubicacion' => 'TROQUELADOS', 'celulas' => ['TROQ1'], 'refs' => 'KISS', 'bloque' => 'KISS'],
        ['clave' => 'TROQ_RESTO',  'etiqueta' => 'Troquelados sin asignar', 'ubicacion' => 'TROQUELADOS', 'celulas' => [], 'refs' => '*RESTO'],
    ],
    // Auxiliares: U05 con ubicacionOrigen COMPRAVENTA o MONTAJEEPDM (definido por el usuario
    // 2026-11-24; sustituye a AUX-0N, que solo tenía salidas S15 y ningún U05). El plan sale de los
    // puestos AUX1..AUX6 del Excel (usuario 2026-12-03; desde el fichero del 24.11 el bloque TRASVASE
    // está vacío y se planifica en AUX1-AUX3); TRASVASE queda para los ficheros anteriores. Whales no
    // distingue el puesto: lo fabricado de una referencia va al puesto que la planifica.
    // ¡OJO! 'AUX2' del Excel (puesto manual) NO es el Cod_maquina AUX2 de MAPEX (MONTAJE AUTOMATICO,
    // tipo 9): no añadir AUXn a MAP_EXCEL_TO_DESC ni a 'celulas', ni cruzar el plan por Cod_maquina.
    'AUXILIARES' => [
        ['clave' => 'COMPRAVENTA', 'etiqueta' => 'Compraventa',  'ubicacion' => 'COMPRAVENTA', 'celulas' => ['AUX000'], 'bloques' => AUX_BLOQUES_EXCEL, 'bloque_txt' => 'AUX1–AUX3'],
        ['clave' => 'MONTAJEEPDM', 'etiqueta' => 'Montaje EPDM', 'ubicacion' => 'MONTAJEEPDM', 'celulas' => ['AUX000'], 'bloques' => AUX_BLOQUES_EXCEL, 'bloque_txt' => 'AUX1–AUX3'],
    ],
];

/** Bloques del Excel de cada fuente Whales: 'bloques' (lista, en orden de llenado) o 'bloque'. */
function _bloquesFuente(array $f): array {
    return $f['bloques'] ?? (empty($f['bloque']) ? [] : [$f['bloque']]);
}
/**
 * Turno sin plan según la regla del siguiente día con planificación (sábado o domingo sin Excel propio,
 * festivo), frente a 'falta el Excel': true si archivoPlan no da fichero pero existe el que tocaría por fecha.
 */
function _turnoSinPlanificacion(string $fecha, string $c): bool {
    return PlanAttainmentAgg::archivoPlan($fecha, $c)[0] === null
        && PlanExcelReader::ensureLocalCopy(PlanExcelReader::excelDateForShift($fecha, $c)) !== null;
}

/** Rótulo de un bloque del Excel en el Gantt / tooltips. */
function _etiquetaBloque(string $b): string {
    if (preg_match('/^AUX(\d+)$/', $b, $m)) return 'Auxiliar ' . $m[1];
    return $b === 'TRASVASE' ? 'Trasvase (Excel antiguo)' : $b;
}
/**
 * Reparte $o uds OK de la referencia $ref entre los bloques candidatos $cands (en orden) que la
 * planifican: llena cada uno hasta su plan y el sobrante va al último que la planifica. Si ninguno
 * la planifica va a $defecto (o se descarta si es null). $plan/$ok: ["bloque|REF" => ud].
 */
function _repartirOk(array $cands, array $plan, array &$ok, string $ref, float $o, ?string $defecto): void {
    $conPlan = array_values(array_filter($cands, fn($b) => isset($plan["$b|$ref"])));
    if (!$conPlan) {
        if ($defecto !== null) $ok["$defecto|$ref"] = ($ok["$defecto|$ref"] ?? 0.0) + $o;
        return;
    }
    $n = count($conPlan);
    foreach ($conPlan as $i => $b) {
        $hueco = max(0.0, $plan["$b|$ref"] - ($ok["$b|$ref"] ?? 0.0));
        $t = $i === $n - 1 ? $o : min($o, $hueco);
        if ($t > 0) $ok["$b|$ref"] = ($ok["$b|$ref"] ?? 0.0) + $t;
        $o -= $t;
        if ($o <= 0) break;
    }
}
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
    $fabFR = [];  // clave de fuente → REFERENCIA → piezas U05 en los turnos pedidos
    foreach ($rowsFab as $r) {
        $k = _whalesFuenteDe($fuentes, (string)$r['ubicacion'], (string)$r['referencia']);
        if ($k === null) continue;
        $refU = mb_strtoupper(trim((string)$r['referencia']), 'UTF-8');
        if ($refU !== '' && (float)$r['dia'] != 0) $fabFR[$k][$refU] = ($fabFR[$k][$refU] ?? 0.0) + (float)$r['dia'];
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
        'maquinas' => _whalesMaquinas($fuentes, $desde, $hasta, $turnos, $fabFR, $recFR),
    ];
}

/**
 * Tabla "por máquina y referencia" de la pastilla (decisión del usuario 2026-11-25):
 *  - Fabricado NOK = C11 (material NOK en calidad) de bultos de esa máquina, por la fecha del C11.
 *  - Fabricado OK  = U05 − NOK de la referencia (mín. 0): el U05 lleva al almacén todo lo
 *    fabricado y el C11 aparta después lo rechazado.
 *  - Previsto = Excel de planificación diaria, hoja PLANIFICACIÓN, bloque(s) de la máquina
 *    ('bloque'/'bloques' de WHALES_FUENTES_GRUPO) según el GANT del turno, con el mismo convenio
 *    de fichero que el Plan Attainment. Si varias máquinas comparten bloques (Auxiliares: Compraventa
 *    y Montaje EPDM con los puestos AUX1..AUX6), cada referencia planificada va a la máquina que la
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
    $bloques = array_values(array_unique(array_merge([], ...array_map('_bloquesFuente', $fuentes))));
    $memoFich = [];
    foreach (_diasRango($desde, $hasta) as $fecha) foreach ($turnos as $c) {
        $pt = _whalesPlanTurno($fecha, $c, $bloques, $memoFich);
        if ($pt === null) { // sin Excel, o jornada sin planificación (no es un fichero que falte)
            if (!_turnoSinPlanificacion($fecha, $c)) $faltan[PlanExcelReader::excelDateForShift($fecha, $c)] = true;
            continue;
        }
        $ficheros[$pt['fichero']] = true;
        foreach ($pt['reparto'] as $b => $modo) $reparto[$b][$modo] = true;
        foreach ($pt['plan'] as $b => $refs) foreach ($refs as $ref => $ud)
            $planBloque[$b][(string)$ref] = ($planBloque[$b][(string)$ref] ?? 0.0) + $ud;
    }
    // Reparto del plan entre las máquinas que comparten bloques (mismo juego de bloques del Excel).
    $planFR = [];
    $porBloque = [];
    foreach ($fuentes as $f) if (_bloquesFuente($f)) $porBloque[implode(',', _bloquesFuente($f))][] = $f;
    foreach ($porBloque as $bs => $fs) {
        $refs = [];
        foreach (explode(',', $bs) as $b) foreach ($planBloque[$b] ?? [] as $ref => $v) $refs[(string)$ref] = ($refs[(string)$ref] ?? 0.0) + $v;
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
        // % cumplimiento (ingeniería 2026-12-03) = uds fabricadas OK ÷ planificadas: por referencia
        // min(OK, previsto) (lo fabricado de más cuenta como el 100 %, lo no planificado no suma), por
        // referencia exacta (_attainEstricto). En un periodo de varios turnos se calcula sobre
        // los totales del periodo; la matriz de Planta lo hace turno a turno (_whalesPlanAttainment).
        $kPlan = $kOk = [];
        foreach ($refs as $ref) {
            $ref = (string)$ref;
            if (($planFR[$k][$ref] ?? 0) > 0) $kPlan["X|$ref"] = $planFR[$k][$ref];
            $o = max(0.0, ($fabFR[$k][$ref] ?? 0.0) - ($recFR[$k][$ref] ?? 0.0));
            if ($o > 0) $kOk["X|$ref"] = $o;
        }
        $attR = _attainEstricto($kPlan, $kOk);
        $filas = []; $tP = $tOk = $tNok = $tA = 0.0;
        foreach ($refs as $ref) {
            $ref = (string)$ref;
            $fab = $fabFR[$k][$ref] ?? 0.0; $nok = $recFR[$k][$ref] ?? 0.0; $p = $planFR[$k][$ref] ?? null;
            $ok = max(0.0, $fab - $nok);
            $a = $attR["X|$ref"] ?? 0.0;
            $filas[] = ['referencia' => $ref, 'descripcion' => $desc[mb_strtoupper($ref, 'UTF-8')] ?? '',
                        'previsto' => $p === null ? null : (int)round($p), 'ok' => (int)round($ok), 'nok' => (int)round($nok),
                        'cumplimiento' => ($p ?? 0) > 0 ? round($a / $p, 4) : null];
            $tP += $p ?? 0.0; $tOk += $ok; $tNok += $nok; $tA += $a;
        }
        usort($filas, fn($a, $b) => [($b['previsto'] ?? -1), $b['ok']] <=> [($a['previsto'] ?? -1), $a['ok']]);
        $conPlan = false; $rep = [];
        foreach (_bloquesFuente($f) as $b) {
            $conPlan = $conPlan || !empty($planBloque[$b]) || !empty($reparto[$b]['gantt']);
            foreach (array_keys($reparto[$b] ?? []) as $m) $rep[$m] = true;
        }
        $out[] = ['clave' => $k, 'etiqueta' => $f['etiqueta'], 'bloque' => $f['bloque_txt'] ?? ($f['bloque'] ?? null),
                  'con_plan' => $conPlan,
                  'reparto' => array_keys($rep),
                  'previsto' => (int)round($tP), 'ok' => (int)round($tOk), 'nok' => (int)round($tNok),
                  'cumplimiento' => $tP > 0 ? round($tA / $tP, 4) : null,
                  'semaforo_cumplimiento' => _semaforo('plan_attainment', $tP > 0 ? $tA / $tP : null), 'referencias' => $filas];
    }
    return ['filas' => $out, 'ficheros' => array_keys($ficheros), 'ficheros_faltan' => array_keys($faltan)];
}

/**
 * Plan de UNA jornada×turno por bloque del Excel de planificación y referencia, según el GANT
 * (cuándo está programada cada referencia, igual que el Plan Attainment de MAPEX); si el bloque
 * no tiene programación en el GANT, cantidad diaria (I+J) × horas del turno / 24.
 * Un periodo recorre cada jornada × turno y el fichero (dmy) se repite entre turnos y jornadas
 * contiguas, así que su lectura (bloques + schedule) se memoriza en $memo.
 * @return array|null ['fichero'=>dmy, 'plan'=>[bloque=>[REF=>ud]], 'reparto'=>[bloque=>'gantt'|'diario']]; null sin Excel.
 */
function _whalesPlanTurno(string $fecha, string $c, array $bloques, array &$memo): ?array {
    // Mismo fichero que el PA de MAPEX (2026-12-03): Mañana/Noche del lunes o tras festivo leen el
    // último Excel anterior con las horas desplazadas a su fecha virtual.
    [$virtual] = PlanAttainmentAgg::archivoPlan($fecha, $c);
    if ($virtual === null) return null;
    $fecha = $virtual;
    $dmy = PlanExcelReader::excelDateForShift($fecha, $c);
    if (!array_key_exists($dmy, $memo)) {
        $pb = PlanExcelReader::cantidadDiariaPorBloque($dmy);
        $sc = [];
        if ($pb !== null) {
            $local = PlanExcelReader::ensureLocalCopy($dmy);
            $sc = $local ? (PlanExcelReader::parseExcel($local, $dmy)['schedule'] ?? []) : [];
        }
        $memo[$dmy] = [$pb, $sc];
    }
    [$porBloque, $sched] = $memo[$dmy];
    if ($porBloque === null) return null;
    [$ini, $fin] = _intervalosTurnos($fecha, [$c])[0];
    $gantt = PlanExcelReader::getPlanPorHora($fecha, $c, [['ini' => $ini, 'fin' => $fin, 'hora' => 0]]);
    $plan = []; $reparto = [];
    foreach ($bloques as $b) {
        $maqDesc = PlanExcelReader::normalizeDesc($b);
        if (isset($sched[$maqDesc])) {
            $reparto[$b] = 'gantt';
            foreach ($gantt as $g) {
                if ($g['maquina'] !== $maqDesc) continue;
                $ref = mb_strtoupper(trim((string)$g['cod_articulo']), 'UTF-8');
                $plan[$b][$ref] = ($plan[$b][$ref] ?? 0.0) + (float)$g['ud'];
            }
        } elseif (!empty($porBloque[$b])) {
            $reparto[$b] = 'diario';
            $frac = _horasTurnos([$c]) / 24;
            foreach ($porBloque[$b] as $ref => $ud)
                $plan[$b][(string)$ref] = ($plan[$b][(string)$ref] ?? 0.0) + $ud * $frac;
        }
    }
    return ['fichero' => $dmy, 'plan' => $plan, 'reparto' => $reparto];
}

/** Jornada (Y-m-d) y turno (N/M/T) de un instante dado como día natural + minuto del día (TURNOS_HORARIO). */
function _jornadaTurnoDe(string $dia, int $min): array {
    $hm = fn(string $h) => (int)substr($h, 0, 2) * 60 + (int)substr($h, 3, 2);
    $iniN = $hm(TURNOS_HORARIO['N']['ini']); $iniM = $hm(TURNOS_HORARIO['M']['ini']); $iniT = $hm(TURNOS_HORARIO['T']['ini']);
    if ($min >= $iniN) return [date('Y-m-d', strtotime("$dia +1 day")), 'N'];
    if ($min < $iniM) return [$dia, 'N'];
    return [$dia, $min < $iniT ? 'M' : 'T'];
}

/**
 * Atendido por clave "X|REF" = min(fabricado, plan) con la referencia EXACTA. No se usa el
 * emparejamiento de variantes de MAPEX (attainWithFuzzyMatch): en Whales 52116301 y 52116901
 * difieren en un dígito y son piezas distintas, y lo no planificado debe contar 0 % (ingeniería 2026-12-03).
 */
function _attainEstricto(array $plan, array $prod): array {
    $out = [];
    foreach ($plan as $k => $p) $out[$k] = min((float)$p, (float)($prod[$k] ?? 0.0));
    return $out;
}

const WHALES_PA_CACHE_DIR = __DIR__ . '/../cache/whales_pa';
const WHALES_PA_CACHE_VER = 'v5'; // v5: día con planificación determinista y sin la fila regla de los Excel antiguos · v4: turnos por bloque del GANT y Auxiliares = puestos AUX1..AUX6 · v2: archivoPlan y referencia exacta

/**
 * Plan Attainment de las estaciones manuales (Whales) para la vista Planta (ingeniería 2026-12-03):
 * por cada jornada×turno y bloque del Excel (LECTRA, SYSCO, KISS, AUX1..AUX6), plan del GANT contra
 * fabricado OK (U05 − C11, como la pastilla) por referencia; atendido = min(OK, plan) por
 * referencia exacta (lo fabricado de más cuenta como el 100 %, lo no planificado no suma;
 * _attainEstricto); después Σ atendido /
 * Σ plan del periodo, así un rango no compensa un turno con otro.
 * Whales solo se consulta para los turnos sin caché definitiva (cache/whales_pa, se fija cuando
 * se escribe ≥ 2 h después del fin del turno y con el Excel ya copiado): una consulta U05 y otra
 * C11 por petición, agrupadas por día y cuarto de hora.
 * @return array ['grupos' => [GRUPO => ['plan','attain','bloques'=>[b=>['plan','attain','ok']]]], 'error' => ?string]
 */
function _whalesPlanAttainment(string $desde, string $hasta, array $turnos): array {
    $fuentes = []; $grupoBloque = []; $grupoFuente = [];
    foreach (WHALES_FUENTES_GRUPO as $g => $fs) foreach ($fs as $f) {
        $fuentes[] = $f;
        $grupoFuente[$f['clave']] = $g;
        foreach (_bloquesFuente($f) as $b) $grupoBloque[$b] = $g;
    }
    $bloquesDe = [];
    foreach ($fuentes as $f) $bloquesDe[$f['clave']] = _bloquesFuente($f);
    $bloques = array_keys($grupoBloque);
    if (!is_dir(WHALES_PA_CACHE_DIR)) @mkdir(WHALES_PA_CACHE_DIR, 0775, true);

    $unidades = []; $pendientes = [];
    foreach (_diasRango($desde, $hasta) as $fecha) foreach (['N', 'M', 'T'] as $c) {
        if (!in_array($c, $turnos, true)) continue;
        [$ini, $fin] = _intervalosTurnos($fecha, [$c])[0];
        // Los turnos que aún no han empezado entran con su plan y atendido 0, igual que el PA de MAPEX.
        $k = "{$fecha}_$c";
        $cf = WHALES_PA_CACHE_DIR . "/{$k}_" . WHALES_PA_CACHE_VER . ".json";
        if (is_file($cf)) {
            $mt = filemtime($cf);
            $d = json_decode((string)@file_get_contents($cf), true);
            if (is_array($d)) {
                // Definitiva: escrita ≥ 2 h después del fin del turno y con el Excel ya copiado (o,
                // si se calculó sin Excel, ≥ 26 h después, como el PA de MAPEX); si no, vale 2 min.
                $xls = PlanExcelReader::CACHE_DIR . '/' . PlanExcelReader::excelDateForShift(PlanAttainmentAgg::archivoPlan($fecha, $c)[0] ?? $fecha, $c) . '.xlsm';
                $definitiva = $mt >= strtotime($fin) + 7200 && (!empty($d['excel'])
                    ? (is_file($xls) && $mt >= filemtime($xls)) : $mt >= strtotime($fin) + 26 * 3600);
                if ($definitiva || time() - $mt < 120) { $unidades[$k] = $d; continue; }
            }
        }
        $pendientes[$k] = [$fecha, $c, $ini, $fin];
    }

    $error = null;
    if ($pendientes) {
        // Intervalos de los turnos pendientes, fusionando los contiguos.
        $ints = [];
        foreach ($pendientes as [, , $ini, $fin]) {
            $n = count($ints);
            if ($n && $ints[$n - 1][1] === $ini) $ints[$n - 1][1] = $fin; else $ints[] = [$ini, $fin];
        }
        $ubis = array_values(array_unique(array_column($fuentes, 'ubicacion')));
        $phU = implode(',', array_fill(0, count($ubis), '?'));
        $cond = fn(string $col) => implode(' OR ', array_fill(0, count($ints), "($col >= ? AND $col < ?)"));
        $pInt = array_merge(...$ints);
        $iniT = $ints[0][0]; $finT = end($ints)[1];
        $dCol = fn(string $col) => "CONVERT(char(10), $col, 23)";
        $qCol = fn(string $col) => "(DATEPART(HOUR, $col) * 60 + DATEPART(MINUTE, $col)) / 15";
        $acc = []; // k → fuente → REF → ['fab','nok']
        try {
            $rows = fetchAll('whales', "
                SELECT m.ubicacionOrigen AS ubicacion, LTRIM(RTRIM(ISNULL(rf.referencia, ''))) AS referencia,
                       {$dCol('m.fecha')} AS dia, {$qCol('m.fecha')} AS q, SUM(m.piezas) AS piezas
                FROM movimientos m WITH (NOLOCK)
                LEFT JOIN referencias rf ON rf.idReferencia = m.idReferencia
                WHERE m.codigo = ? AND ISNULL(m.cancelar, 0) = 0 AND m.ubicacionOrigen IN ($phU)
                  AND m.fecha >= ? AND m.fecha < ? AND ({$cond('m.fecha')})
                GROUP BY m.ubicacionOrigen, LTRIM(RTRIM(ISNULL(rf.referencia, ''))), {$dCol('m.fecha')}, {$qCol('m.fecha')}
            ", array_merge([WHALES_CODIGO_FABRICADO], $ubis, [$iniT, $finT], $pInt));
            foreach ($rows as $r) {
                [$j, $c] = _jornadaTurnoDe((string)$r['dia'], (int)$r['q'] * 15);
                $k = "{$j}_$c";
                if (!isset($pendientes[$k])) continue;
                $fk = _whalesFuenteDe($fuentes, (string)$r['ubicacion'], (string)$r['referencia']);
                $ref = mb_strtoupper(trim((string)$r['referencia']), 'UTF-8');
                if ($fk === null || $ref === '') continue;
                $acc[$k][$fk][$ref]['fab'] = ($acc[$k][$fk][$ref]['fab'] ?? 0.0) + (float)$r['piezas'];
            }
            // Rechazo: C11 por la fecha del C11 y atribuido a la célula del U05 previo (igual que la pastilla).
            $rows = fetchAll('whales', "
                SELECT x.ubicacion, LTRIM(RTRIM(ISNULL(rf.referencia, ''))) AS referencia,
                       {$dCol('c.fecha')} AS dia, {$qCol('c.fecha')} AS q, SUM(c.piezas) AS piezas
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
                  AND c.fecha >= ? AND c.fecha < ? AND ({$cond('c.fecha')})
                GROUP BY x.ubicacion, LTRIM(RTRIM(ISNULL(rf.referencia, ''))), {$dCol('c.fecha')}, {$qCol('c.fecha')}
            ", array_merge([WHALES_CODIGO_FABRICADO], $ubis, [WHALES_CODIGO_RECHAZO, $iniT, $finT], $pInt));
            foreach ($rows as $r) {
                [$j, $c] = _jornadaTurnoDe((string)$r['dia'], (int)$r['q'] * 15);
                $k = "{$j}_$c";
                if (!isset($pendientes[$k])) continue;
                $fk = _whalesFuenteDe($fuentes, (string)$r['ubicacion'], (string)$r['referencia']);
                $ref = mb_strtoupper(trim((string)$r['referencia']), 'UTF-8');
                if ($fk === null || $ref === '') continue;
                $acc[$k][$fk][$ref]['nok'] = ($acc[$k][$fk][$ref]['nok'] ?? 0.0) + (float)$r['piezas'];
            }
        } catch (\Throwable $e) {
            error_log('oee_revision_turno _whalesPlanAttainment: ' . $e->getMessage());
            $error = 'Whales no disponible: falta el Plan Attainment de Lectra, Sysco, Kiss y Auxiliares.';
            $pendientes = [];
        }
        $memo = [];
        // Bloques que comparten ubicación Whales (Sysco y Kiss en TROQUELADOS, separados por el listado
        // de referencias): lo fabricado de una referencia que planifica uno de ellos va a ese bloque,
        // aunque el listado no la tenga o la asigne al otro. Varios bloques que planifican la misma
        // referencia (AUX1 y AUX2 con P51004460002) se llenan por orden hasta su plan (_repartirOk).
        $ubiFuente = array_column($fuentes, 'ubicacion', 'clave');
        $bloquesUbi = [];
        foreach ($fuentes as $f) foreach (_bloquesFuente($f) as $b) $bloquesUbi[strtoupper($f['ubicacion'])][$b] = true;
        foreach ($pendientes as $k => [$fecha, $c]) {
            try {
                $pt = _whalesPlanTurno($fecha, $c, $bloques, $memo);
            } catch (\Throwable $e) {
                // Excel a medio copiar o corrupto: sin unidad ni caché, se reintenta en la siguiente petición.
                error_log('oee_revision_turno _whalesPlanTurno: ' . $e->getMessage());
                $error ??= 'No se ha podido leer el Excel de planificación: falta parte del Plan Attainment de Lectra, Sysco, Kiss y Auxiliares.';
                continue;
            }
            $plan = []; $ok = [];
            foreach (($pt['plan'] ?? []) as $b => $refs) foreach ($refs as $ref => $ud) if ($ud > 0) $plan["$b|$ref"] = $ud;
            foreach ($acc[$k] ?? [] as $fk => $refs) {
                $propios = $bloquesDe[$fk] ?? [];
                $cands = array_values(array_unique(array_merge($propios, array_keys($bloquesUbi[strtoupper($ubiFuente[$fk] ?? '')] ?? []))));
                // Sin plan en ningún candidato: al bloque propio si es uno solo (Lectra, Sysco, Kiss); en
                // Auxiliares (varios puestos) a 'FUERA DE PLAN'; sin bloque propio (resto) no suma.
                $defecto = count($propios) === 1 ? $propios[0] : (count($propios) > 1 ? BLOQUE_FUERA_PLAN . ':' . ($grupoFuente[$fk] ?? '') : null);
                foreach ($refs as $ref => $v) {
                    $o = max(0.0, ($v['fab'] ?? 0.0) - ($v['nok'] ?? 0.0));
                    if ($o > 0) _repartirOk($cands, $plan, $ok, (string)$ref, $o, $defecto);
                }
            }
            $att = _attainEstricto($plan, $ok);
            $u = ['excel' => $pt !== null, 'bloques' => []];
            $cero = ['plan' => 0.0, 'attain' => 0.0, 'ok' => 0.0];
            foreach ($plan as $key => $v) { $b = explode('|', $key, 2)[0]; $u['bloques'][$b] ??= $cero; $u['bloques'][$b]['plan'] += $v; $u['bloques'][$b]['attain'] += $att[$key] ?? 0.0; }
            foreach ($ok as $key => $v) { $b = explode('|', $key, 2)[0]; $u['bloques'][$b] ??= $cero; $u['bloques'][$b]['ok'] += $v; }
            $unidades[$k] = $u;
            $cf = WHALES_PA_CACHE_DIR . "/{$k}_" . WHALES_PA_CACHE_VER . ".json";
            @file_put_contents("$cf.tmp", json_encode($u)) !== false && @rename("$cf.tmp", $cf);
        }
    }

    $out = [];
    foreach (WHALES_FUENTES_GRUPO as $g => $_) $out[$g] = ['plan' => 0.0, 'attain' => 0.0, 'bloques' => []];
    foreach ($unidades as $u) foreach ($u['bloques'] as $b => $v) {
        $g = $grupoBloque[$b] ?? (strpos($b, BLOQUE_FUERA_PLAN . ':') === 0 ? substr($b, strlen(BLOQUE_FUERA_PLAN) + 1) : null);
        if ($g === null || !isset($out[$g])) continue;
        if ($g !== ($grupoBloque[$b] ?? null)) $b = BLOQUE_FUERA_PLAN;
        $out[$g]['plan'] += $v['plan']; $out[$g]['attain'] += $v['attain'];
        $bb = $out[$g]['bloques'][$b] ?? ['plan' => 0.0, 'attain' => 0.0, 'ok' => 0.0];
        foreach (['plan', 'attain', 'ok'] as $x) $bb[$x] += $v[$x];
        $out[$g]['bloques'][$b] = $bb;
    }
    return ['grupos' => $out, 'error' => $error];
}

/**
 * Gantt plan vs real de UNA jornada (petición de ingeniería 2026-12-03, «algo tipo la NL»): por
 * máquina, columnas de 15 min del turno (o turnos) pedido con
 *  - plan: la referencia programada en el GANT del Excel de planificación (mismo fichero y horas
 *    que el Plan Attainment, PlanAttainmentAgg::archivoPlan) y sus uds previstas en esa franja
 *    (PlanExcelReader::getPlanPorHora con casillas de 15 min: mismo reparto y tope que el PA). El
 *    fichero X planifica la Tarde de X y la Noche y la Mañana de X+1, cada turno en su bloque de 16
 *    casillas del GANT, extendido sobre el horario real del turno (PlanExcelReader::BLOQUE_TURNO_15);
 *  - real: MAPEX → his_prod de la máquina con su producto, uds OK prorrateadas por solape (como
 *    api/grid.php), marcando las franjas en preparación/ajuste; Whales (Lectra, Sysco, Kiss,
 *    Auxiliares) → piezas U05 por cuarto de hora. El U05 es el trasvase del bulto a almacén, no el
 *    instante de fabricación: sale a escalones. Auxiliares: una fila por puesto del Excel (AUX1..AUX6)
 *    y lo fabricado de cada referencia va al puesto que la planifica en esa franja (o en el turno);
 *  - marcas del Excel: cambio de máquina (99), orden sin línea de pedido, pedido sin cantidad, y
 *    'avisos' de lectura de los ficheros usados.
 * Se carga solo a petición (botón en la pantalla).
 */
function _ganttPlanReal(string $grupo, string $fecha, array $turnos): array {
    // Columnas de 15 min de los turnos pedidos, en orden de jornada (N → M → T).
    $cols = []; $porTurno = [];
    foreach (['N', 'M', 'T'] as $c) {
        if (!in_array($c, $turnos, true)) continue;
        [$ini, $fin] = _intervalosTurnos($fecha, [$c])[0];
        [$virtual, $despl] = PlanAttainmentAgg::archivoPlan($fecha, $c);
        $porTurno[$c] = ['virtual' => $virtual, 'despl' => (int)$despl, 'cols' => []];
        // Columnas en hora de pared (UTC = sin cambio de hora), como guardan MAPEX y Whales: la noche del
        // cambio de hora no repite ni salta franjas.
        $utc = new DateTimeZone('UTC');
        $tFin = (new DateTime($fin, $utc))->getTimestamp();
        for ($t = (new DateTime($ini, $utc))->getTimestamp(); $t < $tFin; $t += 900) {
            $porTurno[$c]['cols'][] = count($cols);
            $cols[] = ['ini' => gmdate('Y-m-d H:i:s', $t), 'fin' => gmdate('Y-m-d H:i:s', min($t + 900, $tFin)),
                       'hora' => gmdate('H:i', $t), 'turno' => $c];
        }
    }
    if (!$cols) return ['columnas' => [], 'maquinas' => []];

    // Máquinas: MAPEX del grupo (Troquelados = Montaje Automático) + estaciones manuales Whales por bloque.
    $maquinas = [];
    $nueva = fn(string $clave, string $etiqueta, string $fuente, string $excel) =>
        ['clave' => $clave, 'etiqueta' => $etiqueta, 'fuente' => $fuente, 'excel' => $excel, 'plan' => [], 'real' => [], 'marcas' => [], 'prep' => []];
    $cods = _codMaquinasDeGrupoTurno($grupo);
    // Las células MAPEX de las estaciones manuales (CORT001 Lectra, TROQ1/TROQ2 Kiss/Sysco…) no
    // registran: ya salen como fila Whales con el mismo plan.
    $celWh = [];
    foreach (WHALES_FUENTES_GRUPO as $fs) foreach ($fs as $f) foreach ($f['celulas'] ?? [] as $cel) $celWh[$cel] = true;
    $cods = array_values(array_filter($cods, fn($c) => !isset($celWh[(string)$c])));
    if ($cods) {
        $ph = implode(',', array_fill(0, count($cods), '?'));
        foreach (fetchAll('mapex', "SELECT Cod_maquina, Desc_maquina FROM cfg_maquina WHERE Cod_maquina IN ($ph) ORDER BY Desc_maquina", $cods) as $r) {
            $desc = trim((string)$r['Desc_maquina']);
            // El plan se cruza SIEMPRE por Desc_maquina (nunca por Cod: el Cod AUX2 de MAPEX es el
            // Montaje Automático y 'AUX2' del Excel es un puesto de Auxiliares).
            $maquinas['M:' . $r['Cod_maquina']] = $nueva((string)$r['Cod_maquina'], $desc, 'MAPEX', PlanExcelReader::normalizeDesc($desc));
        }
    }
    $gruposWh = $grupo === 'PLANTA' ? array_keys(WHALES_FUENTES_GRUPO) : [$grupo];
    $fuentesWh = []; $grupoDeFuente = [];
    foreach ($gruposWh as $g)
        foreach (WHALES_FUENTES_GRUPO[$g] ?? [] as $f) {
            $fuentesWh[] = $f;
            $grupoDeFuente[$f['clave']] = $g;
            $bs = _bloquesFuente($f);
            foreach ($bs as $b)
                $maquinas['W:' . $b] ??= $nueva($b, count($bs) > 1 ? _etiquetaBloque($b) : $f['etiqueta'], 'Whales', PlanExcelReader::normalizeDesc($b));
        }
    $porExcel = [];
    foreach ($maquinas as $k => $m) $porExcel[$m['excel']][] = $k;

    // Plan: getPlanPorHora con las casillas de 15 min de cada turno, en horas de su fecha virtual.
    $ficheros = []; $sinExcel = []; $infoTurnos = []; $avisos = []; $memoWh = [];
    foreach ($porTurno as $c => $pt) {
        $infoTurnos[$c] = ['fichero' => null, 'despl' => $pt['despl'], 'sin_planificacion' => false];
        if ($pt['virtual'] === null) {
            if (_turnoSinPlanificacion($fecha, $c)) $infoTurnos[$c]['sin_planificacion'] = true; else $sinExcel[] = $c;
            continue;
        }
        $dmy = PlanExcelReader::excelDateForShift($pt['virtual'], $c);
        $local = PlanExcelReader::ensureLocalCopy($dmy);
        if (!$local) { $sinExcel[] = $c; continue; }
        $ficheros[$dmy] = true;
        $infoTurnos[$c]['fichero'] = $dmy;
        $slots = [];
        $atras = fn(string $ts) => (new DateTime($ts, new DateTimeZone('UTC')))->modify("-{$pt['despl']} days")->format('Y-m-d H:i:s');
        foreach ($pt['cols'] as $i) $slots[] = ['ini' => $atras($cols[$i]['ini']), 'fin' => $atras($cols[$i]['fin']), 'hora' => $i];
        foreach (PlanExcelReader::getPlanPorHora($pt['virtual'], $c, $slots, true) as $g) {
            $ex = PlanAttainmentAgg::PLAN_ALIAS_MAQUINA[$g['maquina']] ?? $g['maquina'];
            $destino = array_unique(array_merge($porExcel[$g['maquina']] ?? [], $porExcel[$ex] ?? []));
            if (!$destino) {
                // Bloque del Excel sin máquina ni estación en la vista: en Planta se pinta como fila
                // 'solo Excel' (antes su plan desaparecía sin aviso: ESCOPETA, ETIQUETADORA…).
                if ($grupo !== 'PLANTA' || ((float)$g['ud'] <= 0 && !isset($g['tipo']))) continue;
                $k = 'X:' . $g['maquina'];
                $maquinas[$k] ??= $nueva($g['maquina'], $g['maquina'], 'Excel', $g['maquina']);
                $porExcel[$g['maquina']][] = $k;
                $destino = [$k];
            }
            $ref = mb_strtoupper(trim((string)$g['cod_articulo']), 'UTF-8');
            $tipo = $g['tipo'] ?? null;
            foreach ($destino as $k) {
                if ($tipo !== null) $maquinas[$k]['marcas'][$g['hora']][] = ['tipo' => $tipo, 'ref' => $ref];
                if ($tipo === 'cambio' || $tipo === 'sin_pedido') continue;
                $maquinas[$k]['plan'][$g['hora']][$ref] = ($maquinas[$k]['plan'][$g['hora']][$ref] ?? 0.0) + (float)$g['ud'];
            }
        }
        // Estaciones Whales sin fila en el GANT pero con cantidad prevista (Excel antiguos con TRASVASE):
        // mismo reparto 'diario' que el Plan Attainment (_whalesPlanTurno), repartido por igual en el turno.
        $diarioExcel = [];
        $bloquesWh = array_values(array_unique(array_merge([], ...array_map('_bloquesFuente', $fuentesWh))));
        if ($bloquesWh) {
            $ptw = _whalesPlanTurno($fecha, $c, $bloquesWh, $memoWh);
            foreach (($ptw['reparto'] ?? []) as $b => $modo) {
                if ($modo !== 'diario' || !isset($maquinas['W:' . $b])) continue;
                $diarioExcel[PlanExcelReader::normalizeDesc($b)] = true;
                $maquinas['W:' . $b]['diario'] = true;
                $nc = count($pt['cols']);
                foreach ($ptw['plan'][$b] ?? [] as $ref => $ud) foreach ($pt['cols'] as $i)
                    $maquinas['W:' . $b]['plan'][$i][(string)$ref] = ($maquinas['W:' . $b]['plan'][$i][(string)$ref] ?? 0.0) + $ud / $nc;
            }
        }
        // Avisos de lectura del fichero que afectan a este turno y a las filas de la vista.
        // ('turnos' del aviso = bloques del fichero: T = Tarde de X, N/M = Noche/Mañana de X+1, igual que $c).
        foreach ((PlanExcelReader::parseExcel($local, $dmy)['avisos'] ?? []) as $a) {
            if (isset($a['turnos']) && strpos($a['turnos'], $c) === false) continue;
            if ($a['tipo'] === 'sin_gantt' && isset($diarioExcel[$a['maquina']])) continue; // ya repartido por día
            $ex = PlanAttainmentAgg::PLAN_ALIAS_MAQUINA[$a['maquina']] ?? $a['maquina'];
            if ($grupo !== 'PLANTA' && empty($porExcel[$a['maquina']]) && empty($porExcel[$ex])) continue;
            $kA = $dmy . '|' . $a['tipo'] . '|' . $a['maquina'] . '|' . $a['orden'];
            $avisos[$kA] ??= $a + ['fichero' => $dmy, 'turnos_vista' => [], 'horas_vista' => 0.0];
            if (isset($a['turnos'])) {
                $avisos[$kA]['turnos_vista'][] = $c;
                $avisos[$kA]['horas_vista'] += (float)($a['horas_turno'][$c] ?? 0);
            }
        }
    }

    $iniT = $cols[0]['ini']; $finT = end($cols)['fin'];
    $ts = fn(string $x) => (new DateTime($x, new DateTimeZone('UTC')))->getTimestamp(); // hora de pared
    $colDe = function (string $x) use ($cols, $iniT, $ts): ?int {
        $i = intdiv($ts($x) - $ts($iniT), 900);
        return ($i >= 0 && $i < count($cols) && $ts($x) >= $ts($cols[$i]['ini']) && $ts($x) < $ts($cols[$i]['fin'])) ? $i : null;
    };

    // Real MAPEX: his_prod prorrateado por casilla de 15 min (mismo criterio que api/grid.php).
    // Id_actividad 3 = preparación, 5 = ajuste: la franja se marca aparte (no es fabricar).
    if ($cods) {
        $vals = []; $pv = [];
        foreach ($cols as $i => $c) { $vals[] = '(?, ?, ?)'; array_push($pv, $c['ini'], $c['fin'], $i); }
        $ph = implode(',', array_fill(0, count($cods), '?'));
        $segX = "DATEDIFF(SECOND, CASE WHEN p.Fecha_ini > s.ini THEN p.Fecha_ini ELSE s.ini END,
                       CASE WHEN ISNULL(p.Fecha_fin, GETDATE()) < s.fin THEN ISNULL(p.Fecha_fin, GETDATE()) ELSE s.fin END)";
        $rows = fetchAll('mapex', "
            WITH slots(ini, fin, col) AS (
                SELECT CAST(V.c1 AS DATETIME), CAST(V.c2 AS DATETIME), CAST(V.c3 AS INT) FROM (VALUES " . implode(',', $vals) . ") AS V(c1, c2, c3)
            )
            SELECT mq.Cod_maquina AS cod, pr.Cod_producto AS ref, s.col,
                   SUM($segX) AS seg,
                   SUM(CASE WHEN p.Id_actividad IN (3, 5) THEN $segX ELSE 0 END) AS seg_prep,
                   SUM(CAST(ISNULL(p.Unidades_ok, 0) AS FLOAT) * $segX
                       / NULLIF(DATEDIFF(SECOND, p.Fecha_ini, ISNULL(p.Fecha_fin, GETDATE())), 0)) AS uds
            FROM his_prod p
            INNER JOIN slots s ON p.Fecha_ini < s.fin AND ISNULL(p.Fecha_fin, GETDATE()) > s.ini
            LEFT JOIN his_fase fa ON fa.Id_his_fase = p.Id_his_fase
            LEFT JOIN his_of o ON o.Id_his_of = fa.Id_his_of
            INNER JOIN cfg_maquina mq ON mq.Id_maquina = p.Id_maquina
            LEFT JOIN cfg_producto pr ON pr.Id_producto = o.Id_producto
            WHERE mq.Cod_maquina IN ($ph) AND pr.Cod_producto IS NOT NULL AND LTRIM(RTRIM(pr.Cod_producto)) NOT IN ('', '--')
              AND p.Fecha_ini < ? AND ISNULL(p.Fecha_fin, GETDATE()) > ?
            GROUP BY mq.Cod_maquina, pr.Cod_producto, s.col
        ", array_merge($pv, $cods, [$finT, $iniT]));
        $prepSeg = [];
        foreach ($rows as $r) {
            $k = 'M:' . $r['cod'];
            if (!isset($maquinas[$k]) || (float)$r['seg'] <= 0) continue;
            $ref = mb_strtoupper(trim((string)$r['ref']), 'UTF-8');
            $c = (int)$r['col'];
            $maquinas[$k]['real'][$c][$ref] = ['uds' => ($maquinas[$k]['real'][$c][$ref]['uds'] ?? 0.0) + (float)$r['uds'],
                                               'seg' => ($maquinas[$k]['real'][$c][$ref]['seg'] ?? 0.0) + (float)$r['seg']];
            $prepSeg[$k][$c] = [($prepSeg[$k][$c][0] ?? 0.0) + (float)$r['seg_prep'], ($prepSeg[$k][$c][1] ?? 0.0) + (float)$r['seg']];
        }
        foreach ($prepSeg as $k => $pc) foreach ($pc as $c => [$sp, $st]) if ($st > 0 && $sp >= $st / 2) $maquinas[$k]['prep'][$c] = true;
    }

    // Real Whales: piezas U05 por cuarto de hora. Por turno y referencia, lo trasvasado se reparte entre
    // los bloques con el MISMO criterio que el Plan Attainment (_repartirOk: llena cada bloque que la
    // planifica hasta su plan; lo que no planifica nadie, al bloque propio si es uno solo o, en Auxiliares,
    // a 'fuera de plan') y cada bloque reparte su parte entre las franjas según el U05 de cada una.
    $whError = null;
    if ($fuentesWh) {
        $ubis = array_values(array_unique(array_column($fuentesWh, 'ubicacion')));
        $phU = implode(',', array_fill(0, count($ubis), '?'));
        // Plan del turno por "bloque|REF" (solo uds > 0, como el PA).
        $planTurno = [];
        foreach ($maquinas as $m) {
            if ($m['fuente'] !== 'Whales') continue;
            foreach ($m['plan'] as $c => $refs) foreach ($refs as $ref => $v)
                if ($v > 0) $planTurno[$cols[$c]['turno']][$m['clave'] . '|' . $ref] = ($planTurno[$cols[$c]['turno']][$m['clave'] . '|' . $ref] ?? 0.0) + $v;
        }
        foreach ($planTurno as $tc => $pl) foreach ($pl as $kk => $v) if ($v <= 1e-9) unset($planTurno[$tc][$kk]);
        $bloquesUbi = [];
        foreach ($fuentesWh as $f) foreach (_bloquesFuente($f) as $b) $bloquesUbi[strtoupper($f['ubicacion'])][$b] = true;
        try {
            $rows = fetchAll('whales', "
                SELECT m.ubicacionOrigen AS ubicacion, LTRIM(RTRIM(ISNULL(rf.referencia, ''))) AS referencia,
                       CONVERT(char(10), m.fecha, 23) AS dia, (DATEPART(HOUR, m.fecha) * 60 + DATEPART(MINUTE, m.fecha)) / 15 AS q,
                       SUM(m.piezas) AS piezas
                FROM movimientos m WITH (NOLOCK)
                LEFT JOIN referencias rf ON rf.idReferencia = m.idReferencia
                WHERE m.codigo = ? AND ISNULL(m.cancelar, 0) = 0 AND m.ubicacionOrigen IN ($phU)
                  AND m.fecha >= ? AND m.fecha < ?
                GROUP BY m.ubicacionOrigen, LTRIM(RTRIM(ISNULL(rf.referencia, ''))), CONVERT(char(10), m.fecha, 23),
                         (DATEPART(HOUR, m.fecha) * 60 + DATEPART(MINUTE, m.fecha)) / 15
            ", array_merge([WHALES_CODIGO_FABRICADO], $ubis, [$iniT, $finT]));
            $porClave = array_column($fuentesWh, null, 'clave');
            $acc = []; // turno → fuente → REF → col → piezas
            foreach ($rows as $r) {
                $fk = _whalesFuenteDe($fuentesWh, (string)$r['ubicacion'], (string)$r['referencia']);
                if ($fk === null) continue;
                $min = (int)$r['q'] * 15;
                $c = $colDe(sprintf('%s %02d:%02d:00', $r['dia'], intdiv($min, 60), $min % 60));
                if ($c === null) continue;
                $ref = mb_strtoupper(trim((string)$r['referencia']), 'UTF-8');
                if ($ref === '') continue;
                $acc[$cols[$c]['turno']][$fk][$ref][$c] = ($acc[$cols[$c]['turno']][$fk][$ref][$c] ?? 0.0) + (float)$r['piezas'];
            }
            foreach ($acc as $tc => $porFuente) {
                $okT = [];
                foreach ($porFuente as $fk => $porRef) {
                    $propios = _bloquesFuente($porClave[$fk]);
                    $cands = array_values(array_unique(array_merge($propios, array_keys($bloquesUbi[strtoupper((string)$porClave[$fk]['ubicacion'])] ?? []))));
                    $fuera = BLOQUE_FUERA_PLAN . ':' . $grupoDeFuente[$fk];
                    $defecto = count($propios) === 1 ? $propios[0] : (count($propios) > 1 ? $fuera : null);
                    foreach ($porRef as $ref => $porCol) {
                        $tot = array_sum($porCol);
                        if ($tot <= 0) continue;
                        $antes = $okT;
                        _repartirOk($cands, $planTurno[$tc] ?? [], $okT, (string)$ref, $tot, $defecto);
                        foreach ($okT as $kk => $v) {
                            [$b, $rr] = explode('|', $kk, 2);
                            if ($rr !== (string)$ref) continue;
                            $delta = $v - ($antes[$kk] ?? 0.0);
                            if ($delta <= 0) continue;
                            if ($b === $fuera) {
                                $k = 'W:' . $fuera;
                                $maquinas[$k] ??= $nueva(BLOQUE_FUERA_PLAN, (WHALES_GRUPO_ETIQUETA[$grupoDeFuente[$fk]] ?? $grupoDeFuente[$fk]) . ' fuera de plan', 'Whales', '');
                            } else $k = 'W:' . $b;
                            if (!isset($maquinas[$k])) continue;
                            foreach ($porCol as $c => $pz)
                                $maquinas[$k]['real'][$c][$ref] = ['uds' => ($maquinas[$k]['real'][$c][$ref]['uds'] ?? 0.0) + $delta * $pz / $tot, 'seg' => null];
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('oee_revision_turno gantt Whales: ' . $e->getMessage());
            $whError = 'Whales no disponible: falta lo real de Lectra, Sysco, Kiss y Auxiliares.';
        }
    }

    // Salida compacta: por columna, referencia dominante (más uds previstas / más segundos o piezas) y el detalle.
    $out = [];
    foreach ($maquinas as $m) {
        if (!$m['plan'] && !$m['real'] && !$m['marcas']) continue;
        $plan = []; $real = []; $res = [];
        foreach ($m['plan'] as $c => $refs) {
            arsort($refs);
            $plan[$c] = ['ref' => (string)array_key_first($refs), 'refs' => array_map(fn($v) => round($v, 1), $refs)];
            foreach ($refs as $ref => $v) $res[$ref]['plan'] = ($res[$ref]['plan'] ?? 0.0) + $v;
        }
        foreach ($m['real'] as $c => $refs) {
            uasort($refs, fn($a, $b) => [$b['seg'] ?? $b['uds']] <=> [$a['seg'] ?? $a['uds']]);
            $real[$c] = ['ref' => (string)array_key_first($refs), 'refs' => array_map(fn($v) => round($v['uds'], 1), $refs)];
            if (!empty($m['prep'][$c])) $real[$c]['prep'] = true;
            foreach ($refs as $ref => $v) $res[$ref]['real'] = ($res[$ref]['real'] ?? 0.0) + $v['uds'];
        }
        $resumen = [];
        foreach ($res as $ref => $v) $resumen[] = ['ref' => (string)$ref, 'plan' => (int)round($v['plan'] ?? 0), 'real' => (int)round($v['real'] ?? 0)];
        usort($resumen, fn($a, $b) => [$b['plan'], $b['real']] <=> [$a['plan'], $a['real']]);
        $out[] = ['clave' => $m['clave'], 'etiqueta' => $m['etiqueta'], 'fuente' => $m['fuente'], 'diario' => !empty($m['diario']),
                  'plan' => (object)$plan, 'real' => (object)$real, 'marcas' => (object)$m['marcas'], 'resumen' => $resumen];
    }
    $orden = ['MAPEX' => 0, 'Whales' => 1, 'Excel' => 2];
    usort($out, fn($a, $b) => [$orden[$a['fuente']] ?? 3, $a['clave'] === BLOQUE_FUERA_PLAN, $a['etiqueta']]
                          <=> [$orden[$b['fuente']] ?? 3, $b['clave'] === BLOQUE_FUERA_PLAN, $b['etiqueta']]);
    return ['columnas' => $cols, 'maquinas' => $out, 'ficheros' => array_keys($ficheros), 'sin_excel' => $sinExcel,
            'turnos' => $infoTurnos, 'avisos' => array_values($avisos),
            'whales_error' => $whError, 'ahora' => date('Y-m-d H:i:s')];
}

/**
 * D/Q/R/OEE de uno o varios turnos/grupo exacto, y PNP en horas. Las consultas van por máquina y se
 * suman aquí; $porMaq devuelve esos acumulados (cod → [M, MOKNOKT, MOKT, PP, pnp_seg]) para el
 * desglose por máquina (_indicadoresPorMaquina) sin repetir consultas.
 */
/**
 * OEE con el criterio de la Night Letter de QlikView (revisión 2026-12-14, night letter_prototipo.qvw:
 * mDisponibilidadFecha / mRendimientoFecha / mCalidadFecha):
 *   D = ΣM / Σ(M + PNP)
 *   R = Σ(M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO) / Σ(M + PPERF + PCALIDAD)
 *   Q = ΣM_OK_TEO / ΣDCALIDAD
 *   OEE = D × R × Q
 * y solo con las máquinas que la Night Letter cuenta: las de su tabla de máquinas (NL_EXCLUIDAS fuera)
 * con más de 15 min (900 s) de marcha + PNP en el periodo y turnos elegidos. Máquina a máquina da el
 * mismo OEE que el cálculo anterior (M_OK_TEO / (M + PNP)); cambia el reparto entre Rendimiento y
 * Calidad (el retrabajo, M_REPRO_TEO, cuenta como no calidad) y el conjunto de máquinas del grupo.
 * El PNP es el de his_prod_paro sin CERRADA (= columna PNP de F_his_ct, comprobado el 2026-12-14).
 */
const NL_EXCLUIDAS = OeeNL::EXCLUIDAS;   // lib/OeeNL.php, común a todas las pantallas
const NL_UMBRAL_SEG = OeeNL::UMBRAL_SEG;
const OEE_CERO = ['M' => 0.0, 'MOKNOKT' => 0.0, 'MOKT' => 0.0, 'PP' => 0.0, 'PC' => 0.0, 'DC' => 0.0, 'MR' => 0.0,
                  'pnp_seg' => 0.0, 'num_paros' => 0, 'uds_ok' => 0];

/** Componentes de OEE por máquina (cod → OEE_CERO) de $codMaqs (null = todas). */
function _oeeComponentes(string $desde, string $hasta, array $turnos, ?array $codMaqs): array {
    if ($codMaqs !== null && empty($codMaqs)) return [];
    $phT = implode(',', array_fill(0, count($turnos), '?'));
    $whCt = $whPp = ''; $pm = [];
    if ($codMaqs !== null) {
        $ph = implode(',', array_fill(0, count($codMaqs), '?'));
        $whCt = " AND oee.WorkGroup IN ($ph)"; $whPp = " AND mq.Cod_maquina IN ($ph)"; $pm = $codMaqs;
    }
    $out = [];
    foreach (fetchAll('mapex', "
        SELECT oee.WorkGroup AS cod, SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.M_OK_TEO) AS MOKT,
               SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC, SUM(oee.DCALIDAD) AS DC, SUM(oee.M_REPRO_TEO) AS MR,
               SUM(oee.Unidades_OK) AS uds_ok
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE oee.Cod_turno IN ($phT)$whCt
        GROUP BY oee.WorkGroup", array_merge([$desde, $hasta], $turnos, $pm)) as $r) {
        $cod = trim((string)$r['cod']);
        $out[$cod] ??= OEE_CERO;
        foreach (['M', 'MOKNOKT', 'MOKT', 'PP', 'PC', 'DC', 'MR'] as $k) $out[$cod][$k] += (float)$r[$k];
        $out[$cod]['uds_ok'] += (int)$r['uds_ok'];
    }
    foreach (fetchAll('mapex', "
        SELECT mq.Cod_maquina AS cod, SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS pnp_seg, COUNT(*) AS num_paros
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND ct.Cod_turno IN ($phT)$whPp
          AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
        GROUP BY mq.Cod_maquina", array_merge([$desde, $hasta], $turnos, $pm)) as $r) {
        $cod = trim((string)$r['cod']);
        $out[$cod] ??= OEE_CERO;
        $out[$cod]['pnp_seg'] += (float)$r['pnp_seg'];
        $out[$cod]['num_paros'] += (int)$r['num_paros'];
    }
    return $out;
}

/** Motivo por el que una máquina no cuenta en el OEE de la Night Letter (null = cuenta). */
function _motivoFueraNL(string $cod, ?array $c): ?string {
    return OeeNL::motivoFuera($cod, $c ? $c['M'] : 0.0, $c ? $c['pnp_seg'] : 0.0); // también fuera las inactivas
}

/** D, R, Q y OEE (fórmulas de la Night Letter) de una suma de componentes. */
function _oeeCalc(array $a): array {
    $MPNP = $a['M'] + $a['pnp_seg']; $Rden = $a['M'] + $a['PP'] + $a['PC'];
    $d = $MPNP > 0 ? $a['M'] / $MPNP : 0.0;
    $r = $Rden > 0 ? ($a['MOKNOKT'] + $a['PC'] + $a['MR']) / $Rden : 0.0;
    $q = $a['DC'] > 0 ? $a['MOKT'] / $a['DC'] : 0.0;
    return ['d' => round($d, 4), 'r' => round($r, 4), 'q' => round($q, 4), 'oee' => $MPNP > 0 ? round($d * $r * $q, 4) : null];
}

/** Suma de componentes de las máquinas $cods que cuentan en la Night Letter. */
function _oeeSuma(array $cods, array $comp): array {
    $s = OEE_CERO;
    foreach ($cods as $c) {
        if (!isset($comp[$c]) || _motivoFueraNL($c, $comp[$c]) !== null) continue;
        foreach ($s as $k => $_) $s[$k] += $comp[$c][$k];
    }
    return $s;
}

/** Componentes de una máquina en horas, para justificar el cálculo en pantalla. */
function _oeeHoras(array $c): array {
    $h = fn($v) => round($v / 3600, 2);
    return ['marcha_h' => $h($c['M']), 'pnp_h' => $h($c['pnp_seg']), 'productivo_h' => $h($c['MOKNOKT']),
            'ok_h' => $h($c['MOKT']), 'perf_h' => $h($c['PP']), 'paro_calidad_h' => $h($c['PC']),
            'no_calidad_h' => $h($c['DC']), 'retrabajo_h' => $h($c['MR'])] + _oeeCalc($c);
}
function _oeeJustif(string $cod, ?array $c): array {
    $c ??= OEE_CERO;
    return ['computa' => _motivoFueraNL($cod, $c) === null, 'motivo' => _motivoFueraNL($cod, $c)] + _oeeHoras($c);
}

function _resumenTurno(string $desde, string $hasta, array $turnos, array $codMaqs, ?array &$porMaq = null): array {
    $porMaq = _oeeComponentes($desde, $hasta, $turnos, $codMaqs);
    if (empty($codMaqs)) return ['pnp' => 0.0, 'num_paros' => 0, 'd' => 0.0, 'q' => 0.0, 'r' => 0.0, 'oee' => 0.0, 'uds_ok' => 0,
                                 'maquinas_oee' => 0];
    $s = _oeeSuma($codMaqs, $porMaq);
    $udsOk = array_sum(array_column($porMaq, 'uds_ok'));
    $nOee = count(array_filter($codMaqs, fn($c) => isset($porMaq[$c]) && _motivoFueraNL($c, $porMaq[$c]) === null));
    $o = _oeeCalc($s);
    return ['pnp' => round($s['pnp_seg'] / 3600, 2), 'num_paros' => $s['num_paros'],
            'd' => $o['d'], 'q' => $o['q'], 'r' => $o['r'], 'oee' => $o['oee'] ?? 0.0, 'uds_ok' => $udsOk,
            'maquinas_oee' => $nOee, 'just' => _oeeHoras($s)];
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
 *  - % coste MOD (ingeniería 2026-12-03, sustituye a la eficiencia de mano de obra): ver _semaforoMod.
 *  - PNP en % del tiempo de turno de las máquinas del tipo (menos es mejor): verde ≤ 5,
 *    amarillo 5–10, rojo > 10. Es la pérdida que deja la Disponibilidad en ≥95% / ≥90%,
 *    coherente con los umbrales de OEE.
 * 'mayor' => [verde desde, amarillo desde]; 'menor' => [verde hasta, amarillo hasta].
 */
const SEMAFORO_MATRIZ = [
    'plan_attainment' => ['mayor' => [90.0, 80.0]],
    'oee'             => ['mayor' => [80.0, 70.0]],
    'pnp_pct'         => ['menor' => [5.0, 10.0]],
    // Pastillas del resumen (mode=resumen), mismo criterio (2026-11-24). D = M/(M+PNP) va
    // sobre tiempo en marcha (no de turno): ≥90 / 85, coherente con las franjas del PNP;
    // R como Plan Attainment; Q más exigente (scrap).
    'd'               => ['mayor' => [90.0, 85.0]],
    'r'               => ['mayor' => [90.0, 80.0]],
    'q'               => ['mayor' => [98.0, 95.0]],
];

/**
 * Plan Attainment por máquina con el cálculo de la Night Letter (PlanAttainmentNL, revisión 2026-12-14),
 * memorizado por petición: cod → [plan, attain, prod, plan_attainment, articulos...].
 */
function _paNL(string $desde, string $hasta, array $turnos): array {
    static $memo = [];
    $k = "$desde|$hasta|" . implode(',', $turnos);
    return $memo[$k] ??= PlanAttainmentNL::porMaquina($desde, $hasta, $turnos);
}

/**
 * Plan Attainment (Σattain / Σplan) de las máquinas $codMaqs entre dos jornadas; null si no
 * hay plan. $todas = true → todo el plan de la Night Letter (Total planta). Por Cod_maquina:
 * BT 3.4 IZQDA (DOBL6) y DCHA (DOBL7) por separado, como en la Night Letter.
 */
function _planAttainmentGrupo(string $desde, string $hasta, array $turnos, array $codMaqs, bool $todas): ?float {
    if (!$todas && empty($codMaqs)) return null;
    $plan = $att = 0.0;
    foreach (_paNL($desde, $hasta, $turnos) as $cod => $r) {
        if (!$todas && !in_array($cod, $codMaqs, true)) continue;
        $plan += $r['plan']; $att += $r['attain'];
    }
    return $plan > 0 ? round($att / $plan, 4) : null;
}

/**
 * Indicadores de cada máquina de $codMaqs (cambios OEE 10/12/26 y 11/12/26), con los mismos campos y
 * cálculo que el 'detalle' de la matriz de Planta: Plan Attainment, OEE, % coste MOD y PNP, más la
 * justificación (componentes del OEE y plan por referencia) — revisión 2026-12-14.
 *  - Una entrada por máquina de MAPEX (DOBL6 y DOBL7 por separado, como la Night Letter).
 *  - $porMaq: componentes de _oeeComponentes. $modMaq: ver _modPorMaquina.
 *  - 'computa' = false: la máquina sale en la tabla pero no suma en el OEE del grupo ('motivo').
 */
function _indicadoresPorMaquina(string $desde, string $hasta, array $turnos, array $codMaqs, array $porMaq, array $modMaq, float $horasPeriodo): array {
    $ph = implode(',', array_fill(0, count($codMaqs), '?'));
    $desc = [];
    foreach (fetchAll('mapex', "SELECT Cod_maquina, Desc_maquina FROM cfg_maquina WHERE Cod_maquina IN ($ph)", $codMaqs) as $r)
        $desc[(string)$r['Cod_maquina']] = trim((string)$r['Desc_maquina']);
    $pa = [];
    try { $pa = _paNL($desde, $hasta, $turnos); }
    catch (\Throwable $e) { error_log('oee_revision_turno PA por máquina: ' . $e->getMessage()); }
    $out = [];
    foreach ($codMaqs as $cod) {
        $r = $pa[$cod] ?? null; $c = $porMaq[$cod] ?? null;
        $plan = (float)($r['plan'] ?? 0); $att = (float)($r['attain'] ?? 0);
        if (!_esPlanificada($plan)) continue; // sin plan: no sale en la Reunión (ingeniería 15/12/26)
        $j = _oeeJustif($cod, $c);
        $out[] = _conSemaforo(['maquina' => $desc[$cod] ?? $cod, 'cods' => [$cod],
            'plan' => round($plan), 'attain' => round($att), 'prod' => round((float)($r['prod'] ?? 0)),
            'plan_attainment' => $plan > 0 ? round($att / $plan, 4) : null,
            'oee' => $c && $c['M'] + $c['pnp_seg'] > 0 ? $j['oee'] : null,
            'computa' => $j['computa'], 'motivo' => $j['motivo'],
            'pnp' => round((float)($c['pnp_seg'] ?? 0) / 3600, 2), 'pnp_maquinas' => 1,
            'just' => ['oee' => $j, 'pa' => $r['articulos'] ?? []]] + _modDe([$cod], $modMaq),
            1, $horasPeriodo);
    }
    usort($out, fn($a, $b) => strnatcasecmp($a['maquina'], $b['maquina']));
    return $out;
}

/**
 * % coste MOD (Control coste M. Obra) por máquina, por jornada completa (ver ControlCosteMod::porMaquina).
 * @return array [maquinas: cod → [venta, coste, coste_total, obj_venta], info: estado para la pantalla]
 */
function _modPorMaquina(string $desde, string $hasta, array $turnos): array {
    $mod = null; $error = null; $maq = [];
    try { $mod = ControlCosteMod::porMaquina($desde, $hasta); }
    catch (\Throwable $e) { error_log('oee_revision_turno % MOD: ' . $e->getMessage()); $error = 'No se ha podido calcular el % coste MOD.'; }
    if ($mod) {
        // obj_venta = Σ objetivo × venta con el objetivo propio de cada máquina (o el de su sección),
        // ingeniería 15/12/26.
        foreach ($mod['maquinas'] as $cod => $v)
            $maq[(string)$cod] = ['venta' => $v['venta'], 'coste' => $v['coste'], 'coste_total' => $v['coste_total'], 'obj_venta' => $v['obj_venta']];
    }
    return [$maq, ['disponible' => $mod !== null, 'error' => $error, 'dias' => $mod['dias'] ?? 0,
                   'faltan' => $mod['faltan'] ?? [], 'caducadas' => $mod['caducadas'] ?? [], 'objetivo' => $mod['objetivo'] ?? null,
                   'objetivo_maquina' => $mod['objetivo_maquina'] ?? [],
                   'por_jornada' => count($turnos) < 3, 'tolerancia_amarillo' => MOD_TOLERANCIA_AMARILLO]];
}

/** % coste MOD conjunto de las máquinas $cods (coste con precio ÷ venta) y su objetivo ponderado por venta. */
function _modDe(array $cods, array $modMaq): array {
    $m = ['venta' => 0.0, 'coste' => 0.0, 'coste_total' => 0.0, 'obj_venta' => 0.0];
    foreach ($cods as $cod) if (isset($modMaq[$cod])) foreach ($m as $x => $_) $m[$x] += $modMaq[$cod][$x];
    return ['pct_mod' => $m['venta'] > 0 ? round($m['coste'] / $m['venta'], 4) : null,
            'obj_mod' => $m['venta'] > 0 ? round($m['obj_venta'] / $m['venta'], 4) : null,
            'mod_venta' => round($m['venta'], 2), 'mod_coste' => round($m['coste'], 2),
            'mod_coste_sin_precio' => round($m['coste_total'] - $m['coste'], 2)];
}

/**
 * Máquinas PLANIFICADAS del periodo (ingeniería 15/12/26): con plan > 0 en el Plan Attainment de la
 * Night Letter. Una máquina sin plan no sale en la Reunión de turno (tablas, medias ni tops de causas):
 * su OEE, PNP y % MOD salen de lo que registra MAPEX aunque no tenga plan, y confundían.
 * @return string[] Cod_maquina
 */
function _codsPlanificadas(string $desde, string $hasta, array $turnos): array {
    $out = [];
    foreach (_paNL($desde, $hasta, $turnos) as $cod => $r) if (_esPlanificada($r['plan'] ?? 0)) $out[] = (string)$cod;
    return $out;
}

/** Plan que cuenta como planificada: el mismo redondeo con el que se ve en pantalla (≥ 0,5 uds). */
function _esPlanificada($plan): bool { return round((float)$plan) > 0; }

/** Unidades de la media de las estaciones manuales de Whales con plan ($grupo = '*' → todas). */
function _unidadesWhales(array $whPa, string $grupo): array {
    $u = [];
    foreach ($whPa['grupos'] ?? [] as $g => $w) {
        if ($grupo !== '*' && $g !== $grupo) continue;
        foreach ($w['bloques'] as $b => $v) if (_esPlanificada($v['plan']))
            $u[] = ['nombre' => $b, 'pa' => $v['attain'] / $v['plan'], 'whales' => true];
    }
    return $u;
}

/**
 * Unidad de la media de una máquina planificada: PA, OEE/D/R/Q (null si no suma en la Night Letter:
 * excluida, inactiva o sin 15 min de marcha + PNP), PNP en h (null si su PNP no cuenta: excluida o
 * $pnpOculto) y % coste MOD con su objetivo (null sin venta con precio).
 */
function _unidadMaquina(string $cod, string $nombre, ?array $pa, ?array $c, array $modMaq, bool $pnpOculto = false): array {
    $j = _oeeJustif($cod, $c);
    $suma = $c !== null && $j['computa'] && $j['oee'] !== null;
    $m = _modDe([$cod], $modMaq);
    $plan = (float)($pa['plan'] ?? 0);
    return ['nombre' => $nombre, 'cod' => $cod,
        'pa' => $plan > 0 ? (float)$pa['attain'] / $plan : null,
        'oee' => $suma ? $j['oee'] : null, 'd' => $suma ? $j['d'] : null, 'r' => $suma ? $j['r'] : null, 'q' => $suma ? $j['q'] : null,
        // Sin marcha ni paros: «—» en su fila, así que tampoco entra en la media del PNP.
        'pnp_h' => ($pnpOculto || OeeNL::excluida($cod) || $c === null || (float)$c['M'] + (float)$c['pnp_seg'] <= 0) ? null : (float)$c['pnp_seg'] / 3600,
        'num_paros' => (int)($c['num_paros'] ?? 0),
        'pct_mod' => $m['pct_mod'], 'obj_mod' => $m['obj_mod']];
}

/**
 * Media de la Reunión de turno (ingeniería 15/12/26): cada indicador de una sección o de la planta es
 * la media simple de sus máquinas planificadas, Σ indicador ÷ nº de máquinas. Las que no tienen ese
 * indicador (sin marcha, fuera de la Night Letter, sin venta…) quedan fuera del divisor de ESE
 * indicador; el Plan Attainment lo tienen todas (una planificada sin fabricar cuenta 0 %).
 * Ya no es Σ atendido ÷ Σ planificado ni el OEE de las sumas de la Night Letter.
 * 'pnp' = PNP medio por máquina (h); su % del tiempo de turno se calcula con 1 máquina.
 * @param array $u unidades de _unidadMaquina (o de una estación manual de Whales: solo 'pa')
 */
function _mediaPlanificadas(array $u): array {
    $med = function (string $k) use ($u): array {
        $v = [];
        foreach ($u as $x) if (isset($x[$k]) && $x[$k] !== null) $v[] = (float)$x[$k];
        return [$v ? array_sum($v) / count($v) : null, count($v)];
    };
    [$pa, $nPa] = $med('pa'); [$oee, $nOee] = $med('oee'); [$d] = $med('d'); [$r] = $med('r'); [$q] = $med('q');
    [$pnp, $nPnp] = $med('pnp_h'); [$mod, $nMod] = $med('pct_mod'); [$obj] = $med('obj_mod');
    $r4 = fn($v) => $v === null ? null : round($v, 4);
    return ['plan_attainment' => $r4($pa), 'oee' => $r4($oee), 'd' => $r4($d), 'r' => $r4($r), 'q' => $r4($q),
        'pnp' => $pnp === null ? null : round($pnp, 2), 'pct_mod' => $r4($mod), 'obj_mod' => $r4($obj),
        'num_paros' => array_sum(array_map(fn($x) => (int)($x['num_paros'] ?? 0), $u)),
        'media' => ['n_pa' => $nPa, 'n_oee' => $nOee, 'n_pnp' => $nPnp, 'n_mod' => $nMod,
            'maquinas' => array_map(fn($x) => ['nombre' => $x['nombre'], 'whales' => !empty($x['whales']), 'pa' => $r4($x['pa'] ?? null), 'oee' => $r4($x['oee'] ?? null),
                'pnp' => isset($x['pnp_h']) ? round($x['pnp_h'], 2) : null, 'pct_mod' => $r4($x['pct_mod'] ?? null)], $u)]];
}

/** Añade plan_attainment, pnp_pct y semaforo a un bloque del resumen (turno o media_7d). */
function _resumenConSemaforo(array $b, ?float $pa, int $nMaq, float $horasTurno): array {
    $b['plan_attainment'] = $pa;
    $b['pnp_pct'] = ($b['pnp'] !== null && $nMaq > 0 && $horasTurno > 0) ? round((float)$b['pnp'] / ($nMaq * $horasTurno), 4) : null;
    $b['semaforo'] = [];
    foreach (['plan_attainment', 'oee', 'd', 'r', 'q', 'pnp_pct'] as $k) $b['semaforo'][$k] = _semaforo($k, $b[$k] ?? null);
    return $b;
}

/** Grupos de la matriz con el PNP oculto: Auxiliares no está conectado a MAPEX y su PNP no está validado (ingeniería 2026-12-03). */
const MATRIZ_PNP_OCULTO = ['AUXILIARES'];
/** Puntos de % por encima del objetivo de coste MOD que aún son amarillo. */
const MOD_TOLERANCIA_AMARILLO = 0.02;

/**
 * Semáforo del % coste MOD (menos es mejor) frente al objetivo de la fila (SEC02/SEC09 de Control
 * coste M. Obra, ponderado por venta si la fila mezcla secciones; decisión del usuario 2026-12-03):
 * verde ≤ objetivo, amarillo hasta objetivo + 2 puntos, rojo por encima. En % con 1 decimal.
 */
function _semaforoMod(?float $pct, ?float $obj): ?string {
    if ($pct === null || $obj === null) return null;
    $v = round($pct * 100, 1); $o = round($obj * 100, 1);
    return $v <= $o ? 'verde' : ($v <= round(($obj + MOD_TOLERANCIA_AMARILLO) * 100, 1) ? 'amarillo' : 'rojo');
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
    $f['semaforo']['pct_mod'] = _semaforoMod($f['pct_mod'] ?? null, $f['obj_mod'] ?? null);
    return $f;
}

/**
 * Tabla de la vista Planta: por tipo de máquina MAPEX y Total planta →
 *  - plan_attainment: cálculo de la Night Letter (PlanAttainmentNL, revisión 2026-12-14),
 *    Σattain / Σplan de las máquinas del tipo; Troquelados y Auxiliares suman además sus
 *    estaciones manuales de Whales (_whalesPlanAttainment, ingeniería 2026-12-03). 'pa_mapex' = sin
 *    Whales (lo que mide la Night Letter).
 *  - oee / pnp: criterio de la Night Letter (_oeeCalc, NL_EXCLUIDAS, > 15 min), PNP sin CERRADA.
 *    El PNP de MATRIZ_PNP_OCULTO (Auxiliares) no se muestra ni suma en el Total.
 *  - pct_mod: % coste MOD de Control coste M. Obra (coste MOD con precio ÷ venta) de las máquinas
 *    visibles de la fila (sin las excluidas de la Reunión), por jornada completa (no se puede separar por turno); obj_mod =
 *    objetivo SEC02/SEC09 ponderado por venta. Sustituye (2026-12-03) a la eficiencia de mano de
 *    obra (horas teóricas Sage ÷ reales), que ya no se calcula aquí.
 * Cada fila lleva 'pastilla': el grupo de la Reunión de turno que abre al hacer clic.
 */
function _matrizPlanta(string $desde, string $hasta, array $turnos): array {
    $maqs = fetchAll('mapex', "
        SELECT m.Cod_maquina, m.Desc_maquina, m.Activo, m.Id_tipomaquina, t.Desc_tipomaquina
        FROM cfg_maquina m LEFT JOIN cfg_tipomaquina t ON t.Id_tipomaquina = m.Id_tipomaquina");
    $codsTipo = [];     // tipo → [cod => true] (solo máquinas activas, igual que el resto de la pestaña)
    $nombreTipo = [];   // tipo → descripción
    $pastillasTipo = []; // tipo → [grupo de la Reunión de turno => true]
    $todasActivas = [];
    $descDe = [];       // cod → Desc_maquina (detalle por máquina de cada fila)
    $tipoDe = []; // cod → Id_tipomaquina (también respaldo del estándar de M.O. en máquinas gemelas)
    foreach ($maqs as $m) {
        $cod = (string)$m['Cod_maquina']; $desc = trim((string)($m['Desc_maquina'] ?? ''));
        if ($m['Id_tipomaquina'] === null) continue;
        $tp = (int)$m['Id_tipomaquina'];
        $tipoDe[$cod] = $tp;
        $descDe[$cod] = $desc;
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
    // Componentes de OEE por máquina (criterio Night Letter, ver _oeeCalc), una sola consulta.
    $comp = _oeeComponentes($desde, $hasta, $turnos, null);

    // % coste MOD por máquina; cada fila (y el Total) suma solo SUS máquinas visibles ($cods): las
    // excluidas de la Reunión (CTM) y las del tipo duplicado no cuentan, igual que en OEE y PNP
    // (revisión 2026-12-03).
    [$modMaq, $modInfo] = _modPorMaquina($desde, $hasta, $turnos);

    // Plan Attainment de las estaciones manuales (Whales): se suma a Troquelados, Auxiliares y Total.
    $whPa = _whalesPlanAttainment($desde, $hasta, $turnos);

    // Plan Attainment por máquina (Cod_maquina), cálculo de la Night Letter.
    $paMaq = [];
    foreach (_paNL($desde, $hasta, $turnos) as $cod => $r)
        $paMaq[(string)$cod] = ['plan' => (float)$r['plan'], 'attain' => (float)$r['attain'], 'prod' => (float)$r['prod']];

    // PNP oculto (MATRIZ_PNP_OCULTO): sus máquinas no suman PNP en su fila ni en el Total.
    $sinPnp = [];
    foreach (MATRIZ_PLANTA_GRUPOS as $g) if (in_array($g['clave'], MATRIZ_PNP_OCULTO, true))
        foreach ($g['tipos'] as $tp) foreach (array_keys($codsTipo[$tp] ?? []) as $cod) $sinPnp[$cod] = true;

    // $codsPa (opcional): limita el Plan Attainment a esas máquinas (detalle por máquina).
    // OEE y PNP solo con las máquinas que cuenta la Night Letter (_motivoFueraNL / NL_EXCLUIDAS).
    $calc = function (array $cods, ?array $tipos, ?string $grupoWh, ?array $codsPa = null) use ($comp, $paMaq, $tipoDe, $modMaq, $whPa, $sinPnp): array {
        $s = _oeeSuma($cods, $comp);
        $pnp = 0.0; $nPnp = 0;
        foreach ($cods as $cod) {
            if (isset($sinPnp[$cod]) || in_array($cod, NL_EXCLUIDAS, true)) continue;
            $pnp += $comp[$cod]['pnp_seg'] ?? 0.0; $nPnp++;
        }
        $plan = $att = $prod = 0.0;
        foreach ($paMaq as $cod => $v) {
            if ($tipos !== null && !in_array($tipoDe[$cod] ?? null, $tipos, true)) continue;
            if ($codsPa !== null && !in_array((string)$cod, $codsPa, true)) continue;
            $plan += $v['plan']; $att += $v['attain']; $prod += $v['prod'];
        }
        $planMapex = $plan; $attMapex = $att;
        // Estaciones manuales (Whales): las del grupo, o todas en el Total planta.
        $wh = null;
        foreach ($whPa['grupos'] as $g => $w) {
            if ($grupoWh !== '*' && $g !== $grupoWh) continue;
            $plan += $w['plan']; $att += $w['attain'];
            $wh ??= ['plan' => 0.0, 'attain' => 0.0, 'bloques' => []];
            $wh['plan'] += $w['plan']; $wh['attain'] += $w['attain'];
            foreach ($w['bloques'] as $b => $v) $wh['bloques'][$b] = ['plan' => round($v['plan']), 'attain' => round($v['attain']), 'ok' => round($v['ok'])];
        }
        if ($wh) { $wh['plan'] = round($wh['plan']); $wh['attain'] = round($wh['attain']); }
        $o = _oeeCalc($s);
        return [
            'plan_attainment' => $plan > 0 ? round($att / $plan, 4) : null,
            // Solo máquinas MAPEX (lo que mide la Night Letter), sin las estaciones manuales de Whales.
            'pa_mapex' => $planMapex > 0 ? round($attMapex / $planMapex, 4) : null,
            'plan' => round($plan), 'attain' => round($att), 'prod' => round($prod), 'whales_pa' => $wh,
            'oee' => $o['oee'], 'd' => $o['d'], 'r' => $o['r'], 'q' => $o['q'], 'just_oee' => _oeeHoras($s),
            'plan_mapex' => round($planMapex), 'attain_mapex' => round($attMapex),
            'pnp' => $nPnp > 0 ? round($pnp / 3600, 2) : null, 'pnp_maquinas' => $nPnp,
        ] + _modDe($cods, $modMaq); // % coste MOD de las máquinas de la fila (o de todas las visibles en el Total)
    };

    $grupos = MATRIZ_PLANTA_GRUPOS;
    $listados = array_merge(...array_column($grupos, 'tipos'));
    // Tipos no listados → fila propia al final, SALVO los que repiten el nombre de una fila
    // existente (ingeniería 2026-12-03: la 2.ª fila «Troquelados» de 2 máquinas no está vinculada
    // a nada: OEE 0 % y PNP sin producción). Esas máquinas salen también del Total planta.
    $etiquetas = array_map(fn($g) => mb_strtoupper($g['etiqueta'], 'UTF-8'), $grupos);
    $duplicadas = [];
    foreach (array_keys($codsTipo) as $tp) {
        if (in_array($tp, $listados, true)) continue;
        if (in_array(mb_strtoupper($nombreTipo[$tp], 'UTF-8'), $etiquetas, true)) {
            foreach (array_keys($codsTipo[$tp]) as $cod) { $duplicadas[] = $cod; unset($todasActivas[$cod]); }
            continue;
        }
        $ps = array_keys($pastillasTipo[$tp] ?? []);
        $grupos[] = ['clave' => "TIPO_$tp", 'etiqueta' => $nombreTipo[$tp], 'tipos' => [$tp], 'pastilla' => count($ps) === 1 ? $ps[0] : null];
    }
    // Tiempo de referencia del % PNP: horas de los turnos × jornadas del periodo.
    $dias = count(_diasRango($desde, $hasta));
    $horasTurno = _horasTurnos($turnos);
    $horasPeriodo = $horasTurno * $dias;
    // Detalle por máquina de cada fila (cambios OEE 10/12/26: al desplegar una sección, los indicadores
    // de cada máquina). Una entrada por máquina de MAPEX (DOBL6 y DOBL7 por separado, como la Night
    // Letter); las máquinas del tipo con plan pero fuera de la tabla (inactivas/excluidas) también
    // salen, porque su plan ya suma en la fila. 'just' = componentes del cálculo (revisión 2026-12-14).
    $paNL = _paNL($desde, $hasta, $turnos);
    $detalleMaquinas = function (array $cods, array $tipos) use ($calc, $descDe, $paMaq, $tipoDe, $horasPeriodo, $comp, $paNL): array {
        $lista = array_fill_keys($cods, true);
        foreach ($paMaq as $cod => $v) if (in_array($tipoDe[$cod] ?? null, $tipos, true)) $lista[(string)$cod] = true;
        $out = [];
        foreach (array_keys($lista) as $cod) {
            $cod = (string)$cod;
            if (!_esPlanificada($paMaq[$cod]['plan'] ?? 0)) continue; // sin plan: no sale (ingeniería 15/12/26)
            $c = $calc([$cod], $tipos, null, [$cod]);
            $j = _oeeJustif($cod, $comp[$cod] ?? null);
            if (isset($comp[$cod]) && $comp[$cod]['M'] + $comp[$cod]['pnp_seg'] > 0) foreach (['oee', 'd', 'r', 'q'] as $k) $c[$k] = $j[$k]; // OEE propio aunque no sume
            $out[] = _conSemaforo(['etiqueta' => $descDe[$cod] ?? $cod, 'cods' => [$cod], 'con_plan' => isset($paMaq[$cod]),
                'computa' => $j['computa'], 'motivo' => $j['motivo'],
                'pnp' => round(($comp[$cod]['pnp_seg'] ?? 0) / 3600, 2),
                'just' => ['oee' => $j, 'pa' => $paNL[$cod]['articulos'] ?? []]] + $c,
                1, $horasPeriodo);
        }
        usort($out, fn($a, $b) => strnatcasecmp($a['etiqueta'], $b['etiqueta']));
        return $out;
    };
    // Valores de cada fila y del Total = media de sus máquinas planificadas (ingeniería 15/12/26, ver
    // _mediaPlanificadas); en Troquelados/Auxiliares cada estación manual de Whales con plan cuenta como
    // una más (solo en el Plan Attainment). Σ plan / Σ atendido y pa_mapex (Night Letter) se mantienen
    // como información.
    $unidadesFila = function (array $detalle, ?string $grupoWh, bool $pnpOculto) use ($comp, $paMaq, $modMaq, $whPa, $sinPnp, $descDe): array {
        $u = [];
        foreach ($detalle as $m) {
            $cod = $m['cods'][0];
            $u[] = _unidadMaquina($cod, $descDe[$cod] ?? $cod, $paMaq[$cod] ?? null, $comp[$cod] ?? null, $modMaq, $pnpOculto || isset($sinPnp[$cod]));
        }
        if ($grupoWh !== null) $u = array_merge($u, _unidadesWhales($whPa, $grupoWh));
        return $u;
    };
    $sustituir = function (array $c, array $media, array $u) use ($modMaq): array {
        foreach (['plan_attainment', 'oee', 'd', 'r', 'q', 'pnp', 'pct_mod', 'obj_mod', 'media'] as $k) $c[$k] = $media[$k];
        $c['pnp_maquinas'] = $media['media']['n_pnp'];
        // Venta y coste MOD (tooltip) solo de las planificadas.
        $mp = _modDe(array_values(array_filter(array_map(fn($x) => $x['cod'] ?? null, $u))), $modMaq);
        foreach (['mod_venta', 'mod_coste', 'mod_coste_sin_precio'] as $k) $c[$k] = $mp[$k];
        return $c;
    };
    $filas = []; $todasU = [];
    foreach ($grupos as $g) {
        $cods = [];
        foreach ($g['tipos'] as $tp) $cods = array_merge($cods, array_keys($codsTipo[$tp] ?? []));
        if (empty($cods) && empty($g['whales']) && !isset(WHALES_FUENTES_GRUPO[$g['clave']])) continue;
        $tiposNombres = array_values(array_filter(array_map(fn($tp) => $nombreTipo[$tp] ?? null, $g['tipos'])));
        $grupoWh = isset(WHALES_FUENTES_GRUPO[$g['clave']]) ? $g['clave'] : null;
        $oculto = in_array($g['clave'], MATRIZ_PNP_OCULTO, true);
        $det = $detalleMaquinas($cods, $g['tipos']);
        $u = $unidadesFila($det, $grupoWh, $oculto);
        if (!$u) continue; // sección sin nada planificado: no sale (ingeniería 15/12/26)
        $todasU = array_merge($todasU, $u);
        $c = $sustituir($calc($cods, $g['tipos'], $grupoWh), _mediaPlanificadas($u), $u);
        $filas[] = _conSemaforo(['grupo' => $g['clave'], 'etiqueta' => $g['etiqueta'], 'pastilla' => $g['pastilla'],
                    'maquinas' => count($det), 'tipos' => $tiposNombres, 'whales' => $g['whales'] ?? null,
                    'pnp_oculto' => $oculto, 'detalle' => $det] + $c, 1, $horasPeriodo);
    }
    // Estaciones Whales de grupos sin fila propia: también cuentan en el Total, como antes.
    $conFila = array_column($filas, 'grupo');
    foreach (array_keys($whPa['grupos'] ?? []) as $gw) if (!in_array($gw, $conFila, true)) $todasU = array_merge($todasU, _unidadesWhales($whPa, $gw));
    $c = $sustituir($calc(array_keys($todasActivas), null, '*'), _mediaPlanificadas($todasU), $todasU);
    $total = _conSemaforo(['grupo' => 'TOTAL', 'etiqueta' => 'Total planta', 'maquinas_total' => count($todasActivas),
        'maquinas' => count(array_filter($todasU, fn($x) => empty($x['whales'])))] + $c, 1, $horasPeriodo);
    $excluidas = _maquinasExcluidasReunion();
    if ($duplicadas) {
        foreach ($maqs as $m) if (in_array((string)$m['Cod_maquina'], $duplicadas, true))
            $excluidas[] = ['cod' => (string)$m['Cod_maquina'], 'desc' => trim((string)$m['Desc_maquina']),
                            'motivo' => 'tipo «' . trim((string)($m['Desc_tipomaquina'] ?? '')) . '» repetido y sin vincular'];
    }
    return ['filas' => $filas, 'total' => $total, 'horas_turno' => round($horasTurno, 2),
            'dias' => $dias, 'semaforo_umbrales' => SEMAFORO_MATRIZ, 'excluidas' => $excluidas,
            'mod' => $modInfo,
            'whales_error' => $whPa['error']];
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

    if ($mode === 'gantt') {
        // Una sola jornada (la pantalla lo restringe); se usa la jornada 'desde'.
        if ($desde !== $hasta) jsonError('El Gantt plan vs real es de una sola jornada.');
        // Sin JSON_NUMERIC_CHECK (jsonOk): las referencias son claves de texto y pueden llevar ceros a la izquierda.
        echo json_encode(['ok' => true, 'data' => _ganttPlanReal($grupo, $desde, $turnos)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mode === 'matriz_planta') {
        jsonOk(_matrizPlanta($desde, $hasta, $turnos));
    }

    $codMaqs = _codMaquinasDeGrupoTurno($grupo);
    // Tops de causas: solo máquinas planificadas en el periodo (ingeniería 15/12/26).
    if (in_array($mode, ['top_pnp_causas', 'top_rendimiento_causas'], true)) {
        try { $codMaqs = array_values(array_intersect($codMaqs, _codsPlanificadas($desde, $hasta, $turnos))); }
        catch (\Throwable $e) { error_log('oee_revision_turno tops sin plan: ' . $e->getMessage()); } // sin plan legible: sin filtrar
    }

    if ($mode === 'resumen') {
        $turnoRes = _resumenTurno($desde, $hasta, $turnos, $codMaqs, $acumMaq);
        // Comparativa (_periodoComparativo): 1 jornada → 7 días que acaban en ella; periodo →
        // mes previo o mismo tramo semanas atrás. PNP = suma de la comparativa escalada a la duración del periodo
        // (1 jornada: media diaria de 7 días, como antes); D/Q/R/OEE como cociente de las
        // sumas (media ponderada), no media de cocientes. La clave sigue siendo 'media_7d'.
        $cmp = _periodoComparativo($desde, $hasta);
        $fecha7dDesde = $cmp['desde']; $fecha7dHasta = $cmp['hasta'];
        // Mismo cálculo (Night Letter) que el periodo; PNP escalado a la duración del periodo.
        $media7d = _resumenTurno($fecha7dDesde, $fecha7dHasta, $turnos, $codMaqs, $acum7);
        // Plan Attainment del grupo y semáforo (SEMAFORO_MATRIZ). PNP en % del tiempo de turno
        // de las máquinas del grupo; la media de 7 días ya es PNP diario medio.
        // PNP en % de horas de turno × jornadas del periodo (la comparativa ya está escalada).
        $horasTurno = _horasTurnos($turnos);
        $horasPeriodo = $horasTurno * $dias;
        // Máquinas de referencia del % PNP: las del grupo que cuenta la Night Letter.
        $nMaq = count(array_diff($codMaqs, NL_EXCLUIDAS));
        $todas = $grupo === 'PLANTA';
        // Pastillas = media de las máquinas planificadas del grupo (ingeniería 15/12/26), en el periodo
        // y en la comparativa (cada uno con SUS planificadas). En PLANTA, todo el plan de la Night Letter.
        // % coste MOD por máquina del periodo (también para la tabla por máquina); en PLANTA no se usa.
        $modMaq = []; $modInfo = null;
        if (!$todas && $codMaqs) [$modMaq, $modInfo] = _modPorMaquina($desde, $hasta, $turnos);
        $descM = [];
        foreach (fetchAll('mapex', 'SELECT Cod_maquina, Desc_maquina FROM cfg_maquina') as $r) $descM[(string)$r['Cod_maquina']] = trim((string)$r['Desc_maquina']);
        $mediaDe = function (string $d0, string $d1, array $comp, array $modM) use ($turnos, $codMaqs, $todas, $descM, $grupo): array {
            $u = [];
            try { $paP = _paNL($d0, $d1, $turnos); } catch (\Throwable $e) { $paP = []; }
            foreach ($paP as $cod => $r) {
                $cod = (string)$cod;
                if (!_esPlanificada($r['plan']) || (!$todas && !in_array($cod, $codMaqs, true))) continue;
                $u[] = _unidadMaquina($cod, $descM[$cod] ?? $cod, $r, $comp[$cod] ?? null, $modM,
                    $todas && strpos($cod, 'AUX') === 0); // PNP de Auxiliares oculto, como en la matriz
            }
            // Estaciones manuales de Whales con plan: cuentan como en la matriz (solo PA).
            if ($todas || isset(WHALES_FUENTES_GRUPO[$grupo])) {
                try { $u = array_merge($u, _unidadesWhales(_whalesPlanAttainment($d0, $d1, $turnos), $todas ? '*' : $grupo)); }
                catch (\Throwable $e) { error_log('oee_revision_turno resumen Whales: ' . $e->getMessage()); }
            }
            return _mediaPlanificadas($u);
        };
        $med = $mediaDe($desde, $hasta, $acumMaq, $modMaq);
        $med7 = $mediaDe($fecha7dDesde, $fecha7dHasta, $acum7, []);
        $pa = $med['plan_attainment']; $pa7 = $med7['plan_attainment'];
        foreach (['oee', 'd', 'r', 'q', 'pnp', 'num_paros', 'media', 'pct_mod', 'obj_mod'] as $k) { $turnoRes[$k] = $med[$k]; $media7d[$k] = $med7[$k]; }
        if ($media7d['pnp'] !== null) $media7d['pnp'] = round($media7d['pnp'] / $cmp['dias'] * $dias, 2);
        $turnoRes['maquinas_oee'] = $med['media']['n_oee'];
        $nMaq = 1; // pnp ya es la media por máquina
        // Indicadores por máquina del grupo (cambios OEE 10/12/26): Plan Attainment, OEE, % coste MOD y PNP.
        $paMaquinas = [];
        if (!$todas && $codMaqs) {
            $paMaquinas = _indicadoresPorMaquina($desde, $hasta, $turnos, $codMaqs, $acumMaq, $modMaq, $horasPeriodo);
        }
        // Justificación del Plan Attainment del grupo: Σ plan y Σ atendido de sus máquinas (Night Letter).
        $paTot = ['plan' => 0.0, 'attain' => 0.0, 'prod' => 0.0, 'maquinas' => 0];
        try {
            foreach (_paNL($desde, $hasta, $turnos) as $cod => $r) {
                if (!_esPlanificada($r['plan']) || (!$todas && !in_array((string)$cod, $codMaqs, true))) continue;
                $paTot['plan'] += $r['plan']; $paTot['attain'] += $r['attain']; $paTot['prod'] += $r['prod']; $paTot['maquinas']++;
            }
        } catch (\Throwable $e) { /* sin plan */ }
        $paTot = array_map(fn($v) => round($v), $paTot);
        jsonOk(['pa_maquinas' => $paMaquinas, 'mod' => $modInfo, 'semaforo_umbrales' => SEMAFORO_MATRIZ, 'pa_total' => $paTot,
                'turno' => _resumenConSemaforo($turnoRes, $pa, $nMaq, $horasPeriodo),
                'media_7d' => _resumenConSemaforo($media7d, $pa7, $nMaq, $horasPeriodo),
                'comparativa' => $cmp, 'fecha_desde' => $desde, 'fecha_hasta' => $hasta, 'dias' => $dias,
                'maquinas' => $med['media']['n_pnp'], 'horas_turno' => round($horasTurno, 2)]);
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
