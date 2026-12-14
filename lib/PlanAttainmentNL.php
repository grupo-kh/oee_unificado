<?php
/**
 * Plan Attainment con el MISMO cálculo que la Night Letter de QlikView (night letter_prototipo.qvw,
 * script Transformación.qvs → Trans_Planificacion / Trans_Produccion_Planificacion y expresión
 * mCumplimientoPlanProducciónFecha). Revisión 2026-12-14: la Reunión de turno daba cifras distintas
 * a la Night Letter porque la app usaba otras reglas (tope por capacidad, BT 3.4 agrupada, fuzzy,
 * reparto por bloque del GANT y producción por ventana de reloj). Validado contra los QVD que genera
 * el propio QlikView (IS_Produccion_Planificacion.qvd).
 *
 * Reglas (todas del .qvs / .qvw):
 *  - Plan: hoja 'REV P.A.' del Excel de planificación (ID, MAQUINA, REFERENCIA, PLANIFICADO), solo
 *    máquinas con Map_FiltroMaquina = 1, REFERENCIA <> '0' y PLANIFICADO <> 0. Sin tope por capacidad.
 *  - Reparto: las unidades del pedido se reparten por igual entre TODAS las casillas de 15 min del GANT
 *    (hoja PLANIFICACIÓN, cabecera en la fila 368) con su número de orden, en todo el fichero.
 *  - Turno de cada casilla por reloj: T 14:15-22:30, N 22:30-06:00, M 06:00-14:15. La Tarde es de la
 *    jornada del fichero; Noche y Mañana, de la jornada siguiente a la del fichero más los días sin
 *    fichero (viernes → lunes): Map_Dias = fecha del fichero siguiente − fecha del fichero − 1.
 *  - Producción: his_prod.Unidades_ok por Dia_productivo, turno de MAPEX (his_prod.Id_turno),
 *    máquina y artículo de la OF.
 *  - PA = Σ min(OK, plan) por (jornada, máquina, artículo) sobre los turnos elegidos / Σ plan. Sin
 *    emparejamiento aproximado de referencias; BT 3.4 IZQDA (DOBL6) y DCHA (DOBL7) por separado.
 *  - Numerador: solo máquinas de la tabla de máquinas del documento (activas en MAPEX, con R2105TF desde el 14/12, sin
 *    ESCOPETA, los CTM ni SYSCO). El denominador lleva todo el plan filtrado.
 */
require_once __DIR__ . '/PlanExcelReader.php';

class PlanAttainmentNL
{
    /** Map_CodMaquina_Excel (nombre del Excel en mayúsculas → Cod_maquina MAPEX). */
    const MAP_EXCEL = [
        'ADHESIVADO' => 'ADSV001', 'TRASVASE' => 'AUXI2', 'PINTADO CHIPIS' => 'PINT1', 'PINTURA' => 'PINT1',
        'LECTRA' => 'CORT001', 'CORTE DE SIERRA' => 'CORT002', 'KISS' => 'TROQ1', 'SYSCO' => 'TROQ2',
        'ESCOPETA' => 'TROQ3', 'BUCH GRANDE' => 'DOBL1', 'BUCH PEQUEÑA' => 'DOBL2', 'BUCH 2D' => 'DOBL2',
        'TURBOBENDER' => 'DOBL3', 'TURBO' => 'DOBL3', 'BM30' => 'DOBL4', 'BMS31' => 'DOBL5',
        'BT 3.4 IZQDA' => 'DOBL6', 'BT 3.4' => 'DOBL6', 'BT 3.4 DCHA' => 'DOBL7', 'TBE30' => 'DOBL8',
        'R2105' => 'DOBL9', 'R2108' => 'DOBL10', 'BT 3.2' => 'DOBL11', 'BT3.2' => 'DOBL11', 'TBE35' => 'DOBL12',
        'RAPIDFORM' => 'DOBL13', 'TBE RAPIDFORM' => 'DOBL13', 'R2105TF' => 'DOBL14', 'FRAME' => 'SOLD1',
        'LARGOIKO' => 'SOLD1', 'SOLDADURA 4MM' => 'SOLD2', 'SOLD. MANUAL' => 'SOLD2', 'PROEMISA' => 'SOLD3',
        'PROEMISA B' => 'SOLD3B', 'CELDA SOLDADURA' => 'SOLD6', 'CELDA SOLDADURA TICE' => 'SOLD6', 'TICE' => 'SOLD6',
        'CELDA F175' => 'SOLD8', 'FERRARI' => 'SOLD8', 'GRID K0' => 'SOLD9', 'MONTAJE AUTOMATICO' => 'AUX2',
        'MONTAJE AUTOMÁTICO' => 'AUX2', 'ROBOT ACAS' => 'AUX2', 'PRENSA 3D N1' => 'TERM1', 'PRENSA 3D N°1' => 'TERM1',
        'PRENSA 3D N2' => 'TERM2', 'PRENSA 3D N°2' => 'TERM2', 'PRENSA 3D N2B' => 'TERM2B',
    ];
    /** Map_FiltroMaquina = 1 (máquinas que entran en el plan). */
    const FILTRO = ['DOBL1', 'DOBL2', 'DOBL3', 'DOBL4', 'DOBL5', 'DOBL8', 'DOBL9', 'DOBL10', 'DOBL11', 'BT',
        'SOLD1', 'SOLD3', 'SOLD3B', 'SOLD6', 'AUX2', 'SOLD9', 'SOLD8', 'TERM1', 'TERM2', 'TERM2B', 'DOBL12',
        'DOBL6', 'DOBL7', 'DOBL13', 'DOBL14'];
    /** Máquinas fuera de la tabla de máquinas de la Night Letter (no suman en el numerador). */
    const EXCLUIDAS_NL = ['TROQ3', // R2105TF (DOBL14) cuenta desde el 14/12 (ingeniería)
        'CTM1', 'CTM2', 'CTM3', 'CTM4', 'CTM5', 'CTM6', 'TROQ2', 'SYSCO'];
    /** Columnas de 30 min del GANT tal y como las nombra el .qvs (valor de la celda de cabecera). */
    const HORAS_GANT = ['0.59375', '0.61458333333333337', '0.63541666666666696', '0.65625', '0.67708333333333304',
        '0.69791666666666696', '0.71875', '0.73958333333333404', '0.76041666666666696', '0.78125', '0.80208333333333404',
        '0.82291666666666696', '0.84375', '0.86458333333333404', '0.88541666666666696', '0.906250000000001',
        '0.92708333333333404', '0.94791666666666696', '0.968750000000001', '0.98958333333333404', '1.0104166666666701',
        '1.03125', '1.0520833333333299', '1.0729166666666701', '1.09375', '1.1145833333333299', '1.1354166666666701',
        '1.15625', '1.1770833333333299', '1.1979166666666701', '1.21875', '1.2395833333333299', '1.2604166666666701',
        '1.28125', '1.3020833333333399', '1.3229166666666701', '1.34375', '1.3645833333333399', '1.3854166666666701',
        '1.40625', '1.4270833333333399', '1.4479166666666701', '1.46875', '1.4895833333333399', '1.5104166666666701',
        '1.53125', '1.5520833333333299', '1.5729166666666601'];
    const FILA_CABECERA_GANT = 368; // 'header is 367 lines'
    const CACHE_DIR = __DIR__ . '/../cache/plan_nl';
    const CACHE_VER = 'v2'; // v2 (2026-12-14): R2105TF (DOBL14) entra en el plan

    /** Turno (T/N/M) de una casilla de 15 min, mismo corte que el .qvs. */
    private static function turnoDe(float $h): string
    {
        if ($h >= 0.59375 && $h < 0.9375) return 'T';
        if ($h >= 0.9375 && $h < 1.24) return 'N';
        if ($h >= 1.24 && $h < 1.59375) return 'M';
        return '';
    }

    private static function codExcel($nombre): string
    {
        $k = mb_strtoupper(trim((string)$nombre), 'UTF-8');
        return self::MAP_EXCEL[$k] ?? $k;
    }

    /** Referencia como texto comparable con cfg_producto.Cod_producto (los números del Excel llegan como float). */
    public static function ref($v): string
    {
        if (is_float($v) && floor($v) == $v && abs($v) < 1e15) return (string)(int)$v;
        return trim((string)$v);
    }

    /**
     * Ficheros de planificación ['Y-m-d' => ruta] (nombre acabado en dd.mm.aaaa.xlsm, sin 'Copia de' ni
     * temporales '~$'), hasta $hoy. Si la carpeta de red no está, los del caché local.
     */
    public static function ficheros(string $hoy): array
    {
        $out = [];
        $base = PlanExcelReader::excelBase();
        $lista = $base !== '' ? (glob($base . DIRECTORY_SEPARATOR . '*.xlsm') ?: []) : [];
        if (!$lista) $lista = glob(PlanExcelReader::CACHE_DIR . '/*.xlsm') ?: [];
        foreach ($lista as $f) {
            $n = basename($f);
            if (strpos($n, '~$') === 0 || stripos($n, 'Copia de') === 0) continue;
            if (!preg_match('/(\d{2})\.(\d{2})\.(\d{4})\.xlsm$/i', $n, $m) || !checkdate((int)$m[2], (int)$m[1], (int)$m[3])) continue;
            $ymd = "$m[3]-$m[2]-$m[1]";
            if ($ymd > $hoy) continue;
            if (!isset($out[$ymd]) || filemtime($f) > filemtime($out[$ymd])) $out[$ymd] = $f;
        }
        ksort($out);
        return $out;
    }

    /** Map_Dias del fichero $ymd: días sin fichero hasta el siguiente (el último: regla de fin de semana). */
    private static function dias(string $ymd, array $fechas): int
    {
        $i = array_search($ymd, $fechas, true);
        if ($i !== false && isset($fechas[$i + 1])) $sig = $fechas[$i + 1];
        else {
            $wd = (int)date('N', strtotime($ymd)); // 5 = viernes, 6 = sábado
            $sig = date('Y-m-d', strtotime($ymd . ($wd === 5 ? ' +3 day' : ($wd === 6 ? ' +2 day' : ' +1 day'))));
        }
        return (int)round((strtotime($sig) - strtotime($ymd)) / 86400) - 1;
    }

    /**
     * Lee un fichero: pedidos de 'REV P.A.' y casillas del GANT.
     * @return array ['pedidos' => [cod|id => [cod,id,ref,ud]], 'casillas' => [[cod, orden, turno, diaSig(bool)]...]]
     */
    public static function leerFichero(string $ruta, string $ymd): array
    {
        if (!is_dir(self::CACHE_DIR)) @mkdir(self::CACHE_DIR, 0777, true);
        $cache = self::CACHE_DIR . "/{$ymd}_" . self::CACHE_VER . '.json';
        if (file_exists($cache) && filemtime($cache) >= filemtime($ruta)) {
            $c = json_decode(file_get_contents($cache), true);
            if (is_array($c)) return $c;
        }
        // El fichero exacto que lee el QlikView (ficheros(): sin 'Copia de'); la caché JSON evita releerlo.
        $local = $ruta;
        require_once __DIR__ . '/../vendor/autoload.php';
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($local);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly(['REV P.A.', 'PLANIFICACIÓN']);
        $wb = $reader->load($local);
        $val = function ($s, string $c) {
            $cell = $s->getCell($c);
            $v = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
            return is_string($v) && trim($v) === '' ? null : $v;
        };
        $filtro = array_flip(self::FILTRO);

        $pedidos = [];
        $rev = $wb->getSheetByName('REV P.A.');
        if ($rev) {
            // Columnas por su rótulo de la fila 1 ('embedded labels').
            $col = [];
            $maxCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($rev->getHighestColumn());
            for ($i = 1; $i <= $maxCol; $i++) {
                $l = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
                $t = $val($rev, "{$l}1");
                if (is_string($t) && !isset($col[trim($t)])) $col[trim($t)] = $l;
            }
            $maxRow = $rev->getHighestDataRow();
            foreach (['ID', 'MAQUINA', 'REFERENCIA', 'PLANIFICADO'] as $k) if (!isset($col[$k])) $maxRow = 0;
            for ($r = 2; $r <= $maxRow; $r++) {
                $maq = $val($rev, $col['MAQUINA'] . $r);
                if ($maq === null) continue;
                $cod = self::codExcel($maq);
                if (!isset($filtro[$cod])) continue;
                $ref = $val($rev, $col['REFERENCIA'] . $r);
                $ud = $val($rev, $col['PLANIFICADO'] . $r);
                if ($ref === null || self::ref($ref) === '0' || !is_numeric($ud) || (float)$ud == 0.0) continue;
                $id = $val($rev, $col['ID'] . $r);
                $id = is_numeric($id) ? self::ref((float)$id) : trim((string)$id);
                $pedidos["$cod|$id"] = ['cod' => $cod, 'id' => $id, 'ref' => self::ref($ref), 'ud' => (float)$ud];
            }
        }

        $casillas = [];
        $pl = $wb->getSheetByName('PLANIFICACIÓN');
        if ($pl) {
            $h0 = self::FILA_CABECERA_GANT;
            $maxRow = $pl->getHighestDataRow();
            $pasoQ = 15 / 24 / 60;
            for ($r = $h0 + 1; $r <= $maxRow; $r++) {
                $g = $val($pl, "A$r");
                if ($g === null) continue;
                $cod = self::codExcel($g);
                if (!isset($filtro[$cod])) continue;
                foreach (self::HORAS_GANT as $i => $hTxt) {
                    $l = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 3); // C = 14:15
                    $o = $val($pl, "$l$r");
                    if ($o === null || (is_numeric($o) && (float)$o == 0.0)) continue;
                    $orden = is_numeric($o) ? self::ref((float)$o) : trim((string)$o);
                    for ($k = 0; $k < 2; $k++) { // cada media hora son dos casillas de 15 min
                        $t = self::turnoDe((float)$hTxt + $pasoQ * $k);
                        if ($t !== '') $casillas[] = [$cod, $orden, $t];
                    }
                }
            }
        }
        $out = ['pedidos' => $pedidos, 'casillas' => $casillas];
        @file_put_contents($cache, json_encode($out));
        return $out;
    }

    /**
     * Plan por (jornada, turno, máquina, artículo) de las jornadas $desde..$hasta.
     * @return array ["Y-m-d|T|COD|REF" => uds]
     */
    public static function plan(string $desde, string $hasta): array
    {
        $hoy = date('Y-m-d');
        $fich = self::ficheros($hoy);
        $fechas = array_keys($fich);
        $out = [];
        foreach ($fich as $ymd => $ruta) {
            // Solo los ficheros que pueden aportar: Tarde = su jornada; Noche/Mañana ≤ 1 + días sin fichero después.
            if ($ymd > $hasta) continue;
            $dias = self::dias($ymd, $fechas);
            $diaNM = date('Y-m-d', strtotime("$ymd +" . ($dias + 1) . ' day'));
            if ($diaNM < $desde) continue;
            $f = self::leerFichero($ruta, $ymd);
            $n = [];
            foreach ($f['casillas'] as [$cod, $orden]) { $k = "$cod|$orden"; $n[$k] = ($n[$k] ?? 0) + 1; }
            foreach ($f['casillas'] as [$cod, $orden, $t]) {
                $p = $f['pedidos']["$cod|$orden"] ?? null;
                if (!$p) continue;
                $dia = $t === 'T' ? $ymd : $diaNM;
                if ($dia < $desde || $dia > $hasta) continue;
                $k = "$dia|$t|$cod|{$p['ref']}";
                $out[$k] = ($out[$k] ?? 0) + $p['ud'] / $n["$cod|$orden"];
            }
        }
        return $out;
    }

    /** Producción OK de MAPEX por (jornada, turno, máquina, artículo). */
    public static function produccion(string $desde, string $hasta): array
    {
        $rows = fetchAll('mapex', "
            SELECT CONVERT(varchar(10), CAST(hp.Dia_productivo AS DATE), 23) AS d, ct.Cod_turno AS t,
                   LTRIM(RTRIM(mq.Cod_maquina)) AS cod, LTRIM(RTRIM(ISNULL(pr.Cod_producto, ''))) AS ref,
                   SUM(hp.Unidades_ok) AS ok
            FROM his_prod hp
            INNER JOIN cfg_maquina mq ON mq.Id_maquina = hp.Id_maquina
            INNER JOIN cfg_turno ct ON ct.Id_turno = hp.Id_turno
            LEFT JOIN his_fase fa ON fa.Id_his_fase = hp.Id_his_fase
            LEFT JOIN his_of o ON o.Id_his_of = fa.Id_his_of
            LEFT JOIN cfg_producto pr ON pr.Id_producto = o.Id_producto
            WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND ISNULL(hp.Unidades_ok, 0) <> 0
            GROUP BY CAST(hp.Dia_productivo AS DATE), ct.Cod_turno, mq.Cod_maquina, pr.Cod_producto", [$desde, $hasta]);
        $out = [];
        foreach ($rows as $r) {
            $k = "{$r['d']}|{$r['t']}|{$r['cod']}|{$r['ref']}";
            $out[$k] = ($out[$k] ?? 0) + (float)$r['ok'];
        }
        return $out;
    }

    /** Máquinas que suman en el numerador: activas en MAPEX menos las excluidas de la Night Letter. */
    public static function maquinasNumerador(): array
    {
        static $memo = null;
        if ($memo !== null) return $memo;
        $out = ['BT' => 'BT'];
        foreach (fetchAll('mapex', "SELECT Cod_maquina, Desc_maquina FROM cfg_maquina WHERE Activo = 1") as $r) {
            $c = trim((string)$r['Cod_maquina']);
            if (!in_array($c, self::EXCLUIDAS_NL, true)) $out[$c] = trim((string)$r['Desc_maquina']);
        }
        return $memo = $out;
    }

    /**
     * Plan Attainment por máquina, con el detalle por artículo y jornada que lo justifica.
     * @return array [cod => ['cod','maquina','plan','prod','attain','plan_attainment','en_numerador',
     *                        'articulos' => [['fecha','ref','plan','ok','attain']...]]]
     */
    public static function porMaquina(string $desde, string $hasta, array $turnos): array
    {
        $num = self::maquinasNumerador();
        $out = [];
        foreach (self::filas($desde, $hasta, $turnos) as [$d, $cod, $ref, $p, $ok, $att, $enNum]) {
            $out[$cod] ??= ['cod' => $cod, 'maquina' => $num[$cod] ?? $cod, 'plan' => 0.0, 'prod' => 0.0, 'attain' => 0.0,
                            'en_numerador' => $enNum, 'articulos' => []];
            $out[$cod]['plan'] += $p; $out[$cod]['attain'] += $att;
            if ($p > 0) $out[$cod]['prod'] += $ok;
            $out[$cod]['articulos'][] = ['fecha' => $d, 'ref' => $ref, 'plan' => round($p, 1), 'ok' => round($ok), 'attain' => round($att, 1)];
        }
        foreach ($out as &$m) {
            $m['plan_attainment'] = $m['plan'] > 0 ? round($m['attain'] / $m['plan'], 4) : null;
            usort($m['articulos'], fn($a, $b) => [$a['fecha'], $b['plan']] <=> [$b['fecha'], $a['plan']]);
        }
        unset($m);
        ksort($out, SORT_NATURAL);
        return $out;
    }

    /**
     * Filas que suman en el Plan Attainment, sin redondear: [jornada, cod, ref, plan, ok, atendido, en_numerador].
     * Una por (jornada, máquina, artículo) con plan, o con OK negativo de una máquina del numerador (resta).
     * Memorizado por petición; un subrango de un rango ya calculado con los mismos turnos se filtra de él.
     */
    public static function filas(string $desde, string $hasta, array $turnos): array
    {
        static $memo = [];
        sort($turnos);
        $tk = implode(',', $turnos);
        if (isset($memo["$desde|$hasta|$tk"])) return $memo["$desde|$hasta|$tk"];
        foreach ($memo as $k => $rows) {
            [$d0, $h0, $t0] = explode('|', $k, 3);
            if ($t0 === $tk && $d0 <= $desde && $h0 >= $hasta) {
                return $memo["$desde|$hasta|$tk"] = array_values(array_filter($rows, fn($r) => $r[0] >= $desde && $r[0] <= $hasta));
            }
        }
        $plan = self::plan($desde, $hasta);
        $prod = self::produccion($desde, $hasta);
        $num = self::maquinasNumerador();
        $tur = array_flip($turnos);
        $acc = []; // dia|cod|ref → [plan, ok]
        foreach ([[$plan, 0], [$prod, 1]] as [$src, $i]) foreach ($src as $k => $v) {
            [$d, $t, $cod, $ref] = explode('|', $k, 4);
            if (!isset($tur[$t])) continue;
            $kk = "$d|$cod|$ref";
            $acc[$kk] ??= [0.0, 0.0];
            $acc[$kk][$i] += $v;
        }
        $out = [];
        foreach ($acc as $k => [$p, $ok]) {
            [$d, $cod, $ref] = explode('|', $k, 3);
            $enNum = isset($num[$cod]);
            if ($p == 0.0 && (!$enNum || $ok >= 0)) continue; // sin plan no suma (salvo OK negativo, que sí resta)
            $out[] = [$d, $cod, $ref, $p, $ok, $enNum ? min($p, $ok) : 0.0, $enNum];
        }
        return $memo["$desde|$hasta|$tk"] = $out;
    }
}
