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
 *
 * Cambios de ingeniería 15/12/26 (docs/cambios OEE 151226.docx):
 *   - Imputaciones sin producción: si un operario pasa en una máquina al menos
 *     'sin_produccion_horas' en la jornada sin sacar ninguna pieza (OK + REPRO = 0, es decir,
 *     0 € de venta), se considera que se quedó logueado en MAPEX sin trabajar allí y esas filas
 *     se descartan ANTES de calcular sus horas fichadas (J) y pagadas (L). Se listan en
 *     'descartadas'. 0 = no descartar nada.
 *   - Objetivo por máquina: 'objetivo_maquina' (cod → fracción) sustituye al de la sección en
 *     esa máquina. El objetivo de un conjunto (sección, día, semana, artículo) es el de sus
 *     máquinas ponderado por la venta: Σ objetivo_m × venta_m / Σ venta; así la desviación
 *     en € de la sección es la suma exacta de la de sus máquinas. Sin venta, el de la sección.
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
        'objetivo_maquina'  => [],   // cod → fracción; las que no estén usan el de su sección
        'sin_produccion_horas' => 6, // descartar máquina|operario|jornada sin piezas con ≥ N h (0 = no)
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
        foreach ($p['objetivo_maquina'] as $m => $o) if ($o <= 0 || $o >= 1) throw new InvalidArgumentException("El objetivo de $m debe estar entre 0 % y 100 %.");
        if ($p['sin_produccion_horas'] < 0 || $p['sin_produccion_horas'] > 24) throw new InvalidArgumentException('Las horas sin producción para descartar deben estar entre 0 y 24 (0 = no descartar).');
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
            'maquinas_sec02' => [], 'ocupacion_fija' => [], 'objetivo_maquina' => [],
            'sin_produccion_horas' => $num($p['sin_produccion_horas'] ?? 0),
        ];
        foreach ((array)($p['maquinas_sec02'] ?? []) as $m) {
            $m = strtoupper(trim((string)$m));
            if ($m !== '' && preg_match('/^[A-Z0-9 _.\-]{1,40}$/', $m) && !in_array($m, $out['maquinas_sec02'], true)) $out['maquinas_sec02'][] = $m;
        }
        foreach ((array)($p['ocupacion_fija'] ?? []) as $m => $o) {
            $m = strtoupper(trim((string)$m));
            if ($m !== '' && preg_match('/^[A-Z0-9 _.\-]{1,40}$/', $m)) $out['ocupacion_fija'][$m] = $num($o);
        }
        foreach ((array)($p['objetivo_maquina'] ?? []) as $m => $o) {
            $m = strtoupper(trim((string)$m));
            if ($m !== '' && preg_match('/^[A-Z0-9 _.\-]{1,40}$/', $m)) $out['objetivo_maquina'][$m] = $num($o);
        }
        ksort($out['objetivo_maquina'], SORT_NATURAL);
        return $out;
    }

    /**
     * Máquinas con fichajes en las jornadas de los últimos $dias días que ya están en la caché, más
     * las que tienen objetivo propio (formulario de parámetros). No consulta MAPEX.
     * @return string[] códigos en mayúsculas, en orden natural
     */
    public static function maquinasConocidas(int $dias = 60): array
    {
        $m = [];
        $desde = date('Y-m-d', strtotime("-$dias days"));
        foreach (glob(self::CACHE_DIR . '/????-??-??.json') ?: [] as $f) {
            if (basename($f, '.json') < $desde) continue;
            $d = json_decode((string)@file_get_contents($f), true);
            if (is_array($d)) foreach ($d as $r) if (($r['m'] ?? '') !== '') $m[strtoupper($r['m'])] = true;
        }
        foreach (array_keys(self::parametros()['objetivo_maquina']) as $c) $m[$c] = true;
        $out = array_keys($m);
        natcasesort($out);
        return array_values($out);
    }

    /** Objetivo de una máquina: el suyo propio si lo tiene, si no el de su sección. */
    public static function objetivoDe(string $maq, string $sec, array $par): float
    {
        return (float)($par['objetivo_maquina'][strtoupper($maq)] ?? $par['objetivo'][$sec]);
    }

    /** Objetivo de un conjunto: ponderado por venta (Σ obj × venta ÷ Σ venta); sin venta, $def. */
    private static function objPond(float $objVenta, float $venta, float $def): float
    {
        return $venta > 0 ? $objVenta / $venta : $def;
    }

    // ------------------------------------------------------------------ precios

    /** Código de referencia admitido: cualquier código de MAPEX (sin caracteres de control, máx. 60). */
    const REF_RE = '/^[^\x00-\x1F\x7F]{1,60}$/u';

    /** Clave normalizada de una referencia (igual en precios, cálculo, detección y guardado). */
    public static function claveRef(string $c): string
    {
        return mb_strtoupper(trim($c), 'UTF-8');
    }
    const PRECIO_MAX = 1000000;

    /** Jornada productiva en curso (empieza a las 22:30 del día anterior), hora de Madrid. */
    public static function jornadaHoy(): string
    {
        $n = new DateTime('now', new DateTimeZone('Europe/Madrid'));
        if ($n->format('H:i') >= '22:30') $n->modify('+1 day');
        return $n->format('Y-m-d');
    }

    /**
     * Tramos de precio: cod_producto (en mayúsculas) → [[desde, €/ud], …] ordenados por 'desde'.
     * Una jornada usa el último tramo con desde <= jornada; antes del primero, el primero (ver precioDe).
     */
    public static function precios(): array
    {
        $out = [];
        foreach (Db::pgFetchAll('SELECT cod_producto, desde, precio FROM oee_control_mod_precio ORDER BY cod_producto, desde') as $r)
            $out[self::claveRef((string)$r['cod_producto'])][] = [(string)$r['desde'], (float)$r['precio']];
        return $out;
    }

    /** €/ud de unos tramos en una jornada (null si no hay tramos). */
    public static function precioEn(?array $tramos, string $dia): ?float
    {
        if (!$tramos) return null;
        $p = $tramos[0][1];
        foreach ($tramos as [$d, $v]) { if ($d <= $dia) $p = $v; else break; }
        return $p;
    }

    /** Resumen para la barra: referencias con precio, a 0 € hoy, nuevas (detectadas sin precio) y última modificación. */
    public static function infoPrecios(): array
    {
        $hoy = self::jornadaHoy();
        $pr = self::precios();
        $ceros = 0;
        foreach ($pr as $t) if (self::precioEn($t, $hoy) <= 0) $ceros++;
        $r = Db::pgFetchOne(
            'SELECT (SELECT MAX(updated_at) FROM oee_control_mod_precio) act,
                    (SELECT COUNT(*) FROM oee_control_mod_ref r
                      WHERE NOT EXISTS (SELECT 1 FROM oee_control_mod_precio p WHERE p.cod_producto = r.cod_producto)) nuevas');
        return ['articulos' => count($pr), 'sin_precio' => $ceros, 'nuevas' => (int)($r['nuevas'] ?? 0), 'actualizado' => $r['act'] ?? null];
    }

    /**
     * Todas las referencias para el formulario de precios: las que tienen precio y las detectadas en
     * la producción de MAPEX. 'precio' = vigente en la jornada de hoy; 'tramos' = todo su historial de vigencias.
     * 'nueva' = detectada y todavía sin ningún tramo de precio.
     */
    public static function referencias(): array
    {
        $hoy = self::jornadaHoy();
        $tr = [];
        foreach (Db::pgFetchAll('SELECT cod_producto, desde, precio, origen, updated_at FROM oee_control_mod_precio ORDER BY cod_producto, desde') as $r)
            $tr[(string)$r['cod_producto']][] = ['desde' => (string)$r['desde'], 'precio' => (float)$r['precio'], 'origen' => $r['origen'], 'actualizado' => $r['updated_at']];
        $refs = [];
        foreach (Db::pgFetchAll('SELECT cod_producto, seccion, maquina, maquinas, primera_vez, ultima_vez FROM oee_control_mod_ref') as $r)
            $refs[(string)$r['cod_producto']] = $r;
        $out = [];
        foreach (array_unique(array_merge(array_keys($tr), array_keys($refs))) as $cod) {
            $cod = (string)$cod;
            $t = $tr[$cod] ?? [];
            $r = $refs[$cod] ?? [];
            $vig = null; $prox = null;
            foreach ($t as $x) { if ($x['desde'] <= $hoy) $vig = $x; elseif ($prox === null) $prox = $x; }
            if ($vig === null && $t) { $vig = $t[0]; $prox = $t[1] ?? null; } // solo tramos futuros: el primero vale hacia atrás
            $out[] = [
                'cod' => $cod, 'precio' => $vig ? $vig['precio'] : null, 'vigente_desde' => $vig['desde'] ?? null,
                'proximo' => $prox && $prox !== $vig ? ['desde' => $prox['desde'], 'precio' => $prox['precio']] : null,
                'tramos' => $t, 'nueva' => !$t,
                'actualizado' => $t ? max(array_column($t, 'actualizado')) : null,
                'seccion' => $r['seccion'] ?? null, 'maquina' => $r['maquina'] ?? null, 'maquinas' => $r['maquinas'] ?? null,
                'primera_vez' => $r['primera_vez'] ?? null, 'ultima_vez' => $r['ultima_vez'] ?? null,
            ];
        }
        usort($out, fn($a, $b) => strnatcasecmp($a['cod'], $b['cod']));
        return ['hoy' => $hoy, 'referencias' => $out];
    }

    private static function validarFechaVigencia($d, string $cod): string
    {
        if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))
            throw new InvalidArgumentException("La fecha de vigencia de $cod no es válida.");
        if ($d < self::FECHA_MIN) throw new InvalidArgumentException("La vigencia de $cod no puede empezar antes del " . date('d/m/Y', strtotime(self::FECHA_MIN)) . '.');
        if ($d > date('Y-m-d', strtotime(self::jornadaHoy() . ' +1 year'))) throw new InvalidArgumentException("La vigencia de $cod no puede empezar dentro de más de un año.");
        return $d;
    }

    /** Lanza el error de conflicto si lo que vio el usuario ya no es lo vigente. */
    private static function comprobarVistos(array $vistos, array $antes): void
    {
        $conf = [];
        foreach ($vistos as $k => $v) {
            [$cod, $dia] = explode("\0", $k);
            $act = self::precioEn($antes[$cod] ?? null, $dia);
            if (!(($v === null && $act === null) || ($v !== null && $act !== null && abs($v - $act) < 1e-7)))
                $conf[] = $cod . ' (ahora ' . ($act === null ? 'sin precio' : str_replace('.', ',', (string)round($act, 6))) . ')';
        }
        if ($conf) throw new InvalidArgumentException('No se ha guardado nada: otro usuario ha cambiado mientras tanto ' . implode(', ', array_slice($conf, 0, 8))
            . (count($conf) > 8 ? ' y ' . (count($conf) - 8) . ' más' : '') . '. Sal del formulario y vuelve a abrirlo para ver los precios vigentes.');
    }

    /**
     * Guarda precios con fecha de vigencia: [{cod, precio, desde, antes}]. Crea el tramo (cod, desde) o
     * cambia su precio; las jornadas anteriores a 'desde' conservan su precio. 'antes' = €/ud que el
     * usuario veía vigente en 'desde' (null si no tenía): si ya no coincide, no se guarda nada.
     * Cada cambio real queda en oee_control_mod_precio_hist.
     */
    public static function guardarPrecios(array $cambios): array
    {
        if (!array_is_list($cambios) || !$cambios) throw new InvalidArgumentException('No hay cambios que guardar.');
        if (count($cambios) > 5000) throw new InvalidArgumentException('Demasiados cambios en un solo guardado.');
        $limpios = []; $vistos = [];
        foreach ($cambios as $c) {
            $cod = is_array($c) && is_string($c['cod'] ?? null) ? self::claveRef($c['cod']) : '';
            if (!preg_match(self::REF_RE, $cod)) throw new InvalidArgumentException('Código de referencia no válido: «' . mb_substr($cod, 0, 60) . '».');
            $p = $c['precio'] ?? null;
            if (is_string($p)) $p = str_replace(',', '.', trim($p));
            if (!is_numeric($p) || !is_finite((float)$p)) throw new InvalidArgumentException("El precio de $cod no es un número.");
            $p = round((float)$p, 6);
            if ($p < 0 || $p >= self::PRECIO_MAX) throw new InvalidArgumentException("El precio de $cod debe estar entre 0 y " . self::PRECIO_MAX . ' €/ud.');
            $desde = self::validarFechaVigencia($c['desde'] ?? null, $cod);
            $limpios[$cod . "\0" . $desde] = [$cod, $desde, $p];
            if (array_key_exists('antes', $c)) $vistos[$cod . "\0" . $desde] = $c['antes'] === null ? null : (float)$c['antes'];
        }
        $pdo = Db::pg();
        $pdo->beginTransaction();
        try {
            // Un guardado cada vez: el precio anterior (historial y conflictos) se lee ya bloqueado.
            $pdo->exec('LOCK TABLE oee_control_mod_precio IN SHARE ROW EXCLUSIVE MODE');
            $antes = self::precios();
            self::comprobarVistos($vistos, $antes);
            $up = $pdo->prepare('INSERT INTO oee_control_mod_precio (cod_producto, desde, precio, origen, updated_at) VALUES (?, ?, ?, ?, now())
                                 ON CONFLICT (cod_producto, desde) DO UPDATE SET precio = EXCLUDED.precio, origen = EXCLUDED.origen, updated_at = now()');
            $hi = $pdo->prepare("INSERT INTO oee_control_mod_precio_hist (cod_producto, desde, precio_ant, precio_nuevo, origen, accion) VALUES (?, ?, ?, ?, ?, 'guardar')");
            foreach ($limpios as [$cod, $desde, $p]) {
                // El primer tramo de una referencia empieza siempre en FECHA_MIN (su primer precio vale
                // hacia atrás de forma explícita). Así un tramo nuevo nunca cambia jornadas anteriores a 'desde'.
                $t0 = $antes[$cod] ?? [];
                if (!$t0) $desde = self::FECHA_MIN;
                elseif ($desde < $t0[0][0]) { // datos antiguos sin ancla: se fija el precio inicial desde FECHA_MIN
                    $up->execute([$cod, self::FECHA_MIN, $t0[0][1], 'Formulario']);
                    $hi->execute([$cod, self::FECHA_MIN, null, $t0[0][1], 'Formulario']);
                    array_unshift($antes[$cod], [self::FECHA_MIN, $t0[0][1]]);
                }
                $ant = null; // precio del MISMO tramo (null si el tramo es nuevo)
                foreach ($antes[$cod] ?? [] as [$d, $v]) if ($d === $desde) $ant = $v;
                if ($ant !== null && abs($ant - $p) < 1e-7) continue; // sin cambio real
                // Tramo nuevo con el mismo precio que ya regía ese día: no aporta nada.
                $vig = self::precioEn($antes[$cod] ?? null, $desde);
                if ($ant === null && $vig !== null && abs($vig - $p) < 1e-7) continue;
                $up->execute([$cod, $desde, $p, 'Formulario']);
                $hi->execute([$cod, $desde, $ant, $p, 'Formulario']);
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return self::infoPrecios();
    }

    /** Borra un tramo de vigencia (no el único de la referencia). */
    public static function borrarTramo($cod, $desde, $antes): array
    {
        $cod = is_string($cod) ? self::claveRef($cod) : '';
        if (!preg_match(self::REF_RE, $cod)) throw new InvalidArgumentException('Código de referencia no válido.');
        if (!is_string($desde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) throw new InvalidArgumentException('Fecha de vigencia no válida.');
        $pdo = Db::pg();
        $pdo->beginTransaction();
        try {
            $pdo->exec('LOCK TABLE oee_control_mod_precio IN SHARE ROW EXCLUSIVE MODE');
            $t = self::precios()[$cod] ?? [];
            $ant = null;
            foreach ($t as [$d, $v]) if ($d === $desde) $ant = $v;
            if ($ant === null) throw new InvalidArgumentException('Ese tramo de precio ya no existe: vuelve a abrir el formulario.');
            if ($antes !== null && abs((float)$antes - $ant) >= 1e-7) throw new InvalidArgumentException('Otro usuario ha cambiado ese tramo mientras tanto: vuelve a abrir el formulario.');
            if (count($t) < 2) throw new InvalidArgumentException('Es el único precio de la referencia: cámbialo en lugar de borrarlo (0 si no tiene venta).');
            if ($t[0][0] === $desde) throw new InvalidArgumentException('El tramo inicial no se borra (cambiaría todo el pasado): cámbiale el precio con una fecha antigua.');
            Db::pgExec('DELETE FROM oee_control_mod_precio WHERE cod_producto = ? AND desde = ?', [$cod, $desde]);
            Db::pgExec("INSERT INTO oee_control_mod_precio_hist (cod_producto, desde, precio_ant, precio_nuevo, origen, accion) VALUES (?, ?, ?, ?, 'Formulario', 'borrar')",
                       [$cod, $desde, $ant, $ant]);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return self::infoPrecios();
    }

    // ------------------------------------------------------------------ referencias detectadas

    /** Acumula las referencias de las filas calculadas de un día (solo PROD o con tiempo imputado). */
    private static function acumularVistas(array &$v, string $dia, array $filas): void
    {
        foreach ($filas as $f) {
            if ($f['art'] === '' || !($f['prod'] || $f['h'] > 0)) continue;
            $cod = self::claveRef($f['art']);
            if (!preg_match(self::REF_RE, $cod)) { error_log('ControlCosteMod: referencia descartada por formato: ' . json_encode($cod)); continue; }
            $x = &$v[$cod];
            if (!$x) $x = ['min' => $dia, 'max' => $dia, 'maqs' => [], 'peso' => []];
            if ($dia < $x['min']) $x['min'] = $dia;
            if ($dia > $x['max']) { $x['max'] = $dia; $x['peso'] = []; } // la principal se decide en su última jornada
            $x['maqs'][$f['m']] = $f['sec'];
            if ($dia === $x['max']) $x['peso'][$f['m']] = ($x['peso'][$f['m']] ?? 0) + $f['h'] + $f['marcha'] + 1;
            unset($x);
        }
    }

    /**
     * Fusiona lo visto con oee_control_mod_ref (primera/última jornada, máquinas). Nunca rompe el cálculo:
     * si falla solo se registra en el log.
     */
    private static function registrarVistas(array $v): void
    {
        if (!$v) return;
        try {
            $prev = [];
            foreach (Db::pgFetchAll('SELECT cod_producto, seccion, maquina, maquinas, primera_vez, ultima_vez FROM oee_control_mod_ref') as $r)
                $prev[$r['cod_producto']] = $r;
            $pdo = Db::pg();
            $st = $pdo->prepare('INSERT INTO oee_control_mod_ref AS t (cod_producto, seccion, maquina, maquinas, primera_vez, ultima_vez, updated_at)
                                 VALUES (?, ?, ?, ?, ?, ?, now())
                                 ON CONFLICT (cod_producto) DO UPDATE SET
                                   seccion = CASE WHEN EXCLUDED.ultima_vez >= t.ultima_vez THEN EXCLUDED.seccion ELSE t.seccion END,
                                   maquina = CASE WHEN EXCLUDED.ultima_vez >= t.ultima_vez THEN EXCLUDED.maquina ELSE t.maquina END,
                                   maquinas = EXCLUDED.maquinas, primera_vez = LEAST(t.primera_vez, EXCLUDED.primera_vez),
                                   ultima_vez = GREATEST(t.ultima_vez, EXCLUDED.ultima_vez), updated_at = now()');
            ksort($v, SORT_STRING); // mismo orden de bloqueo en todas las transacciones (sin interbloqueos)
            $pdo->beginTransaction();
            foreach ($v as $cod => $x) {
                arsort($x['peso']);
                $maq = (string)array_key_first($x['peso']);
                $sec = $x['maqs'][$maq] ?? null;
                $p = $prev[$cod] ?? null;
                $todas = array_keys($x['maqs']);
                if ($p) {
                    $todas = array_merge(array_filter(array_map('trim', explode(',', (string)$p['maquinas']))), $todas);
                    if ($p['ultima_vez'] > $x['max']) { $maq = $p['maquina']; $sec = $p['seccion']; } // lo guardado es más reciente
                }
                $todas = array_values(array_unique($todas));
                natcasesort($todas);
                $fila = [$cod, $sec, $maq === '' ? null : mb_substr($maq, 0, 40), implode(', ', $todas),
                         $p ? min($p['primera_vez'], $x['min']) : $x['min'], $p ? max($p['ultima_vez'], $x['max']) : $x['max']];
                if ($p && [$p['seccion'], $p['maquina'], $p['maquinas'], $p['primera_vez'], $p['ultima_vez']] === array_slice($fila, 1)) continue;
                $st->execute($fila);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            error_log('ControlCosteMod::registrarVistas: ' . $e->getMessage());
        }
    }

    /**
     * Detección al abrir el formulario: recorre las jornadas YA descargadas (caché en disco, sin consultar
     * MAPEX) y registra las referencias. Las jornadas que nadie ha consultado se registran al calcularlas.
     */
    public static function detectarEnCache(): void
    {
        $par = self::parametros();
        $v = [];
        foreach (glob(self::CACHE_DIR . '/????-??-??.json') ?: [] as $f) {
            $dia = basename($f, '.json');
            $d = json_decode((string)@file_get_contents($f), true);
            if (!is_array($d)) continue;
            self::acumularVistas($v, $dia, self::calcularDia($dia, $par, [], $d)['filas']);
        }
        self::registrarVistas($v);
    }

    // ------------------------------------------------------------------ panel Planta

    /** Máximo de jornadas que porMaquina() descarga de MAPEX en una petición (el resto, de la caché). */
    const PANEL_MAX_DESCARGAS = 7;

    /**
     * % coste MOD por máquina para el panel Planta de la Reunión de turno (petición de ingeniería
     * 2026-12-03): mismo cálculo que periodo() (venta = uds × precio; coste = horas MOD × €/h; el %
     * solo cuenta el coste de las filas con precio), pero acumulado por Cod_maquina.
     * Es por JORNADA completa: F_HIS_OPERARIO se descarga por día y el reparto de horas pagadas es
     * por operario y día, así que no se puede filtrar por turno.
     * Para no cargar MAPEX desde el panel, como mucho descarga PANEL_MAX_DESCARGAS jornadas; las
     * demás salen de la caché aunque esté caducada, y si no hay caché van en 'faltan'.
     * @return array ['maquinas' => [cod => [venta, coste, coste_total, obj_venta]], 'sec02' => [cod...],
     *                'objetivo' => ['SEC02'=>, 'SEC09'=>], 'dias' => n, 'faltan' => [dia...],
     *                'caducadas' => [dia...] (salen de una caché sin actualizar)]
     */
    public static function porMaquina(string $desde, string $hasta): array
    {
        $par = self::parametros();
        $precios = self::precios();
        $out = []; $faltan = []; $caducadas = []; $descargas = 0; $dias = 0;
        // De la más reciente a la más antigua: las descargas van primero a las jornadas que más cambian.
        foreach (array_reverse(self::dias($desde, $hasta)) as $dia) {
            if ($dia > date('Y-m-d') || $dia < self::FECHA_MIN) continue;
            $dias++;
            $crudas = self::filasCacheVigente($dia);
            if ($crudas === null) {
                if ($descargas < self::PANEL_MAX_DESCARGAS) {
                    $descargas++;
                    try { $crudas = self::filasDia($dia); }
                    catch (\Throwable $e) {
                        error_log("ControlCosteMod::porMaquina $dia: " . $e->getMessage());
                        $descargas = self::PANEL_MAX_DESCARGAS; // MAPEX caído: no repetir el timeout
                    }
                }
                if ($crudas === null) {
                    $f = self::CACHE_DIR . "/$dia.json";
                    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
                    if (!is_array($d)) { $faltan[] = $dia; continue; }
                    $crudas = $d; $caducadas[] = $dia;
                }
            }
            foreach (self::calcularDia($dia, $par, $precios, $crudas)['filas'] as $f) {
                $o = $out[$f['m']] ?? ['venta' => 0.0, 'coste' => 0.0, 'coste_total' => 0.0, 'obj_venta' => 0.0];
                $o['venta'] += $f['venta']; $o['coste'] += $f['coste_p']; $o['coste_total'] += $f['coste'];
                $o['obj_venta'] += $f['obj'] * $f['venta'];
                $out[$f['m']] = $o;
            }
        }
        return ['maquinas' => $out, 'sec02' => array_map('strtoupper', $par['maquinas_sec02']),
                'objetivo' => $par['objetivo'], 'objetivo_maquina' => $par['objetivo_maquina'],
                'dias' => $dias, 'faltan' => $faltan, 'caducadas' => $caducadas];
    }

    // ------------------------------------------------------------------ MAPEX (con caché por día)

    /** Filas cacheadas de la jornada si la caché está vigente (mismo TTL que filasDia); si no, null. */
    private static function filasCacheVigente(string $dia): ?array
    {
        $f = self::CACHE_DIR . "/$dia.json";
        if (!is_file($f)) return null;
        // TTL según cuándo se ESCRIBIÓ el fichero: solo es definitivo si se descargó con la jornada
        // cerrada y consolidada (fin 22:30 + 3 días para correcciones en MAPEX); si no, 15 min.
        $mt = filemtime($f);
        $ttl = $mt >= strtotime("$dia 22:30:00") + 3 * 86400 ? 7 * 86400 : 900;
        if ((time() - $mt) >= $ttl) return null;
        $d = json_decode((string)file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    /** Filas de F_HIS_OPERARIO de una jornada, compactadas. Caché en disco por día. */
    public static function filasDia(string $dia): array
    {
        $f = self::CACHE_DIR . "/$dia.json";
        if ($dia > date('Y-m-d') || $dia < self::FECHA_MIN) return [];
        $d = self::filasCacheVigente($dia);
        if ($d !== null) return $d;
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
     * @return array lista de filas con: m, sec, art, o, on, ot, prod, marcha, h, horas_mod, uds, precio, venta, coste, coste_p, obj
     *               y 'operarios' (día|operario → J, K, L) y 'descartadas' (máquina|operario sin piezas
     *               con ≥ sin_produccion_horas fichadas: [m, sec, o, on, h, actividades, articulos]).
     */
    public static function calcularDia(string $dia, array $par, array $precios, ?array $crudas = null): array
    {
        $sec02 = array_flip($par['maquinas_sec02']);
        $ocup = $par['ocupacion_fija'];
        $filas = [];
        foreach ($crudas ?? self::filasDia($dia) as $r) {
            $prod = $r['a'] === 'PROD';
            $art = ($r['p'] === '' || $r['p'] === '--') ? '' : $r['p'];
            $o = isset($ocup[$r['m']]) && $ocup[$r['m']] > 0 ? (float)$ocup[$r['m']] : null;
            $marcha = $prod ? $r['mm'] : 0;
            $h = $o !== null ? ($prod ? $marcha * $o : 0) : ($art === '' ? 0 : $r['s']);
            $precio = $art === '' ? 0.0 : self::precioDe($art, $precios, $dia);
            $filas[] = [
                'm' => $r['m'], 'sec' => isset($sec02[strtoupper($r['m'])]) ? 'SEC02' : 'SEC09', 'art' => $art,
                'o' => $r['o'], 'on' => $r['on'], 'ot' => $r['ot'], 'prod' => $prod, 'ocup' => $o,
                'marcha' => $marcha, 'h' => $h, 'uds' => $prod ? $r['ok'] + $r['rp'] : 0, 'precio' => $precio,
                'a' => $r['a'], 't' => $prod || $art !== '' || $o !== null ? $r['s'] : 0, // tiempo logueado real (sin × ocupación)
            ];
        }
        // Imputaciones sin producción (ingeniería 15/12/26): operario logueado en una máquina toda la
        // jornada sin sacar ni una pieza. Se quitan antes de J/K/L para que esas horas no se paguen
        // ni repartan. Vale también para ocupación fija (allí sin marcha ya imputa 0).
        // El umbral se mide con el tiempo logueado (Seg de MAPEX), no con el imputado: en ocupación fija
        // h = marcha × ocupación nunca llegaría. Solo se listan las que imputaban algo (h > 0).
        $descartadas = [];
        $jAntes = [];
        $umbral = (float)($par['sin_produccion_horas'] ?? 0) * 3600;
        if ($umbral > 0) {
            $g = [];
            foreach ($filas as $f) {
                $k = $f['m'] . '|' . $f['o'];
                $x = $g[$k] ?? ['uds' => 0, 'h' => 0.0, 't' => 0.0];
                $x['uds'] += $f['uds']; $x['h'] += $f['h']; $x['t'] += $f['t'];
                $g[$k] = $x;
                $jAntes[$f['o']] = ($jAntes[$f['o']] ?? 0) + $f['h'];
            }
            $quitar = [];
            foreach ($g as $k => $x) if ($x['uds'] <= 0 && $x['t'] >= $umbral && $x['h'] > 0) $quitar[$k] = true;
            if ($quitar) {
                $quedan = [];
                foreach ($filas as $f) {
                    $k = $f['m'] . '|' . $f['o'];
                    if (!isset($quitar[$k])) { $quedan[] = $f; continue; }
                    $d = $descartadas[$k] ?? ['m' => $f['m'], 'sec' => $f['sec'], 'o' => $f['o'], 'on' => $f['on'], 'h' => 0.0, 't' => 0.0, 'actividades' => [], 'articulos' => []];
                    $d['h'] += $f['h']; $d['t'] += $f['t']; $d['actividades'][$f['a']] = true;
                    if ($f['art'] !== '') $d['articulos'][$f['art']] = true;
                    $descartadas[$k] = $d;
                }
                $filas = $quedan;
            }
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
            $f['obj'] = self::objetivoDe($f['m'], $f['sec'], $par);
        }
        unset($f);
        $ops = [];
        foreach ($J as $op => $j) $ops[$op] = ['J' => $j, 'K' => $K[$op] ?? 0, 'L' => $L[$op]];
        // Coste MOD que deja de imputarse: lo que baja la jornada pagada del operario al quitar sus
        // descartadas (L antes − L después; si trabajó en otra máquina, la jornada pasa a esa),
        // repartido entre sus descartadas por horas. Solo informativo; no suma en ningún total.
        $hDesc = [];
        foreach ($descartadas as $d) $hDesc[$d['o']] = ($hDesc[$d['o']] ?? 0) + $d['h'];
        foreach ($descartadas as &$d) {
            $ahorro = max(0, self::horasPagadas($jAntes[$d['o']] ?? 0, $par) - ($L[$d['o']] ?? 0));
            $d['coste_evitado'] = $hDesc[$d['o']] > 0 ? $ahorro * $d['h'] / $hDesc[$d['o']] / 3600 * $par['coste_hora'] : 0;
            $d['actividades'] = array_keys($d['actividades']); $d['articulos'] = array_keys($d['articulos']);
        }
        unset($d);
        return ['filas' => $filas, 'operarios' => $ops, 'descartadas' => array_values($descartadas)];
    }

    private static function horasPagadas(float $j, array $par): float
    {
        if ($j <= 0) return 0;
        if ($j < $par['min_horas_jornada'] * 3600) return $j;
        if ($j <= $par['horas_extra_desde'] * 3600) return $par['horas_dia'] * 3600;
        return max($par['horas_dia'] * 3600, min($j, $par['max_horas_dia'] * 3600));
    }

    private static function precioDe(string $art, array $precios, string $dia): float
    {
        // Tramo de vigencia de la jornada (ver precioEn).
        // Igual que MATCH del Excel: coincidencia exacta sin distinguir mayúsculas (claves en mayúsculas).
        return self::precioEn($precios[self::claveRef($art)] ?? null, $dia) ?? 0.0;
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
    private static function kpi(float $venta, float $coste, float $costeTotal, float $diasPers, float $obj, array $par, ?float $objSec = null): array
    {
        $pct = $venta > 0 ? $coste / $venta : null;
        return [
            'objetivo_seccion' => $objSec ?? $obj,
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
        $vistas = [];     // referencias vistas (formulario de precios: detección de nuevas)
        $descartadas = []; // imputaciones sin producción quitadas (ingeniería 15/12/26)
        foreach (self::SECCIONES as $s) $acc[$s] = ['venta' => 0, 'coste' => 0, 'coste_total' => 0, 'obj_venta' => 0, 'uds' => 0, 'horas_mod' => 0, 'dias' => []];

        foreach (self::dias($desde, $hasta) as $dia) {
            $c = self::calcularDia($dia, $par, $precios);
            foreach ($c['descartadas'] as $d)
                $descartadas[] = ['fecha' => $dia, 'maquina' => $d['m'], 'seccion' => $d['sec'], 'cod_op' => $d['o'], 'operario' => $d['on'] ?: $d['o'],
                                  'horas' => round($d['t'] / 3600, 2), 'actividades' => implode(', ', $d['actividades']),
                                  'articulos' => implode(', ', $d['articulos']), 'coste_evitado' => round($d['coste_evitado'], 2)];
            if (!$c['filas']) continue;
            self::acumularVistas($vistas, $dia, $c['filas']);
            foreach ($c['filas'] as $f) {
                $s = $f['sec'];
                $acc[$s]['venta'] += $f['venta']; $acc[$s]['coste'] += $f['coste_p']; $acc[$s]['coste_total'] += $f['coste'];
                $acc[$s]['obj_venta'] += $f['obj'] * $f['venta'];
                $acc[$s]['uds'] += $f['uds']; $acc[$s]['horas_mod'] += $f['horas_mod'];
                $acc[$s]['dias'][$dia] = true;
                $dd = &$diario[$dia][$s];
                $dd['venta'] = ($dd['venta'] ?? 0) + $f['venta']; $dd['coste'] = ($dd['coste'] ?? 0) + $f['coste_p'];
                $dd['coste_total'] = ($dd['coste_total'] ?? 0) + $f['coste'];
                $dd['obj_venta'] = ($dd['obj_venta'] ?? 0) + $f['obj'] * $f['venta'];
                unset($dd);
                // Detalle: solo filas PROD o con tiempo (igual que la tabla de la hoja SEC0x).
                if ($f['prod'] || $f['h'] > 0) {
                    $k = $f['m'] . '|' . $f['art'] . '|' . $f['o'];
                    $d = &$det[$s][$k];
                    if (!$d) $d = ['maquina' => $f['m'], 'articulo' => $f['art'], 'operario' => $f['on'] ?: $f['o'], 'cod_op' => $f['o'], 'precio' => $f['precio'], 'objetivo' => $f['obj'],
                                   'marcha_h' => 0, 'tiempo_h' => 0, 'horas_mod' => 0, 'uds' => 0, 'venta' => 0, 'coste' => 0, 'dias' => []];
                    $d['marcha_h'] += $f['marcha'] / 3600; $d['tiempo_h'] += $f['h'] / 3600; $d['horas_mod'] += $f['horas_mod'] / 3600;
                    $d['uds'] += $f['uds']; $d['venta'] += $f['venta']; $d['coste'] += $f['coste']; $d['dias'][$dia] = true;
                    // Con vigencias el precio puede cambiar dentro del periodo: se muestra el último y
                    // 'con_precio' indica si algún día tuvo precio (para el % y el estado).
                    $d['precio'] = $f['precio']; $d['con_precio'] = ($d['con_precio'] ?? false) || $f['precio'] > 0; $d['coste_p'] = ($d['coste_p'] ?? 0) + $f['coste_p'];
                    unset($d);
                }
                $mq = &$maq[$s][$f['m']];
                if (!$mq) $mq = ['maquina' => $f['m'], 'objetivo' => $f['obj'], 'objetivo_propio' => isset($par['objetivo_maquina'][strtoupper($f['m'])]),
                                 'venta' => 0, 'coste' => 0, 'coste_total' => 0, 'horas_mod' => 0, 'uds' => 0, 'operarios' => []];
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
            $k = self::kpi($acc[$s]['venta'], $acc[$s]['coste'], $acc[$s]['coste_total'], self::diasPersonas($dias, $par['dias_lab_semana']),
                           self::objPond($acc[$s]['obj_venta'], $acc[$s]['venta'], $par['objetivo'][$s]), $par, $par['objetivo'][$s]);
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
                $fila[$s] = $v ? self::kpi($v['venta'], $v['coste'], $v['coste_total'], 1, self::objPond($v['obj_venta'], $v['venta'], $par['objetivo'][$s]), $par, $par['objetivo'][$s]) : null;
            }
            $serie[] = $fila;
        }

        $detalle = []; $maquinas = [];
        foreach (self::SECCIONES as $s) {
            $detalle[$s] = [];
            foreach ($det[$s] ?? [] as $d) {
                $d['dias'] = count($d['dias']);
                $cp = $d['con_precio'] ?? false; $costeP = $d['coste_p'] ?? 0; unset($d['con_precio'], $d['coste_p']);
                $d['pct'] = !$cp ? null : ($d['uds'] > 0 && $d['venta'] > 0 ? $costeP / $d['venta'] : null);
                $d['estado'] = !$cp ? 'sin_precio' : ($d['uds'] <= 0 ? 'sin_uds' : 'ok');
                if ($cp && $d['precio'] <= 0 && $d['uds'] > 0) $d['precio'] = $d['venta'] / $d['uds']; // último día a 0: €/ud medio
                $d['desviacion'] = $d['pct'] === null ? null : $d['pct'] - $d['objetivo'];
                foreach (['marcha_h', 'tiempo_h', 'horas_mod', 'venta', 'coste'] as $c) $d[$c] = round($d[$c], 3);
                $detalle[$s][] = $d;
            }
            usort($detalle[$s], fn($a, $b) => $b['coste'] <=> $a['coste']);
            $maquinas[$s] = [];
            foreach ($maq[$s] ?? [] as $m) {
                $m['operarios'] = count($m['operarios']);
                $m['pct'] = $m['venta'] > 0 ? $m['coste'] / $m['venta'] : null;
                $m['desviacion'] = $m['pct'] === null ? null : $m['pct'] - $m['objetivo'];
                $m['exceso'] = round($m['coste'] - $m['objetivo'] * $m['venta'], 2);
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

        self::registrarVistas($vistas);
        $sp = array_values(array_map(function ($x) { $x['maquinas'] = implode(', ', array_keys($x['maquinas'])); $x['coste'] = round($x['coste'], 2); return $x; }, $sinPrecio));
        usort($sp, fn($a, $b) => $b['coste'] <=> $a['coste']);
        usort($descartadas, fn($a, $b) => [$b['fecha'], $b['horas']] <=> [$a['fecha'], $a['horas']]);

        return [
            'fecha_desde' => $desde, 'fecha_hasta' => $hasta, 'dias' => count(self::dias($desde, $hasta)),
            'parametros' => $par, 'precios' => self::infoPrecios(),
            'secciones' => $secciones, 'diario' => $serie, 'maquinas' => $maquinas, 'detalle' => $detalle,
            'operarios' => $operarios, 'sin_precio' => $sp, 'descartadas' => $descartadas,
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
        $vistas = [];
        for ($i = $semanas - 1; $i >= 0; $i--) {
            $ini = date('Y-m-d', strtotime("$lunesFin -" . (7 * $i) . ' days'));
            $fin = min(date('Y-m-d', strtotime("$ini +6 days")), $hasta);
            $t = [];
            foreach (self::SECCIONES as $s) $t[$s] = ['venta' => 0, 'coste' => 0, 'coste_total' => 0, 'obj_venta' => 0, 'dias' => []];
            foreach (self::dias($ini, $fin) as $dia) {
                $filasDia = self::calcularDia($dia, $par, $precios)['filas'];
                self::acumularVistas($vistas, $dia, $filasDia);
                foreach ($filasDia as $f) {
                    $t[$f['sec']]['venta'] += $f['venta']; $t[$f['sec']]['coste'] += $f['coste_p'];
                    $t[$f['sec']]['coste_total'] += $f['coste']; $t[$f['sec']]['dias'][$dia] = true;
                    $t[$f['sec']]['obj_venta'] += $f['obj'] * $f['venta'];
                }
            }
            $fila = ['semana' => date('o', strtotime($ini)) . '-S' . date('W', strtotime($ini)), 'del' => $ini, 'al' => $fin]; // 'al' recortado a $hasta: es lo que suma la fila
            foreach (self::SECCIONES as $s) {
                $nd = count($t[$s]['dias']);
                $k = self::kpi($t[$s]['venta'], $t[$s]['coste'], $t[$s]['coste_total'], $nd ? max(1, min($par['dias_lab_semana'], $nd)) : 0,
                               self::objPond($t[$s]['obj_venta'], $t[$s]['venta'], $par['objetivo'][$s]), $par, $par['objetivo'][$s]);
                $k['dias_con_datos'] = $nd;
                $k['variacion'] = ($k['pct'] !== null && isset($prev[$s]) && $prev[$s] !== null) ? $k['pct'] - $prev[$s] : null;
                $prev[$s] = $k['pct'];
                $fila[$s] = $k;
            }
            $out[] = $fila;
        }
        self::registrarVistas($vistas);
        return ['hasta' => $hasta, 'semanas' => $out, 'objetivo' => $par['objetivo']];
    }
}
