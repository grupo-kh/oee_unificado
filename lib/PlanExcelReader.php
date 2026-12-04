<?php
/**
 * Parser de los Excels de Planificación diaria.
 *
 * Replica la lógica de QlikView (transformacion.qvs → Trans_Planificacion):
 *  - Fichero "dd.MM.yyyy.xlsm" contiene plan desde 14:15 del día X a 13:45 del día X+1.
 *  - Hoja "PLANIFICACIÓN":
 *      * Sección superior (rows 4..~350): una fila por (MAQUINA, ORDEN, REFERENCIA, UNIDADES, HORAS)
 *        - Columna A: MAQUINA (solo en la primera fila de cada bloque)
 *        - Columna D: ORDEN (1,2,3... reinicia por máquina)
 *        - Columna F: REFERENCIA (código de artículo)
 *        - Columna I: CANTIDAD DIARIA PREVISTA (unidades planificadas)
 *        - Columna N: HORAS PREVISTAS
 *      * Cross-table (rows ~370+): filas pares = máquina; columnas C..AZ = 48 slots 30 min.
 *        - Valor de celda = ORDEN programado en ese slot para esa máquina (0 o vacío = sin plan).
 *
 * Salida: plan por hora para (fecha_productiva, turno).
 * Convenciones (confirmadas por el usuario 2026-12-03): el fichero X planifica la TARDE de X y la
 * NOCHE y la MAÑANA de la jornada siguiente (X+1); si el día siguiente no tiene planificación
 * (fin de semana, festivo) salta al siguiente día con planificación (PlanAttainmentAgg::archivoPlan).
 *   - fecha_productiva = día de fin del turno (la Noche de X+1 empieza a las 22:30 de X).
 *   - TARDE X   → leer fichero X     (casillas 0-15 del GANT, 14:15-22:15)
 *   - NOCHE X   → leer fichero X-1   (casillas 16-31, 22:15-06:15)
 *   - MAÑANA X  → leer fichero X-1   (casillas 32-47, 06:15-14:15)
 *   - CENTRAL X → leer fichero X-1 (por reloj; no se usa en la Reunión de turno)
 * Cada bloque de 16 casillas se extiende sobre el horario real del turno (BLOQUE_TURNO_15).
 */

class PlanExcelReader
{
    /**
     * Carpeta de los Excel de Planificación diaria.
     * Se configura por entorno (EXCEL_BASE_PATH en `.env`); el repositorio
     * no contiene ninguna ruta real.
     */
    public static function excelBase(): string
    {
        if (function_exists('env')) return (string) env('EXCEL_BASE_PATH', '');
        return (string) (getenv('EXCEL_BASE_PATH') ?: '');
    }
    const CACHE_DIR = __DIR__ . '/../cache/plan_excel';
    const CACHE_PARSED_DIR = __DIR__ . '/../cache/plan_parsed';

    /** Mapeo nombre Excel (schedule o pedidos) → Desc_maquina de cfg_maquina */
    const MAP_EXCEL_TO_DESC = [
        // Schedule names
        'BM30' => 'BM30',
        'BMS31' => 'BMS31',
        'BT 3.2' => 'BT 3.2',
        'BT3.4' => 'BT',
        'BT 3.4' => 'BT',
        'LARGOIKO' => 'LARGOIKO',
        'LECTRA' => 'LECTRA',
        'PRENSA 3D N1' => 'PRENSA 3D N1',
        'PRENSA 3D N2' => 'PRENSA 3D N2',
        'PRENSA 3D N2B' => 'PRENSA 3D N2B',
        'PROEMISA' => 'PROEMISA',
        'PROEMISA B' => 'PROEMISA B',
        'R2105' => 'R2105',
        'R2108' => 'R2108',
        'RAPIDFORM' => 'TBE RAPIDFORM',
        'TBE RAPIDFORM' => 'TBE RAPIDFORM',
        'SYSCO' => 'SYSCO',
        'TB' => 'TURBOBENDER',
        'TBE' => 'TBE30',
        'TBE30' => 'TBE30',
        'TBE35' => 'TBE35',
        'TICE' => 'CELDA K0 TICE',
        'CELDA SOLDADURA' => 'CELDA K0 TICE',
        'CELDA SOLDADURA TICE' => 'CELDA K0 TICE',
        'CELDA F175' => 'F175.FERRARI',
        'CELDA FERRARI' => 'F175.FERRARI',
        'TURBOBENDER' => 'TURBOBENDER',
        'MONTAJE AUTOMATICO' => 'MONTAJE AUTOMATICO',
        'MONTAJE AUTOMÁTICO' => 'MONTAJE AUTOMATICO',
        'GRID K0' => 'GRID K0 K9',
        'KISS' => 'KISS',
        'TRASVASE' => 'AUXI2',
        'FRAME' => 'LARGOIKO',
        'ADHESIVADO' => 'ADHE1',
        'ADHESIVADORA' => 'ADHE1',
        // Nombres cortos del GANT (2026-11-27): sin ellos el GANT no casaba con su bloque de
        // pedidos y TURBOBENDER, F175.FERRARI y el Montaje Automático salían sin plan.
        'ROBOT ACAS' => 'MONTAJE AUTOMATICO',
        'TURBO' => 'TURBOBENDER',
        'FERRARI' => 'F175.FERRARI',
        'CORTE DE SIERRA' => 'SIVE1',
        'SIERRA VERTICAL' => 'SIVE1',
        'ESCOPETA' => 'ESCOPETA',
    ];

    private static function normalize(string $name): string
    {
        return self::normalizeDesc($name);
    }

    /**
     * Versión pública del normalizador de descripciones de máquina, para
     * que otros stores (p. ej. OfsStore) puedan traducir Cod/Desc_maquina
     * de MAPEX al mismo formato que se usa como clave en `pedidos[]` y
     * `schedule[]` del Excel.
     */
    public static function normalizeDesc(string $name): string
    {
        $key = trim($name);
        $up = mb_strtoupper($key, 'UTF-8');
        return self::MAP_EXCEL_TO_DESC[$up] ?? self::MAP_EXCEL_TO_DESC[$key] ?? $key;
    }

    /**
     * Sincroniza el Excel de la fecha indicada desde la carpeta configurada
     * (EXCEL_BASE_PATH) al cache local.
     *
     * Si el planificador deja varios ficheros para la misma fecha (p. ej.
     * "F13057... 27.04.2026.xlsm" y "Copia de F13057... 27.04.2026.xlsm"),
     * elegimos siempre el más reciente por mtime para no servir datos
     * obsoletos. La recopia se dispara si el cache local no existe o si
     * (mtime, tamaño) del origen elegido no coincide con el cache — así
     * detectamos también el caso de "el fichero origen ha cambiado de
     * identidad" (p. ej. se borró la 'Copia de' y queda solo el original).
     */
    public static function ensureLocalCopy(string $fechaDMY): ?string
    {
        if (!is_dir(self::CACHE_DIR)) @mkdir(self::CACHE_DIR, 0777, true);
        $local = self::CACHE_DIR . '/' . $fechaDMY . '.xlsm';
        // Separador portable: en Windows (XAMPP producción) era '\\'; en Linux
        // debe ser '/'. DIRECTORY_SEPARATOR funciona en ambos entornos.
        $candidates = glob(self::excelBase() . DIRECTORY_SEPARATOR . '*' . $fechaDMY . '.xlsm') ?: [];
        // Excluir los ficheros temporales/lock de Excel ("~$nombre.xlsm"): son
        // de pocos bytes y no son libros válidos. Si no se filtran, su mtime
        // (más reciente, porque Excel los toca al abrir) hace que ganen en el
        // orden y se copie un fichero corrupto.
        $candidates = array_values(array_filter(
            $candidates,
            fn($f) => strpos(basename($f), '~$') !== 0
        ));
        if (!$candidates) return file_exists($local) ? $local : null;

        usort($candidates, fn($a, $b) => filemtime($b) <=> filemtime($a));
        $src = $candidates[0];

        $needsCopy = !file_exists($local)
                  || filesize($src)  !== filesize($local)
                  || filemtime($src) >  filemtime($local);
        if ($needsCopy) {
            @copy($src, $local);
            @touch($local, filemtime($src));
        }
        return file_exists($local) ? $local : null;
    }

    /**
     * Devuelve la fecha DMY (dd.MM.yyyy) del Excel a leer para un (fecha_productiva, turno).
     * TARDE X → X, NOCHE X → X-1, MAÑANA X → X-1, CENTRAL X → X-1.
     */
    public static function excelDateForShift(string $fechaYMD, string $turno): string
    {
        $d = new DateTime($fechaYMD);
        if ($turno === 'N' || $turno === 'M' || $turno === 'C') {
            $d->modify('-1 day');
        }
        return $d->format('d.m.Y');
    }

    /** Horas de más (col N frente a las casillas del GANT) que se toleran antes de aplicar el tope por capacidad. */
    const TOPE_HOLGURA_H = 0.5;

    const CACHE_BLOQUES_DIR = __DIR__ . '/../cache/plan_bloques';

    /**
     * "Cantidad diaria prevista" por bloque y referencia de la hoja PLANIFICACIÓN del Excel
     * $fechaDMY: [BLOQUE (col A, en mayúsculas) => [REFERENCIA (col F) => I + J]].
     * Columnas I + J (la cabecera "CANTIDAD DIARIA PREVISTA" está combinada sobre I:J;
     * criterio del usuario 2026-11-24). A diferencia de parseExcel(), no usa la parrilla
     * horaria: es la cantidad del día completo del fichero (14:15 día X → 13:45 día X+1).
     * Devuelve null si no hay Excel para esa fecha. Cache JSON por fichero (mtime).
     */
    public static function cantidadDiariaPorBloque(string $fechaDMY): ?array
    {
        $local = self::ensureLocalCopy($fechaDMY);
        if (!$local) return null;
        if (!is_dir(self::CACHE_BLOQUES_DIR)) @mkdir(self::CACHE_BLOQUES_DIR, 0777, true);
        // _v2 (2026-12-03): lectura hasta la fila 'GANT' (antes se cortaba en la 360, a mitad del bloque AUX6).
        $cacheJson = self::CACHE_BLOQUES_DIR . '/' . $fechaDMY . '_v3.json'; // _v3: sin la fila regla de horas
        if (file_exists($cacheJson) && filemtime($cacheJson) >= filemtime($local)) {
            $c = json_decode(file_get_contents($cacheJson), true);
            if (is_array($c)) return $c;
        }
        require_once __DIR__ . '/../vendor/autoload.php';
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($local);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly(['PLANIFICACIÓN']);
        $s = $reader->load($local)->getSheetByName('PLANIFICACIÓN');
        if (!$s) return null;
        $get = function ($c, $r) use ($s) {
            $cell = $s->getCell("$c$r");
            return $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
        };
        $out = []; $bloque = null;
        // Sección superior (mismo rango que parseExcel); el cross-table empieza en la fila "GANT".
        for ($r = 4; $r <= 450; $r++) {
            $a = $get('A', $r);
            if (is_string($a) && trim($a) !== '') {
                if (mb_strtoupper(trim($a), 'UTF-8') === 'GANT') break;
                $bloque = mb_strtoupper(trim($a), 'UTF-8');
            }
            $srv = self::filaServicio($get, $r);
            if ($srv === 'fin') break;
            if ($srv === 'regla') continue;
            $f = $get('F', $r);
            if ($bloque === null || $f === null || trim((string)$f) === '' || trim((string)$f) === '-') continue;
            $i = $get('I', $r); $j = $get('J', $r);
            $ud = (is_numeric($i) ? (float)$i : 0.0) + (is_numeric($j) ? (float)$j : 0.0);
            if ($ud <= 0) continue;
            $ref = mb_strtoupper(trim((string)$f), 'UTF-8');
            $out[$bloque][$ref] = ($out[$bloque][$ref] ?? 0.0) + $ud;
        }
        @file_put_contents($cacheJson, json_encode($out));
        return $out;
    }

    /**
     * Casillas de 15 min (índice desde las 14:15 del día del fichero) de cada turno en el GANT.
     * El planificador programa cada turno en un BLOQUE de 16 casillas de 30 min (8 h):
     *   T del día X = casillas 0-15 (14:15-22:15), N de X+1 = 16-31 (22:15-06:15),
     *   M de X+1 = 32-47 (06:15-14:15).
     * Lo confirman las fórmulas de la propia hoja (fila de cabecera del GANT): 'Turno Tarde' =
     * IF(C<>0…), 'Turno Noche' = IF(S<>0…), 'Turno Mañana' = IF(AI<>0…), es decir las casillas
     * 0, 16 y 32 (revisión 2026-12-03). Antes se repartía por reloj (cortes 22:30 y 06:00) y
     * la media casilla 22:15-22:30 de la Noche caía en la Tarde (plan falso en turnos sin programar).
     * Las 8 casillas siguientes ('Turno Tarde +1', AY..BF) no se leen: son del fichero siguiente.
     */
    const BLOQUE_TURNO_15 = ['T' => [0, 32], 'N' => [32, 64], 'M' => [64, 96]];
    /** Valor del GANT que marca un cambio de máquina/preparación (leyenda de la hoja), no una orden. */
    const ORDEN_CAMBIO = 99;

    /**
     * ¿Fila de servicio entre los pedidos y el GANT? En los ficheros hasta el 29.10.2026 la fila 365-367
     * trae una regla de horas (A vacía, C=0,5 D=1 E=1,5 F=2…) que se leía como pedido orden 1 ref '2' del
     * último bloque (TBE RAPIDFORM); y la leyenda 'Cambio Máquina al acabar OF' (col. I) marca el final.
     * @return string|null 'regla' (saltar), 'fin' (dejar de leer pedidos) o null.
     */
    private static function filaServicio(callable $get, int $r): ?string
    {
        $i = $get('I', $r);
        if (is_string($i) && stripos($i, 'cambio m') !== false) return 'fin';
        $a = $get('A', $r); $c = $get('C', $r); $f = $get('F', $r);
        if (($a === null || trim((string)$a) === '') && is_numeric($c) && abs((float)$c - 0.5) < 1e-9
            && is_numeric($f) && abs((float)$f - 2.0) < 1e-9) return 'regla';
        return null;
    }

    /** [ini, fin) (timestamps) del horario real del turno que planifica el fichero $dmy. */
    private static function ventanaTurno(string $dmy, string $turno): ?array
    {
        $d = DateTime::createFromFormat('!d.m.Y', $dmy);
        if (!$d) return null;
        $x = $d->format('Y-m-d');
        $x1 = date('Y-m-d', strtotime("$x +1 day"));
        $h = defined('TURNOS_HORARIO') ? TURNOS_HORARIO : [
            'N' => ['ini' => '22:30', 'fin' => '06:00'], 'M' => ['ini' => '06:00', 'fin' => '14:15'], 'T' => ['ini' => '14:15', 'fin' => '22:30']];
        switch ($turno) {
            case 'T': return [strtotime("$x {$h['T']['ini']}:00"), strtotime("$x {$h['T']['fin']}:00")];
            case 'N': return [strtotime("$x {$h['N']['ini']}:00"), strtotime("$x1 {$h['N']['fin']}:00")];
            case 'M': return [strtotime("$x1 {$h['M']['ini']}:00"), strtotime("$x1 {$h['M']['fin']}:00")];
        }
        return null;
    }

    /** Parsea un Excel local y devuelve array plano de planes. Cachea el resultado en JSON. */
    public static function parseExcel(string $localPath, string $fechaDMY): array
    {
        if (!is_dir(self::CACHE_PARSED_DIR)) @mkdir(self::CACHE_PARSED_DIR, 0777, true);
        // _v3 (2026-12-03): pedidos hasta la fila 'GANT' (no hasta la 360 fija) y avisos de lectura.
        // _v4: sin la fila regla de horas de los ficheros antiguos y horas de los avisos por turno.
        $cacheJson = self::CACHE_PARSED_DIR . '/' . $fechaDMY . '_v4.json';
        if (file_exists($cacheJson) && filemtime($cacheJson) >= filemtime($localPath)) {
            $c = json_decode(file_get_contents($cacheJson), true);
            if (is_array($c)) return $c;
        }

        require_once __DIR__ . '/../vendor/autoload.php';
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($localPath);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly(['PLANIFICACIÓN']);
        $wb = $reader->load($localPath);
        $s = $wb->getSheetByName('PLANIFICACIÓN');

        $get = function ($s, $c, $r) {
            $cell = $s->getCell("$c$r");
            return $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
        };

        // === 1) Top section: (MAQUINA, ORDEN, REFERENCIA, UNIDADES, HORAS) ===
        // Claves normalizadas a Desc_maquina de cfg_maquina.
        // Aceptamos entradas con ud=0 y/o h=0 si traen referencia: el
        // planificador a veces deja la referencia ya pegada en col F antes
        // de cuantificar la cantidad/horas, y QV las muestra. Si descartamos
        // estos pedidos, las refs programadas en el cross-table desaparecen
        // de la app porque el cruce orden→pedido no encuentra entrada.
        // Se lee hasta la fila 'GANT' de la col A (antes, hasta la 360 fija: los bloques AUX5/AUX6
        // llegan a la 363 y en ficheros antiguos la 367 trae una regla de horas).
        $pedidos = []; // [maqDesc][orden] = ['ref','ud','h','ud_hora']
        $currentMaq = null;
        $gantRow = null;
        for ($r = 4; $r <= 450; $r++) {
            $a = $get($s, 'A', $r);
            if (is_string($a) && mb_strtoupper(trim($a), 'UTF-8') === 'GANT') { $gantRow = $r; break; }
            $srv = self::filaServicio(fn($c, $rr) => $get($s, $c, $rr), $r);
            if ($srv === 'regla') continue;
            if ($srv === 'fin') { $currentMaq = null; continue; } // hasta la fila GANT ya no hay pedidos
            $d = $get($s, 'D', $r);
            $f = $get($s, 'F', $r);
            if ($a && is_string($a) && strlen(trim($a)) > 0) {
                $currentMaq = self::normalize($a);
            }
            if (!$currentMaq || !is_numeric($d) || !$f) continue;
            $ref = trim((string)$f);
            if ($ref === '' || $ref === '-') continue; // placeholders sin ref real
            $ud = (float)($get($s, 'I', $r) ?? 0);
            $h  = (float)($get($s, 'N', $r) ?? 0);
            if ($ud < 0 || $h < 0) continue;
            $orden = (int)$d;
            $pedidos[$currentMaq][$orden] = [
                'ref' => $ref,
                'ud' => $ud,
                'h' => $h,
                'ud_hora' => $h > 0 ? $ud / $h : 0,
            ];
        }

        // === 2) Cross-table: localizar fila de encabezado (con valor 0.59375 = 14:15 en col C) ===
        $headerRow = null;
        for ($r = $gantRow ?? 300; $r <= 460; $r++) {
            $v = $s->getCell("C$r")->getValue();
            if (is_numeric($v) && abs((float)$v - 0.59375) < 0.0001) {
                $headerRow = $r;
                break;
            }
        }
        // Slots 30 min: columnas C..? (hasta 48 columnas)
        $slotCols = [];
        if ($headerRow) {
            for ($i = 0; $i < 48; $i++) {
                $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 3); // C=3
                $v = $s->getCell("{$col}$headerRow")->getValue();
                if (!is_numeric($v)) break;
                $slotCols[] = ['col' => $col, 'hora_frac' => (float)$v];
            }
        }

        // === 3) Cross-table datos: escanear todas las filas con nombre en col A ===
        $schedule = []; // [maqDesc] = [ordenPor15min..., ...] (96 slots de 15 min)
        if ($headerRow) {
            for ($r = $headerRow + 1; $r <= $headerRow + 200; $r++) {
                $maq = $get($s, 'A', $r);
                if (!$maq || !is_string($maq)) continue;
                $maq = trim($maq);
                if ($maq === '') continue;
                // Parar en las secciones de resumen al final
                if (stripos($maq, 'operari') !== false || stripos($maq, 'máquinas plan') !== false
                    || stripos($maq, 'máquinas plan') !== false || stripos($maq, 'planificadas') !== false) break;
                $maqDesc = self::normalize($maq);
                $row30 = [];
                $any = false;
                foreach ($slotCols as $slot) {
                    $v = $get($s, $slot['col'], $r);
                    $orden = (is_numeric($v) && (int)$v > 0) ? (int)$v : 0;
                    if ($orden > 0) $any = true;
                    $row30[] = $orden;
                }
                if (!$any) continue; // sin programación en esa fila
                // Desdoblar cada 30 min en dos 15 min (duplicar cada entry)
                $row15 = [];
                foreach ($row30 as $o) { $row15[] = $o; $row15[] = $o; }
                // Si ya existía (porque hay filas gemelas para una misma máquina), fusionar
                if (isset($schedule[$maqDesc])) {
                    $combined = [];
                    for ($i = 0; $i < count($row15); $i++) {
                        $a = $schedule[$maqDesc][$i] ?? 0;
                        $b = $row15[$i];
                        $combined[] = $a !== 0 ? $a : $b;
                    }
                    $schedule[$maqDesc] = $combined;
                } else {
                    $schedule[$maqDesc] = $row15;
                }
            }
        }

        // === 4) Avisos de lectura (2026-12-03): lo que el GANT programa y no se puede cuantificar.
        $avisos = [];
        $turnoDe = function (int $i): string { foreach (self::BLOQUE_TURNO_15 as $t => [$a, $b]) if ($i >= $a && $i < $b) return $t; return '?'; };
        foreach ($schedule as $maq => $row) {
            $porOrden = [];
            foreach ($row as $i => $o) if ($o > 0) $porOrden[$o][$turnoDe($i)] = ($porOrden[$o][$turnoDe($i)] ?? 0) + 1;
            foreach ($porOrden as $o => $tt) {
                $h = array_sum($tt) / 4;
                $turnosTxt = implode('', array_keys($tt));
                $hT = array_map(fn($n) => $n / 4, $tt); // horas del GANT en cada turno (T/N/M del fichero)
                if (!isset($pedidos[$maq][$o])) {
                    if ($o === self::ORDEN_CAMBIO) continue; // cambio de máquina: no es una orden
                    $avisos[] = ['tipo' => 'sin_pedido', 'maquina' => $maq, 'orden' => $o, 'horas' => $h, 'horas_turno' => $hT, 'turnos' => $turnosTxt];
                } elseif ($pedidos[$maq][$o]['ud'] <= 0) {
                    $avisos[] = ['tipo' => 'sin_cantidad', 'maquina' => $maq, 'orden' => $o, 'ref' => $pedidos[$maq][$o]['ref'], 'horas' => $h, 'horas_turno' => $hT, 'turnos' => $turnosTxt];
                }
            }
        }
        foreach ($pedidos as $maq => $ords) foreach ($ords as $o => $p) {
            if ($p['ud'] > 0 && !in_array($o, $schedule[$maq] ?? [], true))
                $avisos[] = ['tipo' => 'sin_gantt', 'maquina' => $maq, 'orden' => $o, 'ref' => $p['ref'], 'ud' => $p['ud']];
        }

        $out = [
            'fecha' => $fechaDMY,
            'pedidos' => $pedidos,
            'schedule' => $schedule,
            'avisos' => $avisos,
            'slot_start_frac' => 0.59375, // 14:15
            'slot_size_min' => 15,
        ];
        file_put_contents($cacheJson, json_encode($out));
        return $out;
    }

    /**
     * Dado (fecha_productiva YYYY-MM-DD, turno), devuelve el plan por franja y por máquina/ref.
     * Salida: [ ['maquina'=>'BM30', 'cod_articulo'=>'...', 'hora'=>6, 'ud'=>123.4], ... ]
     *
     * Turnos M/T/N (2026-12-03): solo cuentan las casillas del BLOQUE del turno en el GANT
     * (BLOQUE_TURNO_15) y el bloque de 8 h se extiende proporcionalmente sobre el horario real
     * del turno (T 14:15-22:30, N 22:30-06:00, M 06:00-14:15): así la suma del turno es exactamente
     * la de su bloque y una franja horaria recibe la parte proporcional. Otros turnos ('C'): por reloj.
     * $marcas = true añade filas con 'tipo' para el Gantt: 'cambio' (casilla 99), 'sin_pedido'
     * (orden del GANT sin línea de pedido; cod_articulo = 'orden N') y 'sin_cantidad' (pedido con I vacía).
     */
    public static function getPlanPorHora(string $fechaYMD, string $turno, array $horasSlots, bool $marcas = false): array
    {
        // Aritmética en hora de pared (MAPEX y el Excel no conocen el cambio de hora): con la zona de
        // Madrid la noche del cambio de hora duraría 7,5 h / 9,5 h y las franjas repetidas se solaparían.
        $tz = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            return self::planPorHora($fechaYMD, $turno, $horasSlots, $marcas);
        } finally {
            date_default_timezone_set($tz);
        }
    }

    private static function planPorHora(string $fechaYMD, string $turno, array $horasSlots, bool $marcas): array
    {
        // Determinar fichero Excel
        $dmy = self::excelDateForShift($fechaYMD, $turno);
        $local = self::ensureLocalCopy($dmy);
        if (!$local) return [];
        $data = self::parseExcel($local, $dmy);
        if (!$data || empty($data['schedule'])) return [];

        // Fecha base del Excel (día X cuando empieza a las 14:15)
        $fechaBase = DateTime::createFromFormat('!d.m.Y', $dmy);
        if (!$fechaBase) return [];
        $t0 = strtotime($fechaBase->format('Y-m-d') . ' 14:15:00'); // Slot 0 del Excel = 14:15 del día dmy

        // Casillas que cuentan y su franja real.
        $ventana = isset(self::BLOQUE_TURNO_15[$turno]) ? self::ventanaTurno($dmy, $turno) : null;
        if ($ventana) {
            [$b0, $b1] = self::BLOQUE_TURNO_15[$turno];
            $dur = ($ventana[1] - $ventana[0]) / ($b1 - $b0);
            $ini0 = $ventana[0];
        } else {
            [$b0, $b1] = [0, 96];
            $dur = 900;
            $ini0 = $t0;
        }

        // Para cada (maqDesc, orden), contar slots 15-min en TOTAL (para unidades/período)
        $numSlotsPorMaqOrden = [];
        foreach ($data['schedule'] as $maqDesc => $slots15) {
            foreach ($slots15 as $o) {
                if ($o > 0) $numSlotsPorMaqOrden[$maqDesc][$o] = ($numSlotsPorMaqOrden[$maqDesc][$o] ?? 0) + 1;
            }
        }

        $hs = [];
        foreach ($horasSlots as $x) $hs[] = [strtotime($x['ini']), strtotime($x['fin']), $x['hora']];

        $out = [];
        foreach ($data['schedule'] as $maqDesc => $slots15) {
            for ($idx15 = $b0; $idx15 < $b1; $idx15++) {
                $orden = (int)($slots15[$idx15] ?? 0);
                if ($orden <= 0) continue;
                $a0 = $ini0 + ($idx15 - $b0) * $dur;
                $a1 = $a0 + $dur;
                $ped = $data['pedidos'][$maqDesc][$orden] ?? null;
                if ($ped === null && !$marcas) continue;
                $udPorSlot = 0.0;
                if ($ped !== null) {
                    $numSlots = $numSlotsPorMaqOrden[$maqDesc][$orden] ?? 1;
                    // Tope por capacidad (2026-11-27): a veces col I trae la OF entera (o más
                    // horas que las programadas en la ventana de 24 h) y repartirla entera en
                    // las casillas del GANT daba planes imposibles (BT 3.2 302578F: 21.000 ud en
                    // 11 h a 524 ud/h). Cada slot de 15 min aporta como mucho ud_hora/4 (= I/N/4).
                    // Holgura del redondeo del GANT (2026-12-03, ingeniería): el GANT va en casillas de
                    // 30 min, así que una orden de 1,065 h (Sysco 52116301, 1.920 ud) solo ocupa 1 h y el
                    // tope la dejaba en 1.803. El tope solo actúa si las horas previstas (col N) superan
                    // las del GANT en más de TOPE_HOLGURA_H; si no, se reparte la cantidad entera de col I
                    // entre sus casillas. Cuando actúa es cadencia × horas del GANT, sin sumar la holgura:
                    // sumarla inflaba las órdenes que sí desbordan el GANT (Sysco 52117001: 726 → 908).
                    $udPorSlot = $ped['ud'] / $numSlots;
                    if (($ped['ud_hora'] ?? 0) > 0 && ($ped['h'] ?? 0) > $numSlots / 4 + self::TOPE_HOLGURA_H)
                        $udPorSlot = min($udPorSlot, $ped['ud_hora'] / 4);
                }
                foreach ($hs as [$s0, $s1, $hora]) {
                    $overlap = min($a1, $s1) - max($a0, $s0);
                    if ($overlap <= 0) continue;
                    if ($ped !== null) {
                        $ref = $ped['ref'];
                        $tipo = $marcas && $ped['ud'] <= 0 ? 'sin_cantidad' : null;
                    } else {
                        $tipo = $orden === self::ORDEN_CAMBIO ? 'cambio' : 'sin_pedido';
                        $ref = $tipo === 'cambio' ? 'cambio' : "orden $orden";
                    }
                    $key = $maqDesc . '|' . ($tipo ?? '') . '|' . $ref . '|' . $hora;
                    if (!isset($out[$key])) {
                        $out[$key] = ['maquina' => $maqDesc, 'cod_articulo' => $ref, 'hora' => $hora, 'ud' => 0.0];
                        if ($tipo !== null) $out[$key]['tipo'] = $tipo;
                    }
                    $out[$key]['ud'] += $udPorSlot * ($overlap / $dur);
                }
            }
        }
        return array_values($out);
    }
}
