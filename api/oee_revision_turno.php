<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';

/**
 * "Revisión de Operaciones" (módulo oculto tras "Rango") — pestaña "Reunión de turno".
 * Equivalente en vivo de Revision_turno/Doblado_CNC/Soldadura/Termoconformado del Excel
 * de referencia. Solo 3 grupos soportados (Corte/Troquelado y Montaje fuera de alcance,
 * ver spec revision-operaciones-oculta §1).
 */

const GRUPOS_TURNO_VALIDOS = ['PLANTA', 'DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO'];

function _codMaquinasDeGrupoTurno(string $grupo): array {
    // NOTA: cfg_maquina no tiene columna 'Activa' (confirmado contra el esquema real en
    // Task 3 vía INFORMATION_SCHEMA.COLUMNS) — la columna correcta es 'Activo'.
    $rows = fetchAll('mapex', "SELECT Cod_maquina FROM cfg_maquina WHERE Activo = 1");
    if ($grupo === 'PLANTA') return array_column($rows, 'Cod_maquina');
    $out = [];
    foreach ($rows as $r) {
        if (PlanAttainmentAgg::maquinaEnGrupoReunion((string)$r['Cod_maquina']) === $grupo) $out[] = $r['Cod_maquina'];
    }
    return $out;
}

/** D/Q/R/OEE de uno o varios turnos/grupo exacto, y PNP en horas. */
function _resumenTurno(string $fecha, array $turnos, array $codMaqs): array {
    if (empty($codMaqs)) return ['pnp' => 0.0, 'num_paros' => 0, 'd' => 0.0, 'q' => 0.0, 'r' => 0.0, 'oee' => 0.0, 'uds_ok' => 0];
    $ph = implode(',', array_fill(0, count($codMaqs), '?'));
    $phT = implode(',', array_fill(0, count($turnos), '?'));
    $rowCt = fetchAll('mapex', "
        SELECT SUM(oee.M) AS M, SUM(oee.M_OKNOK_TEO) AS MOKNOKT, SUM(oee.M_OK_TEO) AS MOKT,
               SUM(oee.PPERF) AS PP, SUM(oee.PCALIDAD) AS PC, SUM(oee.Unidades_OK) AS uds_ok
        FROM F_his_ct('WORKCENTER','DAY','TURNOS, PRODUCTOS', ? + ' 00:00:00', ? + ' 23:59:59', 16) oee
        WHERE oee.WorkGroup IN ($ph) AND oee.Cod_turno IN ($phT)
    ", array_merge([$fecha, $fecha], $codMaqs, $turnos));
    $rowPp = fetchAll('mapex', "
        SELECT SUM(CASE WHEN cp.Id_TipoparoOEE = 1 THEN DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) ELSE 0 END) AS pnp_seg,
               COUNT(*) AS num_paros
        FROM his_prod_paro hpp
        INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
        INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
        INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
        INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
        WHERE CAST(hp.Dia_productivo AS DATE) = ? AND mq.Cod_maquina IN ($ph) AND ct.Cod_turno IN ($phT)
          AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
    ", array_merge([$fecha], $codMaqs, $turnos));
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

try {
    $mode = (string) getParam('mode', 'resumen');
    $fecha = (string) getParam('fecha', date('Y-m-d'));
    // 'turnos' acepta una lista CSV (M,T,N) para analizar varios turnos conjuntamente —
    // mismo convenio que el filtro principal de la pantalla (parámetro `turnos`). Se
    // mantiene 'turno' (singular) como alias de compatibilidad con un único valor.
    $turnosParam = (string) getParam('turnos', (string) getParam('turno', 'M'));
    $turnos = array_values(array_unique(array_filter(
        array_map(fn($t) => strtoupper(trim($t)), explode(',', $turnosParam)),
        fn($t) => in_array($t, ['M', 'T', 'N'], true)
    )));
    $grupo = strtoupper((string) getParam('grupo', 'PLANTA'));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida');
    if (empty($turnos)) jsonError('turno inválido');
    if (!in_array($grupo, GRUPOS_TURNO_VALIDOS, true)) jsonError('grupo inválido');

    $codMaqs = _codMaquinasDeGrupoTurno($grupo);

    if ($mode === 'resumen') {
        $turnoRes = _resumenTurno($fecha, $turnos, $codMaqs);
        $fecha7dDesde = date('Y-m-d', strtotime($fecha . ' -6 days'));
        // Media de 7 días: suma de PNP de los 7 días / 7 (media diaria); D/Q/R/OEE como
        // cociente de las sumas de 7 días (media ponderada), no media de 7 cocientes.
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
            ", array_merge([$fecha7dDesde, $fecha], $codMaqs, $turnos));
            $rowPp7 = fetchAll('mapex', "
                SELECT SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) AS pnp_seg
                FROM his_prod_paro hpp
                INNER JOIN cfg_paro    cp ON cp.Id_paro     = hpp.Id_paro
                INNER JOIN his_prod    hp ON hp.Id_his_prod = hpp.Id_his_prod
                INNER JOIN cfg_maquina mq ON mq.Id_maquina  = hp.Id_maquina
                INNER JOIN cfg_turno   ct ON ct.Id_turno    = hp.Id_turno
                WHERE CAST(hp.Dia_productivo AS DATE) BETWEEN ? AND ? AND mq.Cod_maquina IN ($ph) AND ct.Cod_turno IN ($phT)
                  AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
            ", array_merge([$fecha7dDesde, $fecha], $codMaqs, $turnos));
            $M7 = (float)($rowCt7[0]['M'] ?? 0); $MOKNOKT7 = (float)($rowCt7[0]['MOKNOKT'] ?? 0);
            $MOKT7 = (float)($rowCt7[0]['MOKT'] ?? 0); $PP7 = (float)($rowCt7[0]['PP'] ?? 0);
            $pnp7 = (float)($rowPp7[0]['pnp_seg'] ?? 0);
            $MPNP7 = $M7 + $pnp7; $NPERF7 = $MOKNOKT7 + $PP7;
            $d7 = $MPNP7 > 0 ? $M7 / $MPNP7 : 0.0; $q7 = $NPERF7 > 0 ? $MOKT7 / $NPERF7 : 0.0;
            $r7 = $M7 > 0 ? $NPERF7 / $M7 : 0.0;
            $media7d = ['pnp' => round($pnp7 / 3600 / 7, 2), 'd' => round($d7, 4), 'q' => round($q7, 4),
                        'r' => round($r7, 4), 'oee' => round($d7 * $q7 * $r7, 4)];
        }
        jsonOk(['turno' => $turnoRes, 'media_7d' => $media7d]);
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
            WHERE CAST(hp.Dia_productivo AS DATE) = ? AND mq.Cod_maquina IN ($ph) AND ct.Cod_turno IN ($phT)
              AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
            GROUP BY mq.Cod_maquina, mq.Desc_maquina
            HAVING SUM(DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin)) > 0
            ORDER BY pnp_seg DESC
        ", array_merge([$fecha], $codMaqs, $turnos));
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
                WHERE CAST(hp.Dia_productivo AS DATE) = ? AND mq.Cod_maquina = ? AND ct.Cod_turno IN ($phT)
                  AND hpp.Fecha_fin IS NOT NULL AND cp.Id_TipoparoOEE = 1 AND cp.Cod_paro <> 11 -- excluye CERRADA
                GROUP BY cp.Desc_paro
                ORDER BY seg DESC
            ", array_merge([$fecha, $m['cod_maquina']], $turnos));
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
        ", array_merge([$fecha, $fecha], $codMaqs, $turnos));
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
            ", array_merge([$fecha, $fecha, $m['cod_maquina']], $turnos));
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
