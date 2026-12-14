<?php
/**
 * Export OEE Unificado a XLSX.
 *
 * Hojas (solo se generan las que tienen datos según el estado de drill):
 *   1) OEE por Sección                         (siempre)
 *   2) Evolución OEE                            (siempre)
 *   3) Detalle por máquina (OFs + Refs)         (si detalle_cod_maquina)
 *   4) Desglose D/R/C/OEE de sección            (si seccion)
 *   5) Métrica por máquina                       (si seccion + metrica)
 *   6) Motivos Pareto                            (si seccion + metrica)
 *   7) Motivo seleccionado (por máquina + hora)  (si seccion + metrica + motivo)
 *
 * Cada hoja arranca con dos filas de contexto (rango + filtros) y la fila 4
 * lleva la tabla de encabezados.
 *
 * Parámetros:
 *   fecha_desde, fecha_hasta, turnos (CSV), seccion (opt), metrica (opt),
 *   cod_maquina (opt — filtro de motivos por máquina dentro del drill),
 *   motivo (opt), motivo_cod_maquina (opt), detalle_cod_maquina (opt)
 *   modo (jornada|rango) y, en modo rango, desde_dt/hasta_dt ('YYYY-MM-DD HH:MM', hasta exclusivo):
 *   ver resolverRango en includes/helpers.php. Sin `modo`, salida idéntica a la histórica (jornada).
 *
 * Filtro temporal: el "día" es la jornada laboral (22:30 → 22:30, ver JORNADA_INICIO). En modo rango
 * las consultas sobre his_prod/his_prod_paro recortan por Fecha_ini; las de F_his_ct (que solo agregan
 * por jornada completa) se usan tal cual si el rango está alineado a jornadas y, si no, las magnitudes
 * se recalculan desde tablas base con OeeHorario (fila "Rango efectivo" avisa: cifras recalculadas).
 *
 * D/R/C/OEE con el criterio de la Night Letter de QlikView (lib/OeeNL.php), las mismas cifras que
 * la pantalla (api/oee_unificado.php):
 *   D = ΣM / Σ(M + PNP);  R = Σ(M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO) / Σ(M + PPERF + PCALIDAD)
 *   C = ΣM_OK_TEO / ΣDCALIDAD;  OEE = D × R × C   (recálculo OeeHorario: MR = 0, DC = MOT + PC)
 * Los totales (GLOBAL, secciones, cada punto de la evolución) solo suman las máquinas que cuenta la
 * Night Letter (OeeNL::cuenta, umbral por máquina dentro de cada total/bucket); las tablas por
 * máquina siguen mostrando todas.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';
require_once __DIR__ . '/../lib/OeeNL.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

function _secExport(?string $desc): ?string {
    if ($desc === null) return null;
    return PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT[$desc] ?? null;
}

// [D, R, C, OEE] en % (2 decimales) + M_Teo, con las fórmulas de la Night Letter (lib/OeeNL.php).
function _calcDRCExport(float $M, float $MT, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
                        float $MR = 0.0, ?float $DC = null): array {
    $p = OeeNL::calcPct($M, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC);
    return [$p['disponibilidad'], $p['rendimiento'], $p['calidad'], $p['oee'], (int)$MT];
}

/**
 * Suma por bucket de la evolución con el criterio de la Night Letter: $filas vienen por bucket y
 * máquina (bucket_start, cod_maquina, M, MOT, MOKT, PPERF, PCALIDAD, PNP y opcionalmente MR/DC) y
 * solo suman las máquinas que OeeNL::cuenta en ese bucket. Devuelve filas por bucket ordenadas.
 */
function _exportEvolucionSumaNL(array $filas): array {
    $porMaq = [];
    foreach ($filas as $r) {
        $b   = substr((string)$r['bucket_start'], 0, 10);
        $cod = trim((string)$r['cod_maquina']);
        $k   = $b . '|' . $cod;
        if (!isset($porMaq[$k])) $porMaq[$k] = ['bucket_start' => $b, 'cod' => $cod, 'M' => 0.0, 'MOT' => 0.0, 'MOKT' => 0.0,
                                               'PPERF' => 0.0, 'PCALIDAD' => 0.0, 'PNP' => 0.0, 'MR' => 0.0, 'DC' => 0.0];
        $MOT = (float)$r['MOT']; $PC = (float)$r['PCALIDAD'];
        $MR  = isset($r['MR']) ? (float)$r['MR'] : 0.0;
        $porMaq[$k]['M']        += (float)$r['M'];
        $porMaq[$k]['MOT']      += $MOT;
        $porMaq[$k]['MOKT']     += (float)$r['MOKT'];
        $porMaq[$k]['PPERF']    += (float)$r['PPERF'];
        $porMaq[$k]['PCALIDAD'] += $PC;
        $porMaq[$k]['PNP']      += (float)$r['PNP'];
        $porMaq[$k]['MR']       += $MR;
        $porMaq[$k]['DC']       += isset($r['DC']) ? (float)$r['DC'] : $MOT + $PC + $MR;
    }
    $acc = [];
    foreach ($porMaq as $m) {
        $b = $m['bucket_start'];
        // El bucket aparece aunque ninguna máquina cuente (como antes, con 0 %).
        if (!isset($acc[$b])) $acc[$b] = ['bucket_start' => $b, 'M' => 0.0, 'MOT' => 0.0, 'MOKT' => 0.0,
                                         'PPERF' => 0.0, 'PCALIDAD' => 0.0, 'PNP' => 0.0, 'MR' => 0.0, 'DC' => 0.0];
        if (!OeeNL::cuenta($m['cod'], $m['M'], $m['PNP'])) continue;
        foreach (['M', 'MOT', 'MOKT', 'PPERF', 'PCALIDAD', 'PNP', 'MR', 'DC'] as $c) $acc[$b][$c] += $m[$c];
    }
    ksort($acc);
    return array_values($acc);
}

function styleHeader($ws, string $range): void {
    // Antes era rojo oscuro (8C181A / 6D1214). Lo dejamos en el mismo azul
    // que usa la app para títulos y bloques: tono "marina" coherente con
    // el resto de pantallas. Si quieres un azul aún más claro, sube el LRV.
    $ws->getStyle($range)->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFFFF'));
    $ws->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2D4D7A');
    $ws->getStyle($range)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $ws->getStyle($range)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('1A2D4A');
}

function autoWidth($ws, int $colCount): void {
    for ($i = 1; $i <= $colCount; $i++) {
        $ws->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
    }
}

/**
 * Desglose Motivo → Máquina → Referencia (horas de paro) para Disponibilidad/OEE.
 * Atribuye los segundos de paro al producto que la máquina fabricaba (his_prod_paro →
 * his_fase → his_of → cfg_producto). Devuelve un árbol:
 *   [ motivo => [ maquina => [ {referencia, horas}, ... ] ] ]
 */
function _exportMotivoMaqRef(string $fdesde, string $fhasta, array $turnos, array $codMaqs, ?array $rango = null): array {
    if (empty($codMaqs)) return [];
    // Modo rango → paros por hpp.Fecha_ini en [desde_dt, hasta_dt); modo jornada / sin $rango → Dia_productivo (histórico).
    [$fSql, $fParams] = ($rango !== null)
        ? filtroJornadaOrRango('hp.Dia_productivo', 'hpp.Fecha_ini', $rango)
        : ["CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ?", [$fdesde, $fhasta]];
    $where = [
        $fSql,
        "cp.Cod_paro <> 11",
        "hpp.Fecha_fin IS NOT NULL",
    ];
    $params = $fParams;
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "ct.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }
    $codMaqs = array_values($codMaqs);
    $ph = implode(',', array_fill(0, count($codMaqs), '?'));
    $where[] = "mq.Cod_maquina IN ($ph)";
    $params = array_merge($params, $codMaqs);

    $sql = "
        SELECT cp.Desc_paro       AS motivo,
               mq.Desc_maquina    AS maquina,
               prod.Cod_producto  AS cod_ref,
               MAX(prod.Desc_producto) AS desc_ref,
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
        GROUP BY cp.Desc_paro, mq.Desc_maquina, prod.Cod_producto
        HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
        ORDER BY cp.Desc_paro, mq.Desc_maquina, segundos DESC
    ";
    $rows = fetchAll('mapex', $sql, $params);
    $out = [];
    foreach ($rows as $r) {
        $mot = (string)$r['motivo'];
        $maq = (string)($r['maquina'] ?: '—');
        $ref = (string)($r['desc_ref'] ?: ($r['cod_ref'] ?: '(sin referencia)'));
        $out[$mot][$maq][] = ['referencia' => $ref, 'horas' => round(((int)$r['segundos']) / 3600, 2)];
    }
    return $out;
}

/**
 * Evolución OEE en modo rango NO alineado a jornadas. F_his_ct solo agrega por jornada completa,
 * así que las magnitudes se recalculan desde his_prod/his_prod_paro por jornada y máquina
 * (OeeHorario, recorte por Fecha_ini) y se suman aquí por bucket con el criterio de la Night Letter
 * (_exportEvolucionSumaNL). Devuelve filas con la misma forma que la evolución F_his_ct
 * (bucket_start, M, MOT, MOKT, PPERF, PCALIDAD, PNP, MR, DC) para que el resto de la hoja no cambie. El bucket replica el SQL: DAY = jornada; WEEK = lunes de la semana
 * como DATEADD(WEEK, DATEDIFF(WEEK,0,d),0) (el domingo cae en el lunes SIGUIENTE, peculiaridad
 * de SQL Server); MONTH = día 1 del mes.
 */
function _exportEvolucionRecalculo(array $rango, array $turnos, array $excl, string $gran): array {
    require_once __DIR__ . '/../lib/OeeHorario.php';
    require_once __DIR__ . '/oee_unificado_drill.php_motivos.php';
    $mags = OeeHorario::magnitudesPorClave($rango['fdesde'], $rango['fhasta'], '', '', $turnos, $excl, 'dia_maquina',
                                           [$rango['desde_dt'], $rango['hasta_dt']]);
    // Mismo criterio que la tabla de máquinas: CERRADA fuera del PNP (por jornada y máquina) y sin
    // filas de máquinas cerradas toda la jornada; si no, la Disponibilidad diaria no cuadraría con la
    // de sección/global del mismo export ni con F_his_ct (ver _exportRecalculoSinCerrada).
    $mags = _exportRecalculoSinCerrada($mags, $rango, $turnos, true);
    $acc = [];
    foreach ($mags as $r) {
        $dia = (string)$r['dia'];
        if ($gran === 'DAY') {
            $b = $dia;
        } elseif ($gran === 'WEEK') {
            $ts  = strtotime($dia);
            $dow = (int)date('w', $ts); // 0 = domingo
            $b = date('Y-m-d', $dow === 0 ? strtotime('+1 day', $ts) : strtotime('-' . (($dow + 6) % 7) . ' days', $ts));
        } else {
            $b = substr($dia, 0, 7) . '-01';
        }
        // Por bucket y máquina: el umbral de la Night Letter se evalúa por máquina en cada bucket.
        $acc[] = ['bucket_start' => $b, 'cod_maquina' => $r['cod_maquina'], 'M' => (float)$r['M'],
                  'MOT' => (float)$r['M_OKNOK_TEO'], 'MOKT' => (float)$r['M_OK_TEO'], 'PPERF' => (float)$r['PPERF'],
                  'PCALIDAD' => (float)$r['PCALIDAD'], 'PNP' => (float)$r['PNP']];
    }
    return _exportEvolucionSumaNL($acc);
}

/**
 * Filas 1-2 con título y filtros aplicados. Devuelve la primera fila libre
 * (= 4) para que el caller continúe escribiendo headers + datos.
 *
 * Refleja TODO el estado visible en pantalla: rango efectivo + rango base si
 * había filtro de período transitorio, turnos, horario de los turnos, exclusiones,
 * sección, métrica, modo (Máquina/Referencia), drill por máquina/referencia + sub-drills.
 */
function writeFilterHeader($ws, array $ctx, string $sheetTitle, int $cols): int {
    $rightCol = Coordinate::stringFromColumnIndex(max($cols, 4));

    // Fila 1: título de la hoja
    $ws->setCellValue('A1', "OEE Unificado · $sheetTitle");
    $ws->mergeCells("A1:{$rightCol}1");
    $ws->getStyle('A1')->getFont()->setBold(true)->setSize(13)->getColor()->setRGB('2D4D7A');
    $ws->getStyle('A1')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
    $ws->getRowDimension(1)->setRowHeight(22);

    // Fila 2: filtros aplicados (texto continuo, bien estructurado)
    $parts   = [];
    // Si había filtro de período transitorio, lo destacamos primero
    if (!empty($ctx['periodoLabel'])) {
        $parts[] = '⚠ Filtrado por ' . $ctx['periodoLabel'];
        if (!empty($ctx['rangoBaseDesde'])) {
            $parts[] = 'Rango principal de pantalla: ' . $ctx['rangoBaseDesde'] . ' → ' . $ctx['rangoBaseHasta'];
        }
    } else {
        $parts[] = 'Rango: ' . $ctx['rangoLabel'];
    }
    // Rango efectivo fecha+hora de la búsqueda (jornada 22:30→22:30 o rango continuo), para que el
    // lector sepa qué instantes cubre el dato y si las cifras salen de F_his_ct o de un recálculo.
    if (!empty($ctx['rangoEfectivo'])) $parts[] = 'Rango efectivo: ' . $ctx['rangoEfectivo'];
    $parts[] = 'Turnos: ' . $ctx['turnosLabel'];
    // Horarios reales de los turnos filtrados, para que el lector sepa qué franjas cubre el dato
    if (!empty($ctx['horarioTurnos'])) $parts[] = 'Horario turnos: ' . $ctx['horarioTurnos'];
    if (!empty($ctx['seccion'])) $parts[] = 'Sección: ' . $ctx['seccion'];
    if (!empty($ctx['metrica'])) $parts[] = 'Métrica: ' . $ctx['metricaLabel'];
    if (!empty($ctx['porLabel'])) $parts[] = 'Segmentación: ' . $ctx['porLabel'];
    if (!empty($ctx['maqDrillLabel'])) $parts[] = $ctx['maqDrillTipo'] . ': ' . $ctx['maqDrillLabel'];
    if (!empty($ctx['maqMotivo']))    $parts[] = 'Motivo (drill máquina): ' . $ctx['maqMotivo'];
    if (!empty($ctx['maqMotivoDia'])) $parts[] = 'Día (drill máquina): ' . $ctx['maqMotivoDia'];
    if ($ctx['maqMotivoHora'] !== null && $ctx['maqMotivoHora'] !== '') {
        $parts[] = 'Hora (drill máquina): ' . str_pad((string)$ctx['maqMotivoHora'], 2, '0', STR_PAD_LEFT) . ':00';
    }
    if (!empty($ctx['maqDetalleLabel'])) $parts[] = 'Máquina detalle: ' . $ctx['maqDetalleLabel'];
    if (!empty($ctx['motivo']))  $parts[] = 'Motivo (drill métrica): ' . $ctx['motivo'];
    if (!empty($ctx['motivoMaqLabel'])) $parts[] = 'Filtro máquina motivo: ' . $ctx['motivoMaqLabel'];
    if (!empty($ctx['exclLabel']))      $parts[] = 'Máquinas excluidas: ' . $ctx['exclLabel'];
    $parts[] = 'Exportado: ' . date('d/m/Y H:i');

    $sub = implode('  ·  ', $parts);
    $ws->setCellValue('A2', $sub);
    $ws->mergeCells("A2:{$rightCol}2");
    $ws->getStyle('A2')->getFont()->setSize(10)->getColor()->setRGB('2D4D7A');
    $ws->getStyle('A2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()
        ->setRGB(!empty($ctx['periodoLabel']) ? 'FFF3C4' : 'EEF3F8');
    $ws->getStyle('A2')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
    // Alto según longitud: con wrapText y alto fijo (22/36) el subtítulo, ya largo con la
    // leyenda de horarios, quedaba recortado y el usuario no veía sobre qué franjas filtra.
    // El merge abarca max($cols,4) columnas autosize: en hojas estrechas (2-3 cols) caben
    // ~45 chars/línea; ~12 chars por columna es una estimación conservadora para el resto.
    $charsLinea = max(45, min(100, $cols * 12));
    $lineas = max(!empty($ctx['periodoLabel']) ? 2 : 1, (int)ceil(mb_strlen($sub) / $charsLinea));
    $ws->getRowDimension(2)->setRowHeight(min(8, $lineas) * 14 + 8);

    return 4;
}

/**
 * Genera la "Portada / Resumen del informe" como primera hoja del XLSX.
 *
 * Muestra, en bloques visuales, EXACTAMENTE el estado que el usuario tenía
 * en pantalla en el momento de exportar: filtros principales, filtro
 * transitorio si lo había, drill de sección/métrica/modo, drill por
 * máquina/referencia con sus sub-niveles, y la lista de hojas incluidas.
 */
function _renderPortada($ws, array $ctx): void {
    // Anchos generosos para que sea legible sin ajustar columnas
    $ws->getColumnDimension('A')->setWidth(28);
    // 85 (antes 70): la fila "Horario turnos" con los tres turnos ronda 74 chars y con
    // alto fijo de 20 una segunda línea quedaría oculta.
    $ws->getColumnDimension('B')->setWidth(85);

    // Título grande y vistoso
    $ws->setCellValue('A1', 'INFORME OEE UNIFICADO');
    $ws->mergeCells('A1:B1');
    $ws->getStyle('A1')->getFont()->setBold(true)->setSize(20)->getColor()->setRGB('FFFFFF');
    $ws->getStyle('A1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2D4D7A');
    $ws->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)
        ->setVertical(Alignment::VERTICAL_CENTER);
    $ws->getRowDimension(1)->setRowHeight(36);

    $ws->setCellValue('A2', 'Exportado: ' . date('d/m/Y H:i'));
    $ws->mergeCells('A2:B2');
    $ws->getStyle('A2')->getFont()->setItalic(true)->setSize(10)->getColor()->setRGB('5A6B80');
    $ws->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $ws->getRowDimension(2)->setRowHeight(18);

    $row = 4;

    // ─── Bloque "Filtros principales" ───
    _portadaSeccion($ws, $row, 'FILTROS PRINCIPALES', '2D4D7A');
    $row++;
    if (!empty($ctx['periodoLabel'])) {
        // Front legado (filtro de período transitorio): esta fila se llamaba "Rango efectivo"; se
        // renombra para no duplicar la etiqueta con la fila nueva de rango efectivo fecha+hora.
        _portadaFila($ws, $row++, 'Rango (filtro transitorio)', $ctx['fdesde'] . ' → ' . $ctx['fhasta']);
        _portadaFila($ws, $row++, 'Filtrando por', $ctx['periodoLabel'], 'C45A2C');
        if (!empty($ctx['rangoBaseDesde'])) {
            _portadaFila($ws, $row++, 'Rango principal de pantalla',
                $ctx['rangoBaseDesde'] . ' → ' . $ctx['rangoBaseHasta']);
        }
    } else {
        _portadaFila($ws, $row++, 'Rango', $ctx['rangoLabel']);
    }
    // Rango efectivo fecha+hora (jornada 22:30→22:30 o rango continuo) y método de cálculo.
    if (!empty($ctx['rangoEfectivo'])) {
        _portadaFila($ws, $row++, 'Rango efectivo', $ctx['rangoEfectivo']);
    }
    _portadaFila($ws, $row++, 'Turnos', $ctx['turnosLabel']);
    if (!empty($ctx['horarioTurnos'])) {
        _portadaFila($ws, $row++, 'Horario turnos', $ctx['horarioTurnos']);
    }
    if (!empty($ctx['exclLabel'])) {
        _portadaFila($ws, $row++, 'Máquinas excluidas', $ctx['exclLabel']);
    }
    $row++;

    // ─── Bloque "Drill activo en pantalla" ───
    $hayDrill = !empty($ctx['seccion']) || !empty($ctx['metrica']) || !empty($ctx['maqDrillLabel']);
    if ($hayDrill) {
        _portadaSeccion($ws, $row, 'DRILL ACTIVO EN PANTALLA', '2D4D7A');
        $row++;
        if (!empty($ctx['seccion'])) {
            _portadaFila($ws, $row++, 'Sección', $ctx['seccion']);
        }
        if (!empty($ctx['metrica'])) {
            _portadaFila($ws, $row++, 'Métrica', $ctx['metricaLabel']);
            _portadaFila($ws, $row++, 'Segmentación', $ctx['porLabel'] ?: 'Por Máquina');
        }
        if (!empty($ctx['maqDrillLabel'])) {
            _portadaFila($ws, $row++, $ctx['maqDrillTipo'] . ' seleccionada', $ctx['maqDrillLabel']);
        }
        if (!empty($ctx['maqMotivo'])) {
            _portadaFila($ws, $row++, 'Motivo (drill ' . strtolower($ctx['maqDrillTipo'] ?: 'máquina') . ')', $ctx['maqMotivo']);
        }
        if (!empty($ctx['maqMotivoDia'])) {
            _portadaFila($ws, $row++, 'Día seleccionado', $ctx['maqMotivoDia']);
        }
        if ($ctx['maqMotivoHora'] !== null && $ctx['maqMotivoHora'] !== '') {
            _portadaFila($ws, $row++, 'Hora seleccionada',
                str_pad((string)$ctx['maqMotivoHora'], 2, '0', STR_PAD_LEFT) . ':00');
        }
        if (!empty($ctx['motivo'])) {
            _portadaFila($ws, $row++, 'Motivo (drill métrica)', $ctx['motivo']);
        }
        if (!empty($ctx['motivoMaqLabel'])) {
            _portadaFila($ws, $row++, 'Filtro máquina en motivo', $ctx['motivoMaqLabel']);
        }
        $row++;
    } else {
        _portadaSeccion($ws, $row, 'DRILL ACTIVO EN PANTALLA', '2D4D7A');
        $row++;
        _portadaFila($ws, $row++, '—', 'Vista general (sin drill abierto)');
        $row++;
    }

    // ─── Bloque "Contenido del informe" ───
    _portadaSeccion($ws, $row, 'CONTENIDO DEL INFORME', '2D4D7A');
    $row++;
    $hojas = ['OEE por Sección', 'Evolución OEE'];
    if (!empty($ctx['maqDetalleLabel'])) $hojas[] = 'Detalle máquina';
    if (!empty($ctx['seccion'])) {
        $hojas[] = $ctx['seccion'] . ' D-R-C-OEE';
        if (!empty($ctx['metrica'])) {
            $hojas[] = $ctx['seccion'] . ' - ' . ($ctx['por'] === 'referencia' ? 'Referencias' : 'Máquinas');
            $hojas[] = 'Motivos ' . $ctx['metricaLabel'];
            if (!empty($ctx['motivo'])) $hojas[] = 'Motivo ' . $ctx['motivo'];
        }
    }
    if (!empty($ctx['maqDrillLabel'])) {
        $hojas[] = 'Drill ' . strtolower($ctx['maqDrillTipo']);
    }
    foreach ($hojas as $i => $h) {
        _portadaFila($ws, $row++, 'Hoja ' . ($i + 2), $h);
    }
}

/** Encabezado de bloque dentro de la portada. */
function _portadaSeccion($ws, int $row, string $titulo, string $rgb): void {
    $ws->setCellValue("A$row", $titulo);
    $ws->mergeCells("A$row:B$row");
    $ws->getStyle("A$row")->getFont()->setBold(true)->setSize(11)->getColor()->setRGB('FFFFFF');
    $ws->getStyle("A$row")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);
    $ws->getStyle("A$row")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)
        ->setIndent(1);
    $ws->getRowDimension($row)->setRowHeight(22);
}

/** Fila clave/valor dentro de un bloque. */
function _portadaFila($ws, int $row, string $key, string $value, string $accentRgb = ''): void {
    $ws->setCellValue("A$row", $key);
    $ws->setCellValue("B$row", $value);
    $ws->getStyle("A$row")->getFont()->setBold(true)->getColor()->setRGB('2D4D7A');
    $ws->getStyle("A$row")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F4F7FB');
    $ws->getStyle("A$row")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setIndent(1);
    $ws->getStyle("B$row")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)
        ->setWrapText(true)->setIndent(1);
    if ($accentRgb !== '') {
        $ws->getStyle("B$row")->getFont()->setBold(true)->getColor()->setRGB($accentRgb);
    } else {
        $ws->getStyle("B$row")->getFont()->getColor()->setRGB('1A2D4A');
    }
    $ws->getStyle("A$row:B$row")->getBorders()->getBottom()
        ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('E0E8F0');
    $ws->getRowDimension($row)->setRowHeight(20);
}

try {
    ini_set('memory_limit', '512M');

    // Filtro temporal unificado (modo jornada por defecto / modo rango continuo). $fdesde/$fhasta
    // son siempre las jornadas cubiertas (lo que entienden F_his_ct y Dia_productivo); el rango
    // exacto va en desde_dt/hasta_dt. Sin defaults: fecha_desde/fecha_hasta siguen siendo obligatorias.
    $rango          = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde         = $rango['fdesde'];
    $fhasta         = $rango['fhasta'];
    $seccion        = getParam('seccion');
    // Selección MULTI-SECCIÓN (CSV/array; vacío o TODAS = sin hojas de sección,
    // comportamiento histórico). Las hojas 4-7 se generan por CADA sección.
    $seccionesExport = parseSecciones(['VARILLAS','TROQUELADOS']);
    // grupo=SOLDADORAS: subconjunto de máquinas dentro de VARILLAS.
    $todasSecExport = empty($seccionesExport) && seccionEsTodas();
    $grupoExport = parseGrupoMaquina($seccionesExport, $todasSecExport);
    $metrica        = getParam('metrica');
    $codMaq         = getParam('cod_maquina');             // filtro de máquinas en motivos (drill métrica)
    $codRef         = getParam('cod_referencia');          // drill por referencia (modo Referencia)
    $por            = (string) (getParam('por') ?: 'maquina'); // 'maquina' | 'referencia'
    $maqNombre      = getParam('maq_nombre');              // nombre legible drill máquina/ref
    $maqMotivo      = getParam('maq_motivo');              // motivo activo dentro del drill máquina
    $maqMotivoDia   = getParam('maq_motivo_dia');          // día clicado dentro de motivo drill máquina
    $maqMotivoHora  = getParam('maq_motivo_hora');         // hora clicada
    $motivo         = getParam('motivo');
    $motivoCodMaq   = getParam('motivo_cod_maquina');      // filtro hora-por-máquina
    $detalleCodMaq  = getParam('detalle_cod_maquina');     // detalle por máquina (OFs/Refs)
    $periodoLabel   = getParam('periodo_label');           // texto legible del período transitorio
    $rangoBaseDesde = getParam('rango_base_desde');        // rango original cuando hay filtro transitorio
    $rangoBaseHasta = getParam('rango_base_hasta');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');

    // Turnos ya normalizados a ['M','T','N'] (vacío = todos); se aplican también en modo rango (opcional).
    $turnos = $rango['turnos'];
    $excl   = getListParam('excl');

    // Modo rango con extremos que no coinciden con jornadas completas: F_his_ct no sirve (solo agrega
    // por jornada) y las magnitudes OEE se recalculan desde his_prod/his_prod_paro (OeeHorario).
    $rangoParcial = ($rango['modo'] === 'rango' && !$rango['alineado']);
    if ($rangoParcial) $rango['calculo'] = 'recalculo';
    // Texto de la fila "Rango efectivo" de portada y cabeceras (etiqueta fecha+hora + aviso de cálculo).
    $rangoEfectivo = $rango['etiqueta']
        . ($rango['calculo'] === 'recalculo' ? ' · cifras recalculadas desde tablas base' : '')
        . ($rango['calculo'] === 'jornadas'  ? ' · ampliado a jornadas completas' : '');
    // En modo rango la fila "Rango" muestra los extremos con hora (las jornadas cubiertas engañarían).
    $rangoLabel = $rango['modo'] === 'rango'
        ? substr($rango['desde_dt'], 0, 16) . ' → ' . substr($rango['hasta_dt'], 0, 16)
        : "$fdesde → $fhasta";

    $turnosLabel = empty($turnos) ? 'Todos' : implode(', ', $turnos);
    // Leyenda de horarios de los turnos filtrados (mismo $turnos que filtra el SQL;
    // vacío = los tres). Fuente única: leyendaTurnos() en includes/helpers.php.
    $horarioTurnos = leyendaTurnos($turnos);
    $metricaLabel = $metrica
        ? (['disponibilidad'=>'Disponibilidad','rendimiento'=>'Rendimiento','calidad'=>'Calidad','oee'=>'OEE'][$metrica] ?? $metrica)
        : '';
    $porLabel = $por === 'referencia' ? 'Por Referencia' : 'Por Máquina';

    // Resolver descripción de máquinas para etiquetas de filtros
    $maqDetalleLabel = '';
    if ($detalleCodMaq) {
        $r = fetchAll('mapex', "SELECT TOP 1 Desc_maquina FROM cfg_maquina WHERE Cod_maquina = ?", [$detalleCodMaq]);
        $maqDetalleLabel = $r[0]['Desc_maquina'] ?? $detalleCodMaq;
    }
    $motivoMaqLabel = '';
    if ($motivoCodMaq) {
        $r = fetchAll('mapex', "SELECT TOP 1 Desc_maquina FROM cfg_maquina WHERE Cod_maquina = ?", [$motivoCodMaq]);
        $motivoMaqLabel = $r[0]['Desc_maquina'] ?? $motivoCodMaq;
    }

    // Drill por máquina/referencia (la entidad en la que el usuario ha
    // profundizado tras clicar una barra del drill métrica)
    $maqDrillLabel = '';
    $maqDrillTipo  = '';
    $maqDrillCod   = '';
    if ($por === 'referencia' && $codRef) {
        $maqDrillTipo = 'Referencia';
        $maqDrillCod  = (string)$codRef;
        if ($maqNombre) {
            $maqDrillLabel = (string)$maqNombre;
        } else {
            $r = fetchAll('mapex', "SELECT TOP 1 Desc_producto FROM cfg_producto WHERE Cod_producto = ?", [(string)$codRef]);
            $maqDrillLabel = $r[0]['Desc_producto'] ?? (string)$codRef;
        }
    } elseif ($por !== 'referencia' && $codMaq) {
        $maqDrillTipo = 'Máquina';
        $maqDrillCod  = (string)$codMaq;
        if ($maqNombre) {
            $maqDrillLabel = (string)$maqNombre;
        } else {
            $r = fetchAll('mapex', "SELECT TOP 1 Desc_maquina FROM cfg_maquina WHERE Cod_maquina = ?", [(string)$codMaq]);
            $maqDrillLabel = $r[0]['Desc_maquina'] ?? (string)$codMaq;
        }
    }

    // Etiqueta legible de máquinas excluidas (para cabecera del export)
    $exclLabel = '';
    if (!empty($excl)) {
        $ph = implode(',', array_fill(0, count($excl), '?'));
        $rowsExcl = fetchAll('mapex',
            "SELECT Cod_maquina, Desc_maquina FROM cfg_maquina WHERE Cod_maquina IN ($ph)",
            $excl
        );
        $mapNames = [];
        foreach ($rowsExcl as $rE) $mapNames[$rE['Cod_maquina']] = $rE['Desc_maquina'] ?: $rE['Cod_maquina'];
        $exclLabel = implode(', ', array_map(fn($c) => $mapNames[$c] ?? $c, $excl));
    }

    $ctx = [
        'fdesde'           => $fdesde,
        'fhasta'           => $fhasta,
        'rangoLabel'       => $rangoLabel,
        'rangoEfectivo'    => $rangoEfectivo,
        'turnosLabel'      => $turnosLabel,
        'horarioTurnos'    => $horarioTurnos,
        'seccion'          => $seccion,
        'metrica'          => $metrica,
        'metricaLabel'     => $metricaLabel,
        'por'              => $por,
        'porLabel'         => $metrica ? $porLabel : '',
        'maqDetalleLabel'  => $maqDetalleLabel,
        'maqDrillTipo'     => $maqDrillTipo,
        'maqDrillLabel'    => $maqDrillLabel,
        'maqDrillCod'      => $maqDrillCod,
        'maqMotivo'        => $maqMotivo,
        'maqMotivoDia'     => $maqMotivoDia,
        'maqMotivoHora'    => $maqMotivoHora,
        'motivo'           => $motivo,
        'motivoMaqLabel'   => $motivoMaqLabel,
        'exclLabel'        => $exclLabel,
        'periodoLabel'     => $periodoLabel,
        'rangoBaseDesde'   => $rangoBaseDesde,
        'rangoBaseHasta'   => $rangoBaseHasta,
    ];

    // ───── Fetch base data (mismo SQL que oee_unificado.php) ─────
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
        SELECT oee.WorkGroup AS cod_maquina, mq.Desc_maquina AS maquina,
            SUM(oee.M) AS M, SUM(oee.M_Teo) AS M_Teo,
            SUM(oee.M_OKNOK_TEO) AS M_OKNOK_TEO, SUM(oee.M_OK_TEO) AS M_OK_TEO,
            SUM(oee.PPERF) AS PPERF, SUM(oee.PCALIDAD) AS PCALIDAD, SUM(oee.PNP) AS PNP,
            SUM(oee.M_REPRO_TEO) AS M_REPRO_TEO, SUM(oee.DCALIDAD) AS DCALIDAD
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                      ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        LEFT JOIN cfg_maquina mq ON mq.Cod_maquina = oee.WorkGroup
        WHERE $whereSQL
        GROUP BY oee.WorkGroup, mq.Desc_maquina
        HAVING SUM(oee.M) + SUM(oee.PNP) > 0
    ";
    if ($rangoParcial) {
        require_once __DIR__ . '/../lib/OeeHorario.php';
        require_once __DIR__ . '/oee_unificado_drill.php_motivos.php';
        // Recálculo sobre el rango continuo [desde_dt, hasta_dt) recortando por Fecha_ini; mismas
        // columnas que F_his_ct, así el resto del export no cambia (igual que oee_unificado.php).
        $rows = OeeHorario::magnitudesPorClave($fdesde, $fhasta, '', '', $turnos, $excl, 'maquina',
                                               [$rango['desde_dt'], $rango['hasta_dt']]);
        // OeeHorario vuelca CERRADA en el PNP y lista también las máquinas cerradas todo el tramo,
        // que F_his_ct nunca devuelve (HAVING M+PNP>0): mismo criterio que la pantalla, solo en esta
        // rama para no tocar la ruta F_his_ct (ver _exportRecalculoSinCerrada).
        $rows = _exportRecalculoSinCerrada($rows, $rango, $turnos);
    } else {
        // Modo jornada, o rango alineado a jornadas completas (equivale exactamente a fdesde..fhasta).
        $rows = fetchAll('mapex', $sql, array_merge([$fdesde, $fhasta], $params));
    }

    $globalAcc = ['M'=>0,'MT'=>0,'MOT'=>0,'MOKT'=>0,'PP'=>0,'PC'=>0,'PNP'=>0,'MR'=>0,'DC'=>0];
    $secAcc = [];
    $maqData = [];
    // Suma de una máquina a un acumulador de total (GLOBAL / sección / SOLDADORAS).
    $sumaAcc = function (array &$acc, array $v): void { foreach ($v as $k => $x) $acc[$k] = ($acc[$k] ?? 0) + $x; };
    foreach ($rows as $r) {
        $M=(float)$r['M']; $MT=(float)$r['M_Teo']; $MOT=(float)$r['M_OKNOK_TEO'];
        $MOKT=(float)$r['M_OK_TEO']; $PP=(float)$r['PPERF']; $PC=(float)$r['PCALIDAD']; $PNP=(float)$r['PNP'];
        // Retrabajo y denominador de Calidad (Night Letter); el recálculo OeeHorario no los trae.
        $MR = isset($r['M_REPRO_TEO']) ? (float)$r['M_REPRO_TEO'] : 0.0;
        $DC = isset($r['DCALIDAD'])    ? (float)$r['DCALIDAD']    : $MOT + $PC + $MR;
        // Night Letter: solo suman a los totales las máquinas que cuenta (tabla por máquina: todas).
        $cuentaNL = OeeNL::cuenta(trim((string)$r['cod_maquina']), $M, $PNP);
        $v = ['M'=>$M,'MT'=>$MT,'MOT'=>$MOT,'MOKT'=>$MOKT,'PP'=>$PP,'PC'=>$PC,'PNP'=>$PNP,'MR'=>$MR,'DC'=>$DC];
        $sec = _secExport($r['maquina']);
        $enGrupoSoldadoras = in_array($r['maquina'] ?: '', PlanAttainmentAgg::GRUPO_SOLDADORAS, true);

        // GLOBAL (hoja 2, fila GLOBAL): unión exacta de lo seleccionado — igual criterio que
        // oee_unificado.php. $secAcc, en cambio, acumula TODAS las secciones presentes en los
        // datos (sin filtrar por $seccionesExport): las hojas 4-7 leen luego $secAcc[$seccion]
        // solo para las secciones/grupo marcados, así que no hace falta recortar aquí.
        if ($cuentaNL && PlanAttainmentAgg::maquinaPasaFiltroSeccion($sec, $seccionesExport, $todasSecExport, $r['maquina'] ?: '', $grupoExport)) {
            $sumaAcc($globalAcc, $v);
        }

        // Dentro de su sección real (VARILLAS), una máquina de soldadura solo cuenta si el
        // check Soldadoras está marcado (exclusión tipo Venn): sin él, no debe sumar ni a
        // $secAcc['VARILLAS'] ni a $maqData con esa sección.
        $cuentaEnSuSeccion = !$enGrupoSoldadoras || $grupoExport === 'SOLDADORAS';
        if ($cuentaEnSuSeccion && $cuentaNL) {
            $sKey = $sec ?: 'OTROS';
            if (!isset($secAcc[$sKey])) $secAcc[$sKey] = ['M'=>0,'MT'=>0,'MOT'=>0,'MOKT'=>0,'PP'=>0,'PC'=>0,'PNP'=>0,'MR'=>0,'DC'=>0];
            $sumaAcc($secAcc[$sKey], $v);
        }

        // Acumulado propio del subgrupo Soldadoras (pseudo-sección), para su hoja dedicada
        // cuando ?grupo=SOLDADORAS está activo, independientemente de VARILLAS/TROQUELADOS.
        if ($enGrupoSoldadoras && $cuentaNL) {
            if (!isset($secAcc['SOLDADORAS'])) $secAcc['SOLDADORAS'] = ['M'=>0,'MT'=>0,'MOT'=>0,'MOKT'=>0,'PP'=>0,'PC'=>0,'PNP'=>0,'MR'=>0,'DC'=>0];
            $sumaAcc($secAcc['SOLDADORAS'], $v);
        }

        // $cuentaEnSuSeccion ya decide correctamente también de cara a la hoja SOLDADORAS:
        // si $enGrupoSoldadoras es true, solo es true cuando $grupoExport==='SOLDADORAS', el
        // único caso en que esta máquina debe figurar (su hoja filtra por 'enGrupoSoldadoras',
        // no por 'seccion'). Si Soldadoras no está marcado, no debe aparecer en ningún lado.
        if ($sec && $cuentaEnSuSeccion) {
            $maqData[] = [
                'maquina' => $r['maquina'] ?: $r['cod_maquina'],
                'cod_maquina' => $r['cod_maquina'],
                'seccion' => $sec,
                'enGrupoSoldadoras' => $enGrupoSoldadoras,
                'drc' => _calcDRCExport($M, $MT, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC),
            ];
        }
    }

    // ───── Build Excel ─────
    $book = new Spreadsheet();
    $book->getProperties()
        ->setCreator('KH Plan Attainment')
        ->setTitle('OEE Unificado')
        ->setDescription($rango['modo'] === 'rango' ? 'Exportación OEE · ' . $rangoEfectivo : "Exportación OEE $fdesde a $fhasta");

    // === Hoja 1: PORTADA / RESUMEN DEL INFORME ===
    // Indica al usuario, de un vistazo, exactamente qué información contiene
    // el archivo: filtros, secciones/drills activos en pantalla y lista de hojas.
    $wsCover = $book->getActiveSheet();
    $wsCover->setTitle('Portada');
    _renderPortada($wsCover, $ctx);

    // === Hoja 2: OEE por Sección ===
    $ws = $book->createSheet();
    $ws->setTitle('OEE por Sección');

    $row = writeFilterHeader($ws, $ctx, 'OEE por Sección', 6);

    $headers1 = ['Sección', 'Disponibilidad %', 'Rendimiento %', 'Calidad %', 'OEE %', 'M_Teo (seg)'];
    foreach ($headers1 as $i => $h) $ws->setCellValue([$i+1, $row], $h);
    styleHeader($ws, "A$row:F$row");

    $row++;
    $gDRC = _calcDRCExport($globalAcc['M'],$globalAcc['MT'],$globalAcc['MOT'],$globalAcc['MOKT'],$globalAcc['PP'],$globalAcc['PC'],$globalAcc['PNP'],$globalAcc['MR'],$globalAcc['DC']);
    $ws->setCellValue("A$row", 'GLOBAL');
    for ($i=0;$i<5;$i++) $ws->setCellValue([$i+2,$row], $gDRC[$i]);
    $ws->getStyle("A$row:F$row")->getFont()->setBold(true);
    $row++;

    // SOLDADORAS se lista aquí también cuando el check está activo (subgrupo independiente).
    $filasSeccion = $grupoExport === 'SOLDADORAS' ? ['VARILLAS','TROQUELADOS','SOLDADORAS'] : ['VARILLAS','TROQUELADOS'];
    foreach ($filasSeccion as $sec) {
        if (!isset($secAcc[$sec])) {
            $ws->setCellValue("A$row", $sec);
            for ($i=1;$i<=5;$i++) $ws->setCellValue([$i+1,$row], 0);
        } else {
            $a = $secAcc[$sec];
            $drc = _calcDRCExport($a['M'],$a['MT'],$a['MOT'],$a['MOKT'],$a['PP'],$a['PC'],$a['PNP'],$a['MR'],$a['DC']);
            $ws->setCellValue("A$row", $sec);
            for ($i=0;$i<5;$i++) $ws->setCellValue([$i+2,$row], $drc[$i]);
        }
        $row++;
    }
    autoWidth($ws, 6);

    // === Hoja 2: Evolución OEE ===
    {
        $dias = (new DateTime($fhasta))->diff(new DateTime($fdesde))->days;
        if ($dias <= 90)      $gran = 'DAY';
        elseif ($dias <= 365) $gran = 'WEEK';
        else                  $gran = 'MONTH';
        $bucket = $gran === 'DAY'
            ? "CAST(oee.TimePeriod AS DATE)"
            : ($gran === 'WEEK'
                ? "DATEADD(WEEK,  DATEDIFF(WEEK,  0, oee.TimePeriod), 0)"
                : "DATEADD(MONTH, DATEDIFF(MONTH, 0, oee.TimePeriod), 0)");
        $sqlEv = "
            SELECT $bucket AS bucket_start, oee.WorkGroup AS cod_maquina,
                SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOT,
                SUM(oee.M_OK_TEO) AS MOKT, SUM(oee.PPERF) AS PPERF,
                SUM(oee.PCALIDAD) AS PCALIDAD, SUM(oee.PNP) AS PNP,
                SUM(oee.M_REPRO_TEO) AS MR, SUM(oee.DCALIDAD) AS DC
            FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS',
                          ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
            WHERE $whereSQL
            GROUP BY $bucket, oee.WorkGroup
            ORDER BY $bucket
        ";
        // El eje son jornadas también en modo rango; si el rango no está alineado la serie se
        // recalcula por jornada desde tablas base (F_his_ct no admite días parciales).
        // Por bucket y máquina; cada punto suma solo las máquinas que cuenta la Night Letter en ese bucket.
        $rowsEv = $rangoParcial
            ? _exportEvolucionRecalculo($rango, $turnos, $excl, $gran)
            : _exportEvolucionSumaNL(fetchAll('mapex', $sqlEv, array_merge([$fdesde, $fhasta], $params)));

        $wsEv = $book->createSheet();
        $wsEv->setTitle('Evolución OEE');
        $granLabel = ['DAY'=>'Diaria', 'WEEK'=>'Semanal', 'MONTH'=>'Mensual'][$gran];
        $rowEv = writeFilterHeader($wsEv, $ctx, "Evolución OEE ($granLabel)", 6);

        $headersEv = ['Periodo', 'Disponibilidad %', 'Rendimiento %', 'Calidad %', 'OEE %', 'Fecha inicio'];
        foreach ($headersEv as $i => $h) $wsEv->setCellValue([$i+1, $rowEv], $h);
        styleHeader($wsEv, "A$rowEv:F$rowEv");
        $rowEv++;

        $meses = ['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];
        foreach ($rowsEv as $r) {
            $bDate = substr((string)$r['bucket_start'], 0, 10);
            $drc = _calcDRCExport((float)$r['M'], 0, (float)$r['MOT'], (float)$r['MOKT'], (float)$r['PPERF'], (float)$r['PCALIDAD'], (float)$r['PNP'], (float)$r['MR'], (float)$r['DC']);
            $dt = new DateTime($bDate);
            if ($gran === 'DAY')        $label = $dt->format('d/m');
            elseif ($gran === 'WEEK')   $label = 'S' . $dt->format('W') . ' (' . $dt->format('d/m') . ')';
            else                        $label = $meses[(int)$dt->format('n') - 1] . ' ' . $dt->format('Y');
            $wsEv->setCellValue("A$rowEv", $label);
            $wsEv->setCellValue("B$rowEv", $drc[0]);
            $wsEv->setCellValue("C$rowEv", $drc[1]);
            $wsEv->setCellValue("D$rowEv", $drc[2]);
            $wsEv->setCellValue("E$rowEv", $drc[3]);
            $wsEv->setCellValue("F$rowEv", $bDate);
            $rowEv++;
        }
        autoWidth($wsEv, 6);
    }

    // === Hoja 3: Detalle por máquina (OFs + Refs) ===
    // Si la máquina pedida está excluida globalmente, omitimos la hoja.
    if ($detalleCodMaq && !in_array($detalleCodMaq, $excl, true)) {
        // Modo rango → his_prod por hp.Fecha_ini en [desde_dt, hasta_dt); modo jornada → Dia_productivo (SQL histórico).
        [$fDetSql, $fDetParams] = filtroJornadaOrRango('hp.Dia_productivo', 'hp.Fecha_ini', $rango);
        $whereDet = [
            $fDetSql,
            "mq.Cod_maquina = ?",
        ];
        $paramsDet = array_merge($fDetParams, [$detalleCodMaq]);
        if (!empty($turnos)) {
            $ph = implode(',', array_fill(0, count($turnos), '?'));
            $whereDet[] = "ct.Cod_turno IN ($ph)";
            $paramsDet = array_merge($paramsDet, $turnos);
        }
        $whereDetSQL = implode(' AND ', $whereDet);

        $sqlOfs = "
            SELECT DISTINCT o.Cod_of AS cod_of
            FROM his_prod hp
            INNER JOIN his_fase    fa ON fa.Id_his_fase = hp.Id_his_fase
            INNER JOIN his_of      o  ON o.Id_his_of    = fa.Id_his_of
            INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
            WHERE $whereDetSQL
              AND o.Cod_of IS NOT NULL AND o.Cod_of <> '--'
            ORDER BY o.Cod_of
        ";
        $rowsOfsDet = fetchAll('mapex', $sqlOfs, $paramsDet);

        $sqlRefs = "
            SELECT DISTINCT pr.Cod_producto AS cod_producto, pr.Desc_producto AS desc_producto
            FROM his_prod hp
            INNER JOIN his_fase     fa ON fa.Id_his_fase = hp.Id_his_fase
            INNER JOIN his_of       o  ON o.Id_his_of    = fa.Id_his_of
            INNER JOIN cfg_producto pr ON pr.Id_producto = o.Id_producto
            INNER JOIN cfg_maquina  mq ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno    ct ON ct.Id_turno    = hp.Id_turno
            WHERE $whereDetSQL
              AND pr.Cod_producto IS NOT NULL AND pr.Cod_producto <> '--'
            ORDER BY pr.Desc_producto
        ";
        $rowsRefsDet = fetchAll('mapex', $sqlRefs, $paramsDet);

        $wsDet = $book->createSheet();
        $wsDet->setTitle('Detalle máquina');
        $rowDet = writeFilterHeader($wsDet, $ctx, "Detalle por máquina · $maqDetalleLabel", 3);

        $wsDet->setCellValue("A$rowDet", 'OFs');
        $wsDet->setCellValue("C$rowDet", 'Referencias');
        styleHeader($wsDet, "A$rowDet:A$rowDet");
        styleHeader($wsDet, "C$rowDet:C$rowDet");
        $rowDet++;

        $rowOfs  = $rowDet;
        $rowRefs = $rowDet;
        foreach ($rowsOfsDet as $r) { $wsDet->setCellValue("A$rowOfs", $r['cod_of']); $rowOfs++; }
        foreach ($rowsRefsDet as $r) {
            $wsDet->setCellValue("C$rowRefs", $r['desc_producto'] ?: $r['cod_producto']);
            $rowRefs++;
        }
        autoWidth($wsDet, 3);
    }

    // === Hojas 4-7: drill por sección/métrica/motivo (una tanda por sección) ===
    // Soldadoras es un check independiente (unión): si está marcado, genera su propia
    // tanda de hojas con el nombre 'SOLDADORAS', además de (no en lugar de) las de
    // VARILLAS/TROQUELADOS que estén marcadas.
    $seccionesConSoldadoras = $seccionesExport;
    if ($grupoExport === 'SOLDADORAS' && !in_array('SOLDADORAS', $seccionesConSoldadoras, true)) {
        $seccionesConSoldadoras[] = 'SOLDADORAS';
    }
    foreach ($seccionesConSoldadoras as $seccion) {
        // Cabeceras de filtro de estas hojas: la sección de la tanda actual.
        $ctx['seccion'] = $seccion;
        // Con varias secciones, prefijo VAR/TRO/SOL en títulos de hoja que no llevan
        // la sección, para que no colisionen. Con una sola, títulos históricos.
        $secTag = count($seccionesConSoldadoras) > 1 ? substr($seccion, 0, 3) . ' ' : '';

        // Hoja 4: Desglose D/R/C/OEE de la sección
        $a = $secAcc[$seccion] ?? ['M'=>0,'MT'=>0,'MOT'=>0,'MOKT'=>0,'PP'=>0,'PC'=>0,'PNP'=>0,'MR'=>0,'DC'=>0];
        $drcSec = _calcDRCExport($a['M'],$a['MT'],$a['MOT'],$a['MOKT'],$a['PP'],$a['PC'],$a['PNP'],$a['MR'],$a['DC']);

        $wsSec = $book->createSheet();
        $wsSec->setTitle("$seccion D-R-C-OEE");
        $rowSec = writeFilterHeader($wsSec, $ctx, "$seccion · Desglose D/R/C/OEE", 2);
        $wsSec->setCellValue("A$rowSec", 'Métrica');
        $wsSec->setCellValue("B$rowSec", '%');
        styleHeader($wsSec, "A$rowSec:B$rowSec");
        $rowSec++;
        $wsSec->setCellValue("A$rowSec", 'Disponibilidad'); $wsSec->setCellValue("B$rowSec", $drcSec[0]); $rowSec++;
        $wsSec->setCellValue("A$rowSec", 'Rendimiento');    $wsSec->setCellValue("B$rowSec", $drcSec[1]); $rowSec++;
        $wsSec->setCellValue("A$rowSec", 'Calidad');        $wsSec->setCellValue("B$rowSec", $drcSec[2]); $rowSec++;
        $wsSec->setCellValue("A$rowSec", 'OEE');            $wsSec->setCellValue("B$rowSec", $drcSec[3]); $rowSec++;
        autoWidth($wsSec, 2);

        // Hoja 5: Métrica por máquina (si hay métrica)
        if ($metrica && in_array($metrica, ['disponibilidad','rendimiento','calidad','oee'], true)) {
            $ws2 = $book->createSheet();
            $ws2->setTitle("$seccion - Máquinas");
            $row2 = writeFilterHeader($ws2, $ctx, "$seccion · D/R/C/OEE por máquina", 6);

            $headers2 = ['Máquina', 'Disponibilidad %', 'Rendimiento %', 'Calidad %', 'OEE %', 'M_Teo (seg)'];
            foreach ($headers2 as $i => $h) $ws2->setCellValue([$i+1, $row2], $h);
            styleHeader($ws2, "A$row2:F$row2");
            $row2++;

            $secMaqs = $seccion === 'SOLDADORAS'
                ? array_filter($maqData, fn($m) => $m['enGrupoSoldadoras'])
                : array_filter($maqData, fn($m) => $m['seccion'] === $seccion);
            $metIdx = ['disponibilidad'=>0,'rendimiento'=>1,'calidad'=>2,'oee'=>3][$metrica];
            usort($secMaqs, fn($a,$b) => $a['drc'][$metIdx] <=> $b['drc'][$metIdx]);

            foreach ($secMaqs as $m) {
                $ws2->setCellValue("A$row2", $m['maquina']);
                for ($i=0;$i<5;$i++) $ws2->setCellValue([$i+2,$row2], $m['drc'][$i]);
                $row2++;
            }
            autoWidth($ws2, 6);

            // Hoja 6: Pareto motivos
            $codMaqsSeccion = array_map(fn($m) => $m['cod_maquina'], $secMaqs);

            // Para las hojas cruzadas / agrupadas queremos mostrar TODAS las
            // máquinas configuradas en la sección, incluso si en el periodo
            // no tuvieron producción/paros. Los nombres en
            // PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT a veces coinciden con
            // Cod_maquina y a veces con Desc_maquina (depende de cómo esté
            // dada de alta en MAPEX), así que buscamos en cfg_maquina por
            // las dos columnas para no perder máquinas.
            $nombresSeccionFull = [];
            if ($seccion === 'SOLDADORAS') {
                $nombresSeccionFull = PlanAttainmentAgg::GRUPO_SOLDADORAS;
            } else {
                foreach (PlanAttainmentAgg::MAQUINA_TO_SECCION_EXT as $desc => $sec) {
                    if ($sec !== $seccion) continue;
                    // Exclusión tipo Venn: las máquinas de soldadura solo cuentan dentro de
                    // VARILLAS cuando el check Soldadoras también está marcado.
                    if (in_array($desc, PlanAttainmentAgg::GRUPO_SOLDADORAS, true) && $grupoExport !== 'SOLDADORAS') continue;
                    $nombresSeccionFull[] = $desc;
                }
            }
            $codMaqsSeccionFull = $codMaqsSeccion; // arranque: las que ya conocemos
            if (!empty($nombresSeccionFull)) {
                $phF = implode(',', array_fill(0, count($nombresSeccionFull), '?'));
                $rowsF = fetchAll('mapex',
                    "SELECT Cod_maquina FROM cfg_maquina
                     WHERE Cod_maquina IN ($phF) OR Desc_maquina IN ($phF)",
                    array_merge($nombresSeccionFull, $nombresSeccionFull)
                );
                foreach ($rowsF as $rF) {
                    $c = (string)($rF['Cod_maquina'] ?? '');
                    if ($c !== '' && !in_array($c, $codMaqsSeccionFull, true)
                        && !in_array($c, $excl, true)) {
                        $codMaqsSeccionFull[] = $c;
                    }
                }
            }
            require_once __DIR__ . '/oee_unificado_drill.php_motivos.php';

            $motivos = [];
            if (in_array($metrica, ['disponibilidad','oee'], true)) {
                $motivos = _exportMotivosParos($fdesde, $fhasta, $turnos, $codMaqsSeccion, $codMaq, $rango);
            } elseif ($metrica === 'calidad') {
                $motivos = _exportMotivosCalidad($fdesde, $fhasta, $turnos, $codMaqsSeccion, $codMaq, $rango);
            } elseif ($metrica === 'rendimiento') {
                $motivos = _exportMotivosRendimiento($fdesde, $fhasta, $turnos, $codMaqsSeccion, $codMaq, $fdesde, $fhasta, $rango);
            }

            $ws3 = $book->createSheet();
            $ws3->setTitle("{$secTag}Motivos $metricaLabel");
            $row3 = writeFilterHeader($ws3, $ctx, "Motivos de $metricaLabel · $seccion", 4);

            $isHoras = in_array($metrica, ['disponibilidad','oee','rendimiento'], true);
            $headers3 = ['Motivo', $isHoras ? 'Horas' : 'Unidades', '%', '% Acumulado'];
            foreach ($headers3 as $i => $h) $ws3->setCellValue([$i+1, $row3], $h);
            styleHeader($ws3, "A$row3:D$row3");
            $row3++;

            foreach ($motivos as $m) {
                $ws3->setCellValue("A$row3", $m['motivo']);
                $ws3->setCellValue("B$row3", $isHoras ? ($m['horas'] ?? 0) : ($m['unidades'] ?? 0));
                $ws3->setCellValue("C$row3", $m['pct']);
                $ws3->setCellValue("D$row3", $m['pct_acum']);
                $row3++;
            }
            autoWidth($ws3, 4);

            // ─── Hojas 6b y 6c: tablas cruzadas Motivo × Máquina y
            // Máquina × Motivo. Solo cuando la métrica es disponibilidad u OEE
            // (los motivos de paro vienen de Cod_paro). Para calidad/rendimiento
            // los "motivos" son defectos o referencias y no aplica este cruce.
            if (in_array($metrica, ['disponibilidad','oee'], true)) {
                $cruz = _exportMotivosParosCruzados($fdesde, $fhasta, $turnos, $codMaqsSeccionFull, $rango);

                if (!empty($cruz['motivos']) && !empty($cruz['maquinas'])) {

                    // ----- Hoja: Motivo × Máquina (filas=motivos, cols=máquinas) -----
                    $wsMM = $book->createSheet();
                    $tMM = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '_', "{$secTag}Motivo x Maquina $metricaLabel");
                    if (mb_strlen($tMM) > 31) $tMM = mb_substr($tMM, 0, 31);
                    $wsMM->setTitle($tMM);

                    $colCountMM = 1 + count($cruz['maquinas']) + 1; // Motivo + máquinas + Total
                    $rowMM = writeFilterHeader($wsMM, $ctx, "Motivo × Máquina (horas) · $seccion", $colCountMM);

                    // Cabecera (usamos el nombre visible — Desc_maquina —
                    // para que coincida con lo que el usuario ve en pantalla)
                    $wsMM->setCellValue("A$rowMM", 'Motivo');
                    foreach ($cruz['maquinas'] as $i => $maq) {
                        $wsMM->setCellValue([$i + 2, $rowMM], $cruz['nombres'][$maq] ?? $maq);
                    }
                    $wsMM->setCellValue([$colCountMM, $rowMM], 'Total (h)');
                    $lastColMM = Coordinate::stringFromColumnIndex($colCountMM);
                    styleHeader($wsMM, "A$rowMM:{$lastColMM}$rowMM");
                    $rowMM++;

                    // Datos
                    foreach ($cruz['motivos'] as $mot) {
                        $wsMM->setCellValue("A$rowMM", $mot);
                        foreach ($cruz['maquinas'] as $i => $maq) {
                            $h = $cruz['matriz'][$mot][$maq] ?? 0;
                            if ($h > 0) {
                                $wsMM->setCellValue([$i + 2, $rowMM], $h);
                            }
                        }
                        $wsMM->setCellValue([$colCountMM, $rowMM], $cruz['tot_motivo'][$mot] ?? 0);
                        $rowMM++;
                    }
                    // Fila TOTAL por máquina
                    $wsMM->setCellValue("A$rowMM", 'TOTAL por máquina (h)');
                    foreach ($cruz['maquinas'] as $i => $maq) {
                        $wsMM->setCellValue([$i + 2, $rowMM], $cruz['tot_maq'][$maq] ?? 0);
                    }
                    $wsMM->setCellValue([$colCountMM, $rowMM], $cruz['tot_global'] ?? 0);
                    $wsMM->getStyle("A$rowMM:{$lastColMM}$rowMM")->getFont()->setBold(true);
                    $wsMM->getStyle("A$rowMM:{$lastColMM}$rowMM")->getFill()
                        ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F0F4F8');
                    autoWidth($wsMM, $colCountMM);
                    $wsMM->freezePane('B' . ($rowMM - count($cruz['motivos'])));

                    // ----- Hoja: Máquina × Motivo (filas=máquinas, cols=motivos) -----
                    $wsMxM = $book->createSheet();
                    $tMxM = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '_', "{$secTag}Maquina x Motivo $metricaLabel");
                    if (mb_strlen($tMxM) > 31) $tMxM = mb_substr($tMxM, 0, 31);
                    $wsMxM->setTitle($tMxM);

                    $colCountMxM = 1 + count($cruz['motivos']) + 1; // Máquina + motivos + Total
                    $rowMxM = writeFilterHeader($wsMxM, $ctx, "Máquina × Motivo (horas) · $seccion", $colCountMxM);

                    $wsMxM->setCellValue("A$rowMxM", 'Máquina');
                    foreach ($cruz['motivos'] as $i => $mot) {
                        $wsMxM->setCellValue([$i + 2, $rowMxM], $mot);
                    }
                    $wsMxM->setCellValue([$colCountMxM, $rowMxM], 'Total (h)');
                    $lastColMxM = Coordinate::stringFromColumnIndex($colCountMxM);
                    styleHeader($wsMxM, "A$rowMxM:{$lastColMxM}$rowMxM");
                    $rowMxM++;

                    foreach ($cruz['maquinas'] as $maq) {
                        $wsMxM->setCellValue("A$rowMxM", $cruz['nombres'][$maq] ?? $maq);
                        foreach ($cruz['motivos'] as $i => $mot) {
                            $h = $cruz['matriz'][$mot][$maq] ?? 0;
                            if ($h > 0) {
                                $wsMxM->setCellValue([$i + 2, $rowMxM], $h);
                            }
                        }
                        $wsMxM->setCellValue([$colCountMxM, $rowMxM], $cruz['tot_maq'][$maq] ?? 0);
                        $rowMxM++;
                    }
                    $wsMxM->setCellValue("A$rowMxM", 'TOTAL por motivo (h)');
                    foreach ($cruz['motivos'] as $i => $mot) {
                        $wsMxM->setCellValue([$i + 2, $rowMxM], $cruz['tot_motivo'][$mot] ?? 0);
                    }
                    $wsMxM->setCellValue([$colCountMxM, $rowMxM], $cruz['tot_global'] ?? 0);
                    $wsMxM->getStyle("A$rowMxM:{$lastColMxM}$rowMxM")->getFont()->setBold(true);
                    $wsMxM->getStyle("A$rowMxM:{$lastColMxM}$rowMxM")->getFill()
                        ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F0F4F8');
                    autoWidth($wsMxM, $colCountMxM);
                    $wsMxM->freezePane('B' . ($rowMxM - count($cruz['maquinas'])));

                    // ─── Hoja agrupable: Motivo (padre) → Máquinas (hijas) ───
                    // Cada motivo es una fila resumen. Debajo, sus máquinas
                    // como filas agrupadas (outline level 1) que arrancan
                    // colapsadas: el usuario pulsa el [+] del margen izquierdo
                    // de Excel para desplegarlas.
                    $wsAgM = $book->createSheet();
                    $tAgM = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '_',
                        "{$secTag}Motivos agrupado $metricaLabel");
                    if (mb_strlen($tAgM) > 31) $tAgM = mb_substr($tAgM, 0, 31);
                    $wsAgM->setTitle($tAgM);
                    // Summary arriba del grupo (motivo padre arriba de sus
                    // máquinas) — comportamiento natural en Excel.
                    $wsAgM->getSheetView()->setShowZeros(false);
                    $wsAgM->setShowSummaryBelow(false);

                    $rowAgM = writeFilterHeader($wsAgM, $ctx,
                        "Motivos (desplegable) · $seccion", 4);
                    $headersAgM = ['Motivo / Máquina', 'Horas', '% sobre total', '% sobre motivo'];
                    foreach ($headersAgM as $i => $h) {
                        $wsAgM->setCellValue([$i + 1, $rowAgM], $h);
                    }
                    styleHeader($wsAgM, "A$rowAgM:D$rowAgM");
                    $rowAgM++;

                    $totalGlobalM = $cruz['tot_global'] ?: 0;
                    foreach ($cruz['motivos'] as $mot) {
                        $totMot = $cruz['tot_motivo'][$mot] ?? 0;
                        $pctTot = $totalGlobalM > 0 ? round($totMot / $totalGlobalM * 100, 2) : 0;
                        // Fila padre: motivo
                        $wsAgM->setCellValue("A$rowAgM", $mot);
                        $wsAgM->setCellValue("B$rowAgM", $totMot);
                        $wsAgM->setCellValue("C$rowAgM", $pctTot);
                        $wsAgM->setCellValue("D$rowAgM", 100);
                        $wsAgM->getStyle("A$rowAgM:D$rowAgM")->getFont()->setBold(true);
                        $wsAgM->getStyle("A$rowAgM:D$rowAgM")->getFill()
                            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E7EEF6');
                        $rowAgM++;

                        // Filas hijas: máquinas con horas en este motivo,
                        // ordenadas DESC. Si ninguna, salta el grupo.
                        $detalle = [];
                        foreach ($cruz['maquinas'] as $maq) {
                            $h = $cruz['matriz'][$mot][$maq] ?? 0;
                            if ($h > 0) $detalle[$maq] = $h;
                        }
                        arsort($detalle);
                        foreach ($detalle as $maq => $h) {
                            $pctG = $totalGlobalM > 0 ? round($h / $totalGlobalM * 100, 2) : 0;
                            $pctM = $totMot       > 0 ? round($h / $totMot       * 100, 2) : 0;
                            $nombreMaq = $cruz['nombres'][$maq] ?? $maq;
                            $wsAgM->setCellValue("A$rowAgM", '    ' . $nombreMaq);
                            $wsAgM->setCellValue("B$rowAgM", $h);
                            $wsAgM->setCellValue("C$rowAgM", $pctG);
                            $wsAgM->setCellValue("D$rowAgM", $pctM);
                            // Indentado + agrupado (oculto inicialmente)
                            $wsAgM->getStyle("A$rowAgM")->getFont()->getColor()->setRGB('5A6B80');
                            $wsAgM->getRowDimension($rowAgM)
                                ->setOutlineLevel(1)
                                ->setVisible(false)
                                ->setCollapsed(true);
                            $rowAgM++;
                        }
                    }
                    autoWidth($wsAgM, 4);
                    // Congelamos justo debajo de la fila de cabecera (fila 5)
                    // para que al hacer scroll vertical siga visible.
                    $wsAgM->freezePane('A5');

                    // ─── Hoja agrupable: Máquina (padre) → Motivos (hijos) ───
                    $wsAgMx = $book->createSheet();
                    $tAgMx = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '_',
                        "{$secTag}Maquinas agrupado $metricaLabel");
                    if (mb_strlen($tAgMx) > 31) $tAgMx = mb_substr($tAgMx, 0, 31);
                    $wsAgMx->setTitle($tAgMx);
                    $wsAgMx->getSheetView()->setShowZeros(false);
                    $wsAgMx->setShowSummaryBelow(false);

                    $rowAgMx = writeFilterHeader($wsAgMx, $ctx,
                        "Máquinas (desplegable) · $seccion", 4);
                    $headersAgMx = ['Máquina / Motivo', 'Horas', '% sobre total', '% sobre máquina'];
                    foreach ($headersAgMx as $i => $h) {
                        $wsAgMx->setCellValue([$i + 1, $rowAgMx], $h);
                    }
                    styleHeader($wsAgMx, "A$rowAgMx:D$rowAgMx");
                    $rowAgMx++;

                    // Máquinas ordenadas por total DESC para que las más
                    // problemáticas aparezcan arriba al abrir la hoja.
                    $maqsOrden = $cruz['maquinas'];
                    usort($maqsOrden, fn($a, $b) =>
                        ($cruz['tot_maq'][$b] ?? 0) <=> ($cruz['tot_maq'][$a] ?? 0));

                    foreach ($maqsOrden as $maq) {
                        $totMaq = $cruz['tot_maq'][$maq] ?? 0;
                        $pctTot = $totalGlobalM > 0 ? round($totMaq / $totalGlobalM * 100, 2) : 0;
                        // Fila padre: máquina (nombre visible)
                        $wsAgMx->setCellValue("A$rowAgMx", $cruz['nombres'][$maq] ?? $maq);
                        $wsAgMx->setCellValue("B$rowAgMx", $totMaq);
                        $wsAgMx->setCellValue("C$rowAgMx", $pctTot);
                        $wsAgMx->setCellValue("D$rowAgMx", $totMaq > 0 ? 100 : 0);
                        $wsAgMx->getStyle("A$rowAgMx:D$rowAgMx")->getFont()->setBold(true);
                        $wsAgMx->getStyle("A$rowAgMx:D$rowAgMx")->getFill()
                            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E7EEF6');
                        $rowAgMx++;

                        // Hijos: motivos de paro de esta máquina, DESC
                        $detalle = [];
                        foreach ($cruz['motivos'] as $mot) {
                            $h = $cruz['matriz'][$mot][$maq] ?? 0;
                            if ($h > 0) $detalle[$mot] = $h;
                        }
                        arsort($detalle);
                        foreach ($detalle as $mot => $h) {
                            $pctG = $totalGlobalM > 0 ? round($h / $totalGlobalM * 100, 2) : 0;
                            $pctM = $totMaq       > 0 ? round($h / $totMaq       * 100, 2) : 0;
                            $wsAgMx->setCellValue("A$rowAgMx", '    ' . $mot);
                            $wsAgMx->setCellValue("B$rowAgMx", $h);
                            $wsAgMx->setCellValue("C$rowAgMx", $pctG);
                            $wsAgMx->setCellValue("D$rowAgMx", $pctM);
                            $wsAgMx->getStyle("A$rowAgMx")->getFont()->getColor()->setRGB('5A6B80');
                            $wsAgMx->getRowDimension($rowAgMx)
                                ->setOutlineLevel(1)
                                ->setVisible(false)
                                ->setCollapsed(true);
                            $rowAgMx++;
                        }
                    }
                    autoWidth($wsAgMx, 4);

                    // ─── Hoja: Motivo → Máquina → Referencia (desglose por referencia) ───
                    // Bajo cada motivo, sus máquinas (nivel 1) y, dentro, las
                    // referencias fabricadas durante ese paro con su tiempo (nivel 2).
                    $mmr = _exportMotivoMaqRef($fdesde, $fhasta, $turnos, $codMaqsSeccionFull, $rango);
                    if (!empty($mmr)) {
                        $wsRef = $book->createSheet();
                        $tRef = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '_', "{$secTag}Motivo-Maq-Ref $metricaLabel");
                        if (mb_strlen($tRef) > 31) $tRef = mb_substr($tRef, 0, 31);
                        $wsRef->setTitle($tRef);
                        $wsRef->getSheetView()->setShowZeros(false);
                        $wsRef->setShowSummaryBelow(false);

                        $rowR = writeFilterHeader($wsRef, $ctx, "Motivo → Máquina → Referencia (horas) · $seccion", 3);
                        foreach (['Motivo / Máquina / Referencia', 'Horas', '% sobre motivo'] as $i => $h) {
                            $wsRef->setCellValue([$i + 1, $rowR], $h);
                        }
                        styleHeader($wsRef, "A$rowR:C$rowR");
                        $rowR++;

                        foreach ($mmr as $mot => $maqs) {
                            $totMot = 0.0;
                            foreach ($maqs as $refs) foreach ($refs as $rr) $totMot += $rr['horas'];
                            $totMot = round($totMot, 2);
                            // Fila padre: motivo
                            $wsRef->setCellValue("A$rowR", $mot);
                            $wsRef->setCellValue("B$rowR", $totMot);
                            $wsRef->setCellValue("C$rowR", 100);
                            $wsRef->getStyle("A$rowR:C$rowR")->getFont()->setBold(true);
                            $wsRef->getStyle("A$rowR:C$rowR")->getFill()
                                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E7EEF6');
                            $rowR++;
                            foreach ($maqs as $maq => $refs) {
                                $totMaq = 0.0; foreach ($refs as $rr) $totMaq += $rr['horas']; $totMaq = round($totMaq, 2);
                                // Fila nivel 1: máquina
                                $wsRef->setCellValue("A$rowR", '   ' . $maq);
                                $wsRef->setCellValue("B$rowR", $totMaq);
                                $wsRef->setCellValue("C$rowR", $totMot > 0 ? round($totMaq / $totMot * 100, 2) : 0);
                                $wsRef->getStyle("A$rowR")->getFont()->setBold(true)->getColor()->setRGB('2D4D7A');
                                $wsRef->getRowDimension($rowR)->setOutlineLevel(1)->setVisible(false)->setCollapsed(true);
                                $rowR++;
                                foreach ($refs as $rr) {
                                    // Fila nivel 2: referencia
                                    $wsRef->setCellValue("A$rowR", '         ' . $rr['referencia']);
                                    $wsRef->setCellValue("B$rowR", $rr['horas']);
                                    $wsRef->setCellValue("C$rowR", $totMot > 0 ? round($rr['horas'] / $totMot * 100, 2) : 0);
                                    $wsRef->getStyle("A$rowR")->getFont()->getColor()->setRGB('5A6B80');
                                    $wsRef->getRowDimension($rowR)->setOutlineLevel(2)->setVisible(false)->setCollapsed(true);
                                    $rowR++;
                                }
                            }
                        }
                        autoWidth($wsRef, 3);
                        $wsRef->freezePane('A5');
                    }
                }
            }

            // Hoja 7: Motivo seleccionado (por máquina + por hora)
            if ($motivo) {
                $wsMot = $book->createSheet();
                // Excel: títulos de hoja sin \ / ? * [ ] : y máx 31 chars
                $titleClean = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '_', "{$secTag}Motivo $motivo");
                if (mb_strlen($titleClean) > 31) $titleClean = mb_substr($titleClean, 0, 31);
                $wsMot->setTitle($titleClean);
                $rowM = writeFilterHeader($wsMot, $ctx, "Motivo seleccionado · $motivo · $seccion", 5);

                // Por máquina
                $wsMot->setCellValue("A$rowM", 'POR MÁQUINA');
                $wsMot->getStyle("A$rowM")->getFont()->setBold(true);
                $rowM++;

                $headersMot = ['Máquina', $isHoras ? 'Horas' : 'Unidades', '%'];
                foreach ($headersMot as $i => $h) $wsMot->setCellValue([$i+1, $rowM], $h);
                styleHeader($wsMot, "A$rowM:C$rowM");
                $rowM++;

                // Re-fetch via motivo_drill (las funciones ya están en el require)
                require_once __DIR__ . '/oee_unificado_motivo_drill.php_data.php';
                $detalleMot = _exportMotivoDrillDetalle($fdesde, $fhasta, $turnos, $metrica, $codMaqsSeccion, $motivo, $rango);
                $porHora    = _exportMotivoDrillPorHora($fdesde, $fhasta, $turnos, $metrica, $codMaqsSeccion, $motivo, $motivoCodMaq, $rango);

                foreach ($detalleMot as $d) {
                    $wsMot->setCellValue("A$rowM", $d['maquina']);
                    $wsMot->setCellValue("B$rowM", $isHoras ? ($d['horas'] ?? 0) : ($d['unidades'] ?? 0));
                    $wsMot->setCellValue("C$rowM", $d['pct']);
                    $rowM++;
                }

                // Por hora
                $rowM += 2;
                $hourTitle = 'POR HORA DEL DÍA';
                if ($motivoCodMaq) $hourTitle .= " · $motivoMaqLabel";
                $wsMot->setCellValue("A$rowM", $hourTitle);
                $wsMot->getStyle("A$rowM")->getFont()->setBold(true);
                $rowM++;

                if (!empty($porHora) && !empty($porHora['horas']) && !empty($porHora['maquinas'])) {
                    $headersHora = ['Hora'];
                    foreach ($porHora['maquinas'] as $mq) $headersHora[] = $mq['maquina'];
                    foreach ($headersHora as $i => $h) $wsMot->setCellValue([$i+1, $rowM], $h);
                    $lastCol = Coordinate::stringFromColumnIndex(count($headersHora));
                    styleHeader($wsMot, "A$rowM:{$lastCol}$rowM");
                    $rowM++;

                    foreach ($porHora['horas'] as $hRow) {
                        $wsMot->setCellValue("A$rowM", str_pad((string)$hRow['h'], 2, '0', STR_PAD_LEFT) . ':00');
                        foreach ($porHora['maquinas'] as $i => $mq) {
                            $wsMot->setCellValue([$i+2, $rowM], $hRow[$mq['cod_maquina']] ?? 0);
                        }
                        $rowM++;
                    }
                } else {
                    $wsMot->setCellValue("A$rowM", 'Sin desglose horario disponible');
                    $wsMot->getStyle("A$rowM")->getFont()->setItalic(true);
                }
                autoWidth($wsMot, 6);
            }
        }
    }

    // Output
    $stamp = date('Ymd_His');
    // En modo rango el nombre lleva fecha+hora de los extremos (solo las jornadas cubiertas engañarían).
    $base = $rango['modo'] === 'rango'
        ? 'OEE_Unificado_rango_' . date('Ymd_Hi', strtotime($rango['desde_dt'])) . '_a_' . date('Ymd_Hi', strtotime($rango['hasta_dt'])) . "_{$stamp}"
        : "OEE_Unificado_{$fdesde}_a_{$fhasta}_{$stamp}";
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $base . '.xlsx"');
    header('Cache-Control: no-store');
    $writer = IOFactory::createWriter($book, 'Xlsx');
    $writer->save('php://output');
    exit;

} catch (Throwable $e) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Error al exportar: ' . $e->getMessage()]);
    }
    exit;
}
