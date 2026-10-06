<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/MaqMotivoTemporal.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Export XLSX del módulo "Distribución horas por paro" (drillDistribucionParo,
 * oee_unificado_v2.html): una fila por franja horaria (en ORDEN DE JORNADA,
 * empezando a las 22h — ver ordenJornada() en el frontend), una columna por
 * motivo de paro presente en el rango filtrado, y una columna de total por
 * franja. Reutiliza _maqMotPorHoraMotivos (lib/MaqMotivoTemporal.php), la
 * misma función que alimenta el gráfico, para que la hoja cuadre exactamente
 * con lo mostrado en pantalla.
 */
try {
    $rango  = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde = $rango['fdesde'];
    $fhasta = $rango['fhasta'];
    $por    = (string) ($_GET['por'] ?? 'maquina');
    if (!in_array($por, ['maquina', 'referencia'], true)) $por = 'maquina';
    $cod    = $por === 'referencia'
              ? (string) ($_GET['cod_referencia'] ?? '')
              : (string) ($_GET['cod_maquina']    ?? '');
    $nombre       = (string) ($_GET['nombre'] ?? $cod);
    $seccionLabel = (string) ($_GET['seccion_label'] ?? '');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');
    if ($cod === '') jsonError(($por === 'referencia' ? 'cod_referencia' : 'cod_maquina') . ' requerido');

    $turnos = $rango['turnos'];
    $rango['calculo'] = 'exacto';

    // Misma función que usa la gráfica: horas[0..23] en orden NATURAL.
    $horasNatural = _maqMotPorHoraMotivos($fdesde, $fhasta, $turnos, $por, $cod, $rango);

    // Reordenar a orden de JORNADA (22h primero), igual que ordenJornada() del
    // frontend, para que el Excel se lea en el mismo sentido que el gráfico.
    $horas = array_merge(array_slice($horasNatural, 22), array_slice($horasNatural, 0, 22));

    // Motivos presentes en el rango, ordenados por total de horas descendente
    // (mismas columnas y mismo orden que la leyenda de colores del gráfico).
    $totalPorMotivo = [];
    foreach ($horas as $h) {
        foreach ($h['motivos'] as $m) {
            $totalPorMotivo[$m['motivo']] = ($totalPorMotivo[$m['motivo']] ?? 0) + $m['horas'];
        }
    }
    arsort($totalPorMotivo);
    $motivos = array_keys($totalPorMotivo);

    $book = new Spreadsheet();
    $ws = $book->getActiveSheet();
    $ws->setTitle('Distribución horas por paro');

    $nCols  = 2 + count($motivos) + 1; // Franja + Turno + motivos + Total
    $last   = Coordinate::stringFromColumnIndex($nCols);

    // ── Cabecera informativa (máquina/referencia, sección y filtros activos,
    // periodo, turnos + horario, rango efectivo) — mismo patrón que el resto
    // de exports XLSX de la app (ver oee_unificado_matriz2_export.php), para
    // que el fichero se entienda sin tener que volver a la pantalla.
    $porLabel = $por === 'referencia' ? 'Referencia' : 'Máquina';
    $periodoTxt = "$fdesde a $fhasta";
    $re = rangoEfectivoJson($rango);
    $rangoEfectivoTxt = 'Rango efectivo: ' . ($re['etiqueta'] ?? $periodoTxt);

    $ws->setCellValue('A1', 'OEE Unificado · Distribución horas por paro — ' . $porLabel . ': ' . $nombre);
    $ws->mergeCells("A1:{$last}1");
    $ws->setCellValue('A2', "$porLabel: $nombre   ·   Sección: " . ($seccionLabel !== '' ? $seccionLabel : '—') . "   ·   $periodoTxt");
    $ws->mergeCells("A2:{$last}2");
    $ws->setCellValue('A3', 'Turnos: ' . (empty($turnos) ? 'Todos' : implode(', ', $turnos))
        . '   ·   Horario turnos: ' . leyendaTurnos($turnos));
    $ws->mergeCells("A3:{$last}3");
    $ws->setCellValue('A4', $rangoEfectivoTxt);
    $ws->mergeCells("A4:{$last}4");
    $ws->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    $ws->getStyle('A2:A4')->getFont()->setItalic(true)->setSize(10);

    $headerRow = 5; // fila de cabecera de la tabla, justo debajo de las 4 líneas de filtros
    $headers = array_merge(['Franja horaria', 'Turno'], $motivos, ['Total horas']);
    foreach ($headers as $i => $hh) $ws->setCellValue([$i + 1, $headerRow], $hh);
    $ws->getStyle("A{$headerRow}:{$last}{$headerRow}")->getFont()->setBold(true)->setColor(new Color('FFFFFFFF'));
    $ws->getStyle("A{$headerRow}:{$last}{$headerRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2D4D7A');
    $ws->getStyle("A{$headerRow}:{$last}{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $ws->getRowDimension($headerRow)->setRowHeight(20);

    // Mismo criterio de turno por hora que turnoDeHora() del frontend (las
    // franjas de corte 14h/22h se etiquetan con ambos turnos).
    $turnoDeHora = function (int $h): string {
        if ($h === 22) return 'T/N';
        if ($h === 14) return 'M/T';
        if ($h > 22 || $h < 6) return 'N';
        if ($h >= 6 && $h < 14) return 'M';
        return 'T';
    };

    $row = $headerRow + 1;
    $totalesMotivo = array_fill_keys($motivos, 0.0);
    $totalGeneral = 0.0;
    foreach ($horas as $h) {
        $ws->setCellValueExplicit([1, $row], sprintf('%02dh', $h['hora']), DataType::TYPE_STRING);
        $ws->setCellValueExplicit([2, $row], $turnoDeHora($h['hora']), DataType::TYPE_STRING);
        $porMotivo = [];
        foreach ($h['motivos'] as $m) $porMotivo[$m['motivo']] = $m['horas'];
        $totalFila = 0.0;
        foreach ($motivos as $i => $motivo) {
            $v = $porMotivo[$motivo] ?? 0;
            $ws->setCellValue([3 + $i, $row], $v);
            $totalesMotivo[$motivo] += $v;
            $totalFila += $v;
        }
        $ws->setCellValue([3 + count($motivos), $row], round($totalFila, 2));
        $totalGeneral += $totalFila;
        $row++;
    }
    $lastRow = $row - 1;

    // Fila de totales por motivo, al final.
    $ws->setCellValue([1, $row], 'TOTAL');
    $ws->mergeCells([1, $row, 2, $row]);
    foreach ($motivos as $i => $motivo) $ws->setCellValue([3 + $i, $row], round($totalesMotivo[$motivo], 2));
    $ws->setCellValue([3 + count($motivos), $row], round($totalGeneral, 2));
    $ws->getStyle("A$row:{$last}$row")->getFont()->setBold(true);
    $ws->getStyle("A$row:{$last}$row")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EEF1F6');
    $totalsRow = $row;

    if ($lastRow >= $headerRow + 1) {
        $numCol = Coordinate::stringFromColumnIndex(3);
        // Formato de 4 secciones (positivo;negativo;cero;texto): la sección de
        // "cero" queda vacía, así los 0 no se muestran en la hoja (a petición).
        $ws->getStyle("{$numCol}" . ($headerRow + 1) . ":{$last}$totalsRow")
            ->getNumberFormat()->setFormatCode('#,##0.00;-#,##0.00;;');
        $ws->getStyle("A{$headerRow}:{$last}$totalsRow")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('C9D4E3');
    }
    $ws->getColumnDimension('A')->setWidth(14);
    $ws->getColumnDimension('B')->setWidth(8);
    foreach ($motivos as $i => $motivo) $ws->getColumnDimension(Coordinate::stringFromColumnIndex(3 + $i))->setWidth(max(12, min(30, strlen($motivo))));
    $ws->getColumnDimension(Coordinate::stringFromColumnIndex(3 + count($motivos)))->setWidth(14);
    $ws->freezePane('C' . ($headerRow + 1));

    $safeName = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $nombre);
    $fname = 'Distribucion_horas_por_paro_' . $safeName . '.xlsx';
    if (ob_get_length()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Cache-Control: max-age=0');
    IOFactory::createWriter($book, 'Xlsx')->save('php://output');
    exit;
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
