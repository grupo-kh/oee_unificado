<?php
/**
 * Control coste M. Obra (MOD) — sustituye a PLAN_ATTAINMENT/docs/Control_Costes_MOD.xlsx.
 *
 * Réplica fiel del cálculo de la hoja oculta 'Aux_MOD' del Excel, con una diferencia:
 * el volcado "Centro operario agrupado" ya no se pega a mano, se lee de MAPEX con
 * F_HIS_OPERARIO('WORKCENTER','DAY','ACTIVIDAD, PRODUCTOS, OF', …), que devuelve las
 * mismas columnas (Duración = Seg, M, Unidades OK/REPRO, Cod operario, TimePeriod =
 * jornada productiva). El Excel además separaba por movimiento/tramo; el cálculo es aditivo,
 * pero MAPEX redondea la Duración a segundos en cada fila, así que J/K pueden diferir 1-3 s por
 * operario y día frente al volcado fino del Excel (≈ ±0,02 € de coste por día y sección,
 * < 1e-4 personas; la venta coincide al céntimo).
 *
 * Por cada fila del volcado (fecha = jornada, máquina, artículo, operario):
 *   A  tipo fila: PROD = 1, otra actividad = 2.
 *   G  marcha = M si PROD.
 *   H  tiempo del operario = Duración (Seg); en máquinas de ocupación fija = M × ocupación
 *      (solo PROD); sin artículo ('' o '--') = 0.
 *   J  horas fichadas del operario ese día = Σ H (día|operario); K = parte de ocupación fija.
 *   L  horas pagadas: J < mín → J; J ≤ umbral extra → jornada (horas/día); si no
 *      máx(jornada, mín(J, máximo imputable)).
 *   M  horas MOD imputadas = H en ocupación fija; si no H × máx(0, L − K) / (J − K).
 *   N  uds = OK + REPRO (solo PROD).   O  precio de venta del artículo.
 *   P  venta = N × O.   Q  coste = M/3600 × coste hora.   R  coste con precio = Q si O > 0.
 * Sección: % MOD = Σ R / Σ P; desviación = % − objetivo;
 * personas de más/menos = (Σ R − objetivo × Σ P) / coste por día ÷ días (máx. N por semana).
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Db.php';

final class ControlCosteMod
{
    const SECCIONES = ['SEC09', 'SEC02'];
    const CACHE_DIR = __DIR__ . '/../cache/control_mod';
    const RANGO_MAX_DIAS = 93;
    const FECHA_MIN = '2024-01-01'; // antes no hay datos útiles: evita barridos de MAPEX con fechas absurdas

    /** Valores de la hoja 'Parámetros' del Excel (2026-12-01). */
    const PARAM_DEFECTO = [
        'objetivo'          => ['SEC02' => 0.124, 'SEC09' => 0.107],
        'coste_dia'         => 155,
        'horas_dia'         => 8,
        'min_horas_jornada' => 6,
        'horas_extra_desde' => 8.5,
        'max_horas_dia'     => 12,
        'dias_lab_semana'   => 5,
        'maquinas_sec02'    => ['TERM1', 'TERM2', 'TERM2B', 'AUX2'],
        'ocupacion_fija'    => ['AUX2' => 0.25],
    ];

    // ------------------------------------------------------------------ parámetros

    public static function parametros(): array
    {
        $row = Db::pgFetchOne('SELECT data, updated_at FROM oee_control_mod_param WHERE id = 1');
        $raw = $row ? (json_decode($row['data'], true) ?: []) : [];
        // Reemplazo por clave de primer nivel (las listas se toman enteras, no se mezclan).
        $p = self::normalizar(array_replace(self::PARAM_DEFECTO, array_intersect_key($raw, self::PARAM_DEFECTO)));
        $p['coste_hora'] = $p['horas_dia'] > 0 ? $p['coste_dia'] / $p['horas_dia'] : 0;
        $p['actualizado'] = $row['updated_at'] ?? null;
        return $p;
    }

    /** Valida y guarda; lanza InvalidArgumentException con un mensaje legible. */
    public static function guardarParametros(array $in): array
    {
        $p = self::normalizar(array_replace(self::PARAM_DEFECTO, array_intersect_key($in, self::PARAM_DEFECTO)));
        foreach (self::SECCIONES as $s) {
            if ($p['objetivo'][$s] <= 0 || $p['objetivo'][$s] >= 1) throw new InvalidArgumentException("El objetivo de la $s debe estar entre 0 % y 100 %.");
        }
        if ($p['coste_dia'] <= 0) throw new InvalidArgumentException('El coste por día y operario debe ser mayor que 0.');
        if ($p['horas_dia'] <= 0 || $p['horas_dia'] > 24) throw new InvalidArgumentException('Las horas por día deben estar entre 0 y 24.');
        if (!($p['min_horas_jornada'] <= $p['horas_extra_desde'] && $p['horas_extra_desde'] <= $p['max_horas_dia'] && $p['max_horas_dia'] <= 24))
            throw new InvalidArgumentException('Debe cumplirse: horas mínimas ≤ horas extra desde ≤ máximo imputable ≤ 24.');
        if ($p['dias_lab_semana'] < 1 || $p['dias_lab_semana'] > 7) throw new InvalidArgumentException('Los días laborables por semana deben estar entre 1 y 7.');
        foreach ($p['ocupacion_fija'] as $m => $o) if ($o <= 0 || $o > 1) throw new InvalidArgumentException("La ocupación de $m debe estar entre 1 % y 100 %.");
        Db::pgExec(
            'INSERT INTO oee_control_mod_param (id, data, updated_at) VALUES (1, CAST(? AS JSONB), now())
             ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, updated_at = now()',
            [json_encode($p, JSON_UNESCAPED_UNICODE)]
        );
        return self::parametros();
    }

    private static function normalizar(array $p): array
    {
        $num = fn($v) => is_numeric($v) ? (float)$v : 0.0;
        $out = [
            'objetivo' => ['SEC02' => $num($p['objetivo']['SEC02'] ?? 0), 'SEC09' => $num($p['objetivo']['SEC09'] ?? 0)],
            'coste_dia' => $num($p['coste_dia']), 'horas_dia' => $num($p['horas_dia']),
            'min_horas_jornada' => $num($p['min_horas_jornada']), 'horas_extra_desde' => $num($p['horas_extra_desde']),
            'max_horas_dia' => $num($p['max_horas_dia']), 'dias_lab_semana' => (int)$num($p['dias_lab_semana']),
            'maquinas_sec02' => [], 'ocupacion_fija' => [],
        ];
        foreach ((array)($p['maquinas_sec02'] ?? []) as $m) {
            $m = strtoupper(trim((string)$m));
            if ($m !== '' && preg_match('/^[A-Z0-9 _.\-]{1,40}$/', $m) && !in_array($m, $out['maquinas_sec02'], true)) $out['maquinas_sec02'][] = $m;
        }
        foreach ((array)($p['ocupacion_fija'] ?? []) as $m => $o) {
            $m = strtoupper(trim((string)$m));
            if ($m !== '' && preg_match('/^[A-Z0-9 _.\-]{1,40}$/', $m)) $out['ocupacion_fija'][$m] = $num($o);
        }
        return $out;
    }

    // ------------------------------------------------------------------ precios

    /** cod_producto → €/ud (claves tal cual y sin ceros/espacios sobrantes). */
    public static function precios(): array
    {
        $out = [];
        foreach (Db::pgFetchAll('SELECT cod_producto, precio FROM oee_control_mod_precio') as $r)
            $out[strtoupper(trim((string)$r['cod_producto']))] = (float)$r['precio'];
        return $out;
    }

    public static function infoPrecios(): array
    {
        $r = Db::pgFetchOne('SELECT COUNT(*) n, MAX(updated_at) act, MAX(origen) origen FROM oee_control_mod_precio');
        return ['articulos' => (int)($r['n'] ?? 0), 'actualizado' => $r['act'] ?? null, 'origen' => $r['origen'] ?? null];
    }

    /**
     * Carga precios desde un .xlsx/.xls/.csv. Acepta el Excel completo de Control de costes
     * (lee la hoja 'Precio Venta piezas') o cualquier hoja de 2 columnas artículo | €/ud.
     * Reemplaza la tabla entera (es la misma semántica que pegar la tabla dinámica nueva).
     */
    public static function importarPrecios(string $path, string $nombre, bool $forzar = false): array
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'csv') {
            // CSV leído como texto (PhpSpreadsheet convertiría "1,5101E+11" en número y perderíamos
            // la pista de que el código llegó truncado). Separador ; o , autodetectado.
            $txt = (string)file_get_contents($path);
            $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
            if (!mb_check_encoding($txt, 'UTF-8')) $txt = mb_convert_encoding($txt, 'UTF-8', 'Windows-1252');
            $lin = preg_split('/\r\n|\n|\r/', $txt);
            $sep = substr_count($lin[0] ?? '', ';') >= substr_count($lin[0] ?? '', ',') && str_contains($lin[0] ?? '', ';') ? ';' : ',';
            $filas = array_map(fn($l) => str_getcsv($l, $sep, '"', '\\'), array_filter($lin, fn($l) => trim($l) !== ''));
        } else {
        require_once __DIR__ . '/../vendor/autoload.php';
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        if (method_exists($reader, 'listWorksheetNames')) {
            $hojas = $reader->listWorksheetNames($path);
            $hoja = null;
            foreach ($hojas as $h) if (mb_strtolower(trim($h)) === 'precio venta piezas') { $hoja = $h; break; }
            if ($hoja === null) foreach ($hojas as $h) if (stripos($h, 'precio') !== false) { $hoja = $h; break; }
            if ($hoja !== null && method_exists($reader, 'setLoadSheetsOnly')) $reader->setLoadSheetsOnly([$hoja]);
        }
        $filas = $reader->load($path)->getActiveSheet()->toArray(null, true, false, false);
        }
        $precios = []; $cientificos = [];
        foreach ($filas as $fila) {
            $cod = trim((string)($fila[0] ?? ''));
            $pre = $fila[1] ?? null;
            if (is_string($pre)) {
                $pre = trim(str_replace(['€', ' '], '', $pre));
                if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $pre)) $pre = str_replace('.', '', $pre); // 1.234,56
                $pre = str_replace(',', '.', $pre);
            }
            if ($cod === '' || stripos($cod, 'total') !== false || stripos($cod, 'etiqueta') !== false) continue;
            if (preg_match('/^\d+([.,]\d+)?E\+?\d+$/i', $cod)) { $cientificos[] = $cod; continue; } // CSV con dígitos perdidos
            if (!is_numeric($pre) || (float)$pre < 0) continue; // cabeceras, vacías
            if (is_float($fila[0] ?? null) && floor($fila[0]) == $fila[0]) $cod = number_format($fila[0], 0, '', '');
            $precios[strtoupper($cod)] = (float)$pre;
        }
        if ($cientificos) throw new InvalidArgumentException('El archivo trae códigos en notación científica (p. ej. ' . $cientificos[0] . '): se han perdido dígitos. Sube el .xlsx o guarda el CSV con los códigos como texto.');
        $actual = (int)(Db::pgFetchOne('SELECT COUNT(*) n FROM oee_control_mod_precio')['n'] ?? 0);
        if (count($precios) < 1) throw new InvalidArgumentException('No se ha encontrado ninguna fila artículo | precio de venta en el archivo.');
        if (!$forzar && $actual > 0 && count($precios) < $actual * 0.5)
            throw new InvalidArgumentException(sprintf('El archivo solo trae %d artículos con precio y ahora hay %d. Comprueba que es la hoja «Precio Venta piezas» (no se ha cambiado nada).', count($precios), $actual));
        $pdo = Db::pg();
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM oee_control_mod_precio');
            $st = $pdo->prepare('INSERT INTO oee_control_mod_precio (cod_producto, precio, origen) VALUES (?, ?, ?)');
            $origen = mb_substr($nombre, 0, 200);
            foreach ($precios as $c => $v) $st->execute([mb_substr($c, 0, 60), $v, $origen]);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return self::infoPrecios();
    }

    // ------------------------------------------------------------------ MAPEX (con caché por día)

    /** Filas de F_HIS_OPERARIO de una jornada, compactadas. Caché en disco por día. */
    public static function filasDia(string $dia): array
    {
        $f = self::CACHE_DIR . "/$dia.json";
        if ($dia > date('Y-m-d') || $dia < self::FECHA_MIN) return [];
        // TTL según cuándo se ESCRIBIÓ el fichero: solo es definitivo si se descargó con la jornada
        // cerrada y consolidada (fin 22:30 + 3 días para correcciones en MAPEX); si no, 15 min.
        if (is_file($f)) {
            $mt = filemtime($f);
            $ttl = $mt >= strtotime("$dia 22:30:00") + 3 * 86400 ? 7 * 86400 : 900;
            if ((time() - $mt) < $ttl) {
                $d = json_decode((string)file_get_contents($f), true);
                if (is_array($d)) return $d;
            }
        }
        $rows = fetchAll('mapex',
            "SELECT TimePeriod, WorkGroup, Cod_actividad, Cod_producto, Cod_operario, Desc_operario, Desc_Tipooperario,
                    Seg, M, Unidades_OK, Unidades_REPRO
             FROM F_HIS_OPERARIO('WORKCENTER','DAY','ACTIVIDAD, PRODUCTOS, OF', ? + ' 00:00:00', ? + ' 23:59:59', 16)",
            [$dia, $dia]);
        $out = [];
        foreach ($rows as $r) {
            $tp = str_replace('/', '-', substr((string)$r['TimePeriod'], 0, 10));
            if ($tp !== $dia) continue; // solo la jornada pedida
            $act = trim((string)$r['Cod_actividad']);
            if ($act === '') continue;  // fila vacía (tipo 0 en el Excel)
            $out[] = [
                'm' => trim((string)$r['WorkGroup']), 'a' => $act, 'p' => trim((string)$r['Cod_producto']),
                'o' => trim((string)$r['Cod_operario']), 'on' => trim((string)$r['Desc_operario']), 'ot' => trim((string)$r['Desc_Tipooperario']),
                's' => (int)$r['Seg'], 'mm' => (int)$r['M'], 'ok' => (int)$r['Unidades_OK'], 'rp' => (int)$r['Unidades_REPRO'],
            ];
        }
        if (!is_dir(self::CACHE_DIR)) @mkdir(self::CACHE_DIR, 0775, true);
        @file_put_contents($f . '.tmp', json_encode($out, JSON_UNESCAPED_UNICODE));
        @rename($f . '.tmp', $f);
        return $out;
    }

    // ------------------------------------------------------------------ cálculo

    /**
     * Calcula filas imputadas (columnas G..R del Excel) para un día.
     * @return array lista de filas con: m, sec, art, o, on, ot, prod, marcha, h, horas_mod, uds, precio, venta, coste, coste_p
     *               y 'operarios' (día|operario → J, K, L).
     */
    public static function calcularDia(string $dia, array $par, array $precios): array
    {
        $sec02 = array_flip($par['maquinas_sec02']);
        $ocup = $par['ocupacion_fija'];
        $filas = [];
        foreach (self::filasDia($dia) as $r) {
            $prod = $r['a'] === 'PROD';
            $art = ($r['p'] === '' || $r['p'] === '--') ? '' : $r['p'];
            $o = isset($ocup[$r['m']]) && $ocup[$r['m']] > 0 ? (float)$ocup[$r['m']] : null;
            $marcha = $prod ? $r['mm'] : 0;
            $h = $o !== null ? ($prod ? $marcha * $o : 0) : ($art === '' ? 0 : $r['s']);
            $precio = $art === '' ? 0.0 : self::precioDe($art, $precios);
            $filas[] = [
                'm' => $r['m'], 'sec' => isset($sec02[strtoupper($r['m'])]) ? 'SEC02' : 'SEC09', 'art' => $art,
                'o' => $r['o'], 'on' => $r['on'], 'ot' => $r['ot'], 'prod' => $prod, 'ocup' => $o,
                'marcha' => $marcha, 'h' => $h, 'uds' => $prod ? $r['ok'] + $r['rp'] : 0, 'precio' => $precio,
            ];
        }
        // J y K por día|operario
        $J = []; $K = [];
        foreach ($filas as $f) {
            $J[$f['o']] = ($J[$f['o']] ?? 0) + $f['h'];
            if ($f['ocup'] !== null) $K[$f['o']] = ($K[$f['o']] ?? 0) + $f['h'];
        }
        $L = [];
        foreach ($J as $op => $j) $L[$op] = self::horasPagadas($j, $par);
        foreach ($filas as &$f) {
            $j = $J[$f['o']] ?? 0; $k = $K[$f['o']] ?? 0; $l = $L[$f['o']] ?? 0;
            $f['horas_mod'] = $f['ocup'] !== null ? $f['h'] : (($j - $k) > 0 ? $f['h'] * max(0, $l - $k) / ($j - $k) : 0);
            $f['venta'] = $f['uds'] * $f['precio'];
            $f['coste'] = $f['horas_mod'] / 3600 * $par['coste_hora'];
            $f['coste_p'] = $f['precio'] > 0 ? $f['coste'] : 0;
        }
        unset($f);
        $ops = [];
        foreach ($J as $op => $j) $ops[$op] = ['J' => $j, 'K' => $K[$op] ?? 0, 'L' => $L[$op]];
        return ['filas' => $filas, 'operarios' => $ops];
    }

    private static function horasPagadas(float $j, array $par): float
    {
        if ($j <= 0) return 0;
        if ($j < $par['min_horas_jornada'] * 3600) return $j;
        if ($j <= $par['horas_extra_desde'] * 3600) return $par['horas_dia'] * 3600;
        return max($par['horas_dia'] * 3600, min($j, $par['max_horas_dia'] * 3600));
    }

    private static function precioDe(string $art, array $precios): float
    {
        // Igual que MATCH del Excel: coincidencia exacta sin distinguir mayúsculas (claves en mayúsculas).
        return $precios[strtoupper(trim($art))] ?? 0.0;
    }

    /** Lista de días YYYY-MM-DD entre desde y hasta (inclusive). */
    public static function dias(string $desde, string $hasta): array
    {
        $out = [];
        for ($t = strtotime($desde); $t <= strtotime($hasta); $t = strtotime('+1 day', $t)) $out[] = date('Y-m-d', $t);
        return $out;
    }

    /** Lunes de la semana ISO del día. */
    public static function lunes(string $dia): string
    {
        return date('Y-m-d', strtotime($dia) - ((int)date('N', strtotime($dia)) - 1) * 86400);
    }

    /** Agregado de sección para un conjunto de totales. */
    private static function kpi(float $venta, float $coste, float $costeTotal, float $diasPers, float $obj, array $par): array
    {
        $pct = $venta > 0 ? $coste / $venta : null;
        return [
            'venta' => round($venta, 2), 'coste' => round($coste, 2), 'coste_total' => round($costeTotal, 2),
            'coste_sin_precio' => round($costeTotal - $coste, 2),
            'pct' => $pct, 'objetivo' => $obj, 'desviacion' => $pct === null ? null : $pct - $obj,
            'coste_objetivo' => round($obj * $venta, 2), 'exceso' => round($coste - $obj * $venta, 2),
            'personas' => ($pct === null || $diasPers <= 0) ? null : ($coste - $obj * $venta) / $par['coste_dia'] / $diasPers,
            'dias_persona' => $diasPers,
        ];
    }

    /** Divisor de "personas" para un conjunto de días con datos: Σ por semana de mín(días lab, días con datos). */
    private static function diasPersonas(array $diasConDatos, int $diasLab): float
    {
        $sem = [];
        foreach ($diasConDatos as $d) $sem[self::lunes($d)] = ($sem[self::lunes($d)] ?? 0) + 1;
        $n = 0;
        foreach ($sem as $c) $n += max(1, min($diasLab, $c));
        return (float)$n;
    }

    /**
     * Resumen completo de un periodo: KPI por sección, evolución diaria, detalle máquina|artículo|operario,
     * resumen por máquina, operarios y artículos sin precio.
     */
    public static function periodo(string $desde, string $hasta): array
    {
        $par = self::parametros();
        $precios = self::precios();
        $acc = [];        // sec → totales
        $diario = [];     // dia → sec → totales
        $det = [];        // sec → clave → fila agregada
        $maq = [];        // sec → máquina → totales
        $ops = [];        // operario → totales
        $sinPrecio = [];  // artículo → {sec, uds, coste, maquinas}
        $maqDia = [];     // sec → máquina → día → totales
        foreach (self::SECCIONES as $s) $acc[$s] = ['venta' => 0, 'coste' => 0, 'coste_total' => 0, 'uds' => 0, 'horas_mod' => 0, 'dias' => []];

        foreach (self::dias($desde, $hasta) as $dia) {
            $c = self::calcularDia($dia, $par, $precios);
            if (!$c['filas']) continue;
            foreach ($c['filas'] as $f) {
                $s = $f['sec'];
                $acc[$s]['venta'] += $f['venta']; $acc[$s]['coste'] += $f['coste_p']; $acc[$s]['coste_total'] += $f['coste'];
                $acc[$s]['uds'] += $f['uds']; $acc[$s]['horas_mod'] += $f['horas_mod'];
                $acc[$s]['dias'][$dia] = true;
                $dd = &$diario[$dia][$s];
                $dd['venta'] = ($dd['venta'] ?? 0) + $f['venta']; $dd['coste'] = ($dd['coste'] ?? 0) + $f['coste_p'];
                $dd['coste_total'] = ($dd['coste_total'] ?? 0) + $f['coste'];
                unset($dd);
                // Detalle: solo filas PROD o con tiempo (igual que la tabla de la hoja SEC0x).
                if ($f['prod'] || $f['h'] > 0) {
                    $k = $f['m'] . '|' . $f['art'] . '|' . $f['o'];
                    $d = &$det[$s][$k];
                    if (!$d) $d = ['maquina' => $f['m'], 'articulo' => $f['art'], 'operario' => $f['on'] ?: $f['o'], 'cod_op' => $f['o'], 'precio' => $f['precio'],
                                   'marcha_h' => 0, 'tiempo_h' => 0, 'horas_mod' => 0, 'uds' => 0, 'venta' => 0, 'coste' => 0, 'dias' => []];
                    $d['marcha_h'] += $f['marcha'] / 3600; $d['tiempo_h'] += $f['h'] / 3600; $d['horas_mod'] += $f['horas_mod'] / 3600;
                    $d['uds'] += $f['uds']; $d['venta'] += $f['venta']; $d['coste'] += $f['coste']; $d['dias'][$dia] = true;
                    unset($d);
                }
                $mq = &$maq[$s][$f['m']];
                if (!$mq) $mq = ['maquina' => $f['m'], 'venta' => 0, 'coste' => 0, 'coste_total' => 0, 'horas_mod' => 0, 'uds' => 0, 'operarios' => []];
                $mq['venta'] += $f['venta']; $mq['coste'] += $f['coste_p']; $mq['coste_total'] += $f['coste'];
                $mq['horas_mod'] += $f['horas_mod'] / 3600; $mq['uds'] += $f['uds'];
                if ($f['prod'] || $f['h'] > 0) $mq['operarios'][$f['o']] = true; // mismo criterio que el detalle
                unset($mq);
                // Serie diaria por máquina (popup de detalle de una máquina).
                $md = &$maqDia[$s][$f['m']][$dia];
                $md['venta'] = ($md['venta'] ?? 0) + $f['venta']; $md['coste'] = ($md['coste'] ?? 0) + $f['coste_p'];
                $md['coste_total'] = ($md['coste_total'] ?? 0) + $f['coste'];
                unset($md);
                if ($f['art'] !== '' && $f['precio'] <= 0 && ($f['uds'] > 0 || $f['coste'] > 0)) {
                    $sp = &$sinPrecio[$f['art']];
                    if (!$sp) $sp = ['articulo' => $f['art'], 'seccion' => $s, 'uds' => 0, 'coste' => 0, 'maquinas' => []];
                    $sp['uds'] += $f['uds']; $sp['coste'] += $f['coste']; $sp['maquinas'][$f['m']] = true;
                    unset($sp);
                }
                $op = &$ops[$f['o']];
                if (!$op) $op = ['cod' => $f['o'], 'operario' => $f['on'] ?: $f['o'], 'tipo' => $f['ot'], 'dias' => [], 'horas_mes' => 0, 'horas_pagadas' => 0,
                                 'coste' => 0, 'SEC02' => 0, 'SEC09' => 0, 'maquinas' => []];
                $op['coste'] += $f['coste']; $op[$s] += $f['coste']; $op['maquinas'][$f['m']] = true;
                $op['dc'][$dia][$s] = ($op['dc'][$dia][$s] ?? 0) + $f['coste'];
                unset($op);
            }
            foreach ($c['operarios'] as $o => $v) {
                if (!isset($ops[$o])) continue;
                $ops[$o]['dias'][$dia] = ['J' => $v['J'], 'L' => $v['L']];
                $ops[$o]['horas_mes'] += $v['J'] / 3600; $ops[$o]['horas_pagadas'] += $v['L'] / 3600;
            }
        }

        $secciones = [];
        foreach (self::SECCIONES as $s) {
            $dias = array_keys($acc[$s]['dias']);
            $k = self::kpi($acc[$s]['venta'], $acc[$s]['coste'], $acc[$s]['coste_total'], self::diasPersonas($dias, $par['dias_lab_semana']), $par['objetivo'][$s], $par);
            $k['dias_con_datos'] = count($dias);
            $k['uds'] = $acc[$s]['uds'];
            $k['horas_mod'] = round($acc[$s]['horas_mod'] / 3600, 2);
            $k['personas_equivalentes'] = $par['coste_dia'] > 0 && $k['dias_persona'] > 0 ? $acc[$s]['coste_total'] / $par['coste_dia'] / $k['dias_persona'] : null;
            $secciones[$s] = $k;
        }

        $serie = [];
        foreach (self::dias($desde, $hasta) as $dia) {
            $fila = ['fecha' => $dia];
            foreach (self::SECCIONES as $s) {
                $v = $diario[$dia][$s] ?? null;
                $fila[$s] = $v ? self::kpi($v['venta'], $v['coste'], $v['coste_total'], 1, $par['objetivo'][$s], $par) : null;
            }
            $serie[] = $fila;
        }

        $detalle = []; $maquinas = [];
        foreach (self::SECCIONES as $s) {
            $detalle[$s] = [];
            foreach ($det[$s] ?? [] as $d) {
                $d['dias'] = count($d['dias']);
                $d['pct'] = $d['precio'] <= 0 ? null : ($d['uds'] > 0 && $d['venta'] > 0 ? $d['coste'] / $d['venta'] : null);
                $d['estado'] = $d['precio'] <= 0 ? 'sin_precio' : ($d['uds'] <= 0 ? 'sin_uds' : 'ok');
                $d['desviacion'] = $d['pct'] === null ? null : $d['pct'] - $par['objetivo'][$s];
                foreach (['marcha_h', 'tiempo_h', 'horas_mod', 'venta', 'coste'] as $c) $d[$c] = round($d[$c], 3);
                $detalle[$s][] = $d;
            }
            usort($detalle[$s], fn($a, $b) => $b['coste'] <=> $a['coste']);
            $maquinas[$s] = [];
            foreach ($maq[$s] ?? [] as $m) {
                $m['operarios'] = count($m['operarios']);
                $m['pct'] = $m['venta'] > 0 ? $m['coste'] / $m['venta'] : null;
                $m['desviacion'] = $m['pct'] === null ? null : $m['pct'] - $par['objetivo'][$s];
                $m['exceso'] = round($m['coste'] - $par['objetivo'][$s] * $m['venta'], 2);
                foreach (['venta', 'coste', 'coste_total', 'horas_mod'] as $c) $m[$c] = round($m[$c], 2);
                $maquinas[$s][] = $m;
            }
            usort($maquinas[$s], fn($a, $b) => $b['exceso'] <=> $a['exceso']);
        }

        $operarios = [];
        foreach ($ops as $o) {
            $nd = count($o['dias']);
            $comp = 0; $extra = 0;
            foreach ($o['dias'] as $v) {
                $lh = $v['L'] / 3600;
                if ($lh > $par['horas_dia'] + 1e-9) $extra++; elseif ($lh >= $par['horas_dia'] - 1e-9) $comp++;
            }
            $operarios[] = [
                'cod' => $o['cod'], 'operario' => $o['operario'], 'tipo' => $o['tipo'], 'dias' => $nd,
                'horas_mes' => round($o['horas_mes'], 2), 'horas_pagadas' => round($o['horas_pagadas'], 2),
                'criterio' => $nd === 1 ? ($extra ? 'Jornada completa + horas extra' : ($comp ? 'Jornada completa' : 'Parcial: horas fichadas'))
                                        : "$comp completas · $extra con extra · " . ($nd - $comp - $extra) . ' parciales',
                'coste' => round($o['coste'], 2), 'SEC02' => round($o['SEC02'], 2), 'SEC09' => round($o['SEC09'], 2),
                'maquinas' => implode(', ', array_keys($o['maquinas'])),
                // Día a día del operario (popup de detalle): horas MES, pagadas y coste por sección.
                'serie' => array_map(fn($d) => [
                    'fecha' => $d, 'horas_mes' => round($o['dias'][$d]['J'] / 3600, 2), 'horas_pagadas' => round($o['dias'][$d]['L'] / 3600, 2),
                    'SEC09' => round($o['dc'][$d]['SEC09'] ?? 0, 2), 'SEC02' => round($o['dc'][$d]['SEC02'] ?? 0, 2),
                ], array_keys($o['dias'])),
            ];
        }
        usort($operarios, fn($a, $b) => strcmp($a['operario'], $b['operario']));

        $sp = array_values(array_map(function ($x) { $x['maquinas'] = implode(', ', array_keys($x['maquinas'])); $x['coste'] = round($x['coste'], 2); return $x; }, $sinPrecio));
        usort($sp, fn($a, $b) => $b['coste'] <=> $a['coste']);

        return [
            'fecha_desde' => $desde, 'fecha_hasta' => $hasta, 'dias' => count(self::dias($desde, $hasta)),
            'parametros' => $par, 'precios' => self::infoPrecios(),
            'secciones' => $secciones, 'diario' => $serie, 'maquinas' => $maquinas, 'detalle' => $detalle,
            'operarios' => $operarios, 'sin_precio' => $sp,
            'maq_diario' => array_map(fn($ms) => array_map(function ($ds) {
                ksort($ds);
                $o = [];
                foreach ($ds as $d => $v) $o[] = ['fecha' => $d, 'venta' => round($v['venta'], 2), 'coste' => round($v['coste'], 2), 'coste_total' => round($v['coste_total'], 2)];
                return $o;
            }, $ms), $maqDia),
        ];
    }

    /** Evolución semanal (lunes–domingo) de las N semanas que terminan en la semana de $hasta. */
    public static function evolucion(string $hasta, int $semanas = 12): array
    {
        $par = self::parametros();
        $precios = self::precios();
        $lunesFin = self::lunes($hasta);
        $out = [];
        $prev = [];
        for ($i = $semanas - 1; $i >= 0; $i--) {
            $ini = date('Y-m-d', strtotime("$lunesFin -" . (7 * $i) . ' days'));
            $fin = min(date('Y-m-d', strtotime("$ini +6 days")), $hasta);
            $t = [];
            foreach (self::SECCIONES as $s) $t[$s] = ['venta' => 0, 'coste' => 0, 'coste_total' => 0, 'dias' => []];
            foreach (self::dias($ini, $fin) as $dia) {
                foreach (self::calcularDia($dia, $par, $precios)['filas'] as $f) {
                    $t[$f['sec']]['venta'] += $f['venta']; $t[$f['sec']]['coste'] += $f['coste_p'];
                    $t[$f['sec']]['coste_total'] += $f['coste']; $t[$f['sec']]['dias'][$dia] = true;
                }
            }
            $fila = ['semana' => date('o', strtotime($ini)) . '-S' . date('W', strtotime($ini)), 'del' => $ini, 'al' => $fin]; // 'al' recortado a $hasta: es lo que suma la fila
            foreach (self::SECCIONES as $s) {
                $nd = count($t[$s]['dias']);
                $k = self::kpi($t[$s]['venta'], $t[$s]['coste'], $t[$s]['coste_total'], $nd ? max(1, min($par['dias_lab_semana'], $nd)) : 0, $par['objetivo'][$s], $par);
                $k['dias_con_datos'] = $nd;
                $k['variacion'] = ($k['pct'] !== null && isset($prev[$s]) && $prev[$s] !== null) ? $k['pct'] - $prev[$s] : null;
                $prev[$s] = $k['pct'];
                $fila[$s] = $k;
            }
            $out[] = $fila;
        }
        return ['hasta' => $hasta, 'semanas' => $out, 'objetivo' => $par['objetivo']];
    }
}
