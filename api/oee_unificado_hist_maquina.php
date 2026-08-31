<?php
/**
 * Histograma de motivos de disponibilidad de UNA máquina en un rango.
 *
 * Datos directos desde MAPEX (his_prod_paro + cfg_paro). Devuelve los
 * motivos con sus horas totales y % sobre el total, ordenados de mayor
 * a menor (pareto). Pensado para un gráfico de barras horizontales.
 *
 * GET parámetros:
 *   cod_maquina   (obligatorio)   Cod_maquina de cfg_maquina
 *   modo          jornada|rango   Default: jornada (ver resolverRango en includes/helpers.php)
 *   fecha_desde   (Y-m-d)         Jornada inicial. Default: hoy - 30 días
 *   fecha_hasta   (Y-m-d)         Jornada final.   Default: hoy
 *   turnos        (CSV M,T,N)     Default: todos
 *   desde_dt      (Y-m-d H:i)     Modo rango: inicio del rango continuo
 *   hasta_dt      (Y-m-d H:i)     Modo rango: fin del rango (excluido)
 *   hora_desde    (HH:MM, legado) Franja horaria diaria; solo se aplica si NO
 *   hora_hasta    (HH:MM, legado) llega 'modo'. Fin excluido; si hora_desde >
 *                                 hora_hasta la franja cruza medianoche (noche).
 *
 * El "día" es la JORNADA laboral ((D-1) 22:30 → D 22:30), igual que F_his_ct /
 * Dia_productivo en el resto del v2. Hasta 2026-08-31 este endpoint filtraba por
 * día natural y sus cifras no cuadraban con el panel principal.
 *
 * Salida:
 *   {
 *     "cod_maquina": "DOBL3",
 *     "desc_maquina": "BUCH GRANDE",
 *     "fecha_desde": "2026-05-09",
 *     "fecha_hasta": "2026-06-08",
 *     "total_horas": 124.5,
 *     "motivos": [
 *       {"motivo": "Avería mecánica", "horas": 45.3, "pct": 36.4},
 *       ...
 *     ]
 *   }
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

set_error_handler(function ($s, $m, $f, $l) {
    if (!(error_reporting() & $s)) return false;
    if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); http_response_code(500); }
    echo json_encode(['ok' => false, 'error' => 'PHP: ' . $m . ' (' . basename($f) . ':' . $l . ')']);
    exit;
});

try {
    // Acepta cod_maquina o desc_maquina opcionales. Si NO se pasa ninguno,
    // el histograma agrega todas las máquinas (Cod_maquina != excluidos);
    // el frontend usa esto como "vista global por máquina".
    $cod  = trim((string)getParam('cod_maquina', ''));
    $desc = trim((string)getParam('desc_maquina', ''));
    // Selección múltiple opcional (separador '||', que evita choques con
    // descripciones que contengan comas). Solo se aplica cuando NO se pasó
    // cod_maquina ni desc_maquina (vista "global").
    //   - desc_maquinas_in   → filtra a SOLO esas máquinas.
    //   - desc_maquinas_excl → filtra EXCLUYENDO esas máquinas.
    $maqIn   = [];
    $maqExcl = [];
    $rawIn   = trim((string)getParam('desc_maquinas_in', ''));
    $rawExcl = trim((string)getParam('desc_maquinas_excl', ''));
    if ($rawIn !== '') {
        $maqIn = array_values(array_filter(array_map('trim', explode('||', $rawIn))));
    }
    if ($rawExcl !== '') {
        $maqExcl = array_values(array_filter(array_map('trim', explode('||', $rawExcl))));
    }
    // "Todas las máquinas" desde el punto de vista del render: vista global
    // (con o sin recorte por maqIn/maqExcl). Una máquina específica con
    // cod/desc se trata como vista mono-máquina.
    $todasLasMaquinas = ($cod === '' && $desc === '');

    // Filtro temporal unificado (modo jornada / rango continuo): resolverRango lee
    // modo, fecha_desde/hasta, turnos, desde_dt/hasta_dt y la franja legado hora_*
    // (en modo rango con parámetros inválidos ya responde 400). Se conservan los
    // defaults históricos de este endpoint (hoy-30d .. hoy).
    $rango  = resolverRango([
        'fdesde_default' => date('Y-m-d', strtotime('-30 days')),
        'fhasta_default' => date('Y-m-d'),
    ]);
    $fdesde = $rango['fdesde'];   // jornadas cubiertas (en modo rango, derivadas de desde_dt/hasta_dt)
    $fhasta = $rango['fhasta'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida', 400);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida', 400);
    $turnos = $rango['turnos'];

    // Franja horaria diaria (legado): resolverRango ya exige ambas HH:MM y distintas,
    // y la deja vacía cuando llega 'modo' (en modo rango no tiene sentido).
    // Si hora_desde > hora_hasta la franja cruza medianoche (noche de la jornada).
    $horaFiltroActivo = ($rango['hora_desde'] !== '');
    $horaIni = $horaFiltroActivo ? $rango['hora_desde'] : null;
    $horaFin = $horaFiltroActivo ? $rango['hora_hasta'] : null;
    $horaCruzaMedia   = $horaFiltroActivo && ($horaIni > $horaFin);
    // etiquetaRango (helpers) no conoce la franja legado: sin esto rango_efectivo
    // anunciaría jornadas completas cuando el filtro real es la franja.
    if ($horaFiltroActivo) {
        $rango['etiqueta'] .= " · franja {$horaIni}→{$horaFin} de cada jornada";
    }

    // Resolver cod/desc para mostrar título completo. Si llegó solo uno,
    // sacamos el otro de cfg_maquina (si existe en MAPEX).
    if (!$todasLasMaquinas) {
        if ($cod !== '' && $desc === '') {
            $r = fetchAll('mapex',
                "SELECT Desc_maquina FROM cfg_maquina WHERE Cod_maquina = ?", [$cod]);
            $desc = $r ? (string)($r[0]['Desc_maquina'] ?? $cod) : $cod;
        } elseif ($desc !== '' && $cod === '') {
            $r = fetchAll('mapex',
                "SELECT Cod_maquina FROM cfg_maquina WHERE Desc_maquina = ?", [$desc]);
            $cod = $r ? (string)($r[0]['Cod_maquina'] ?? $desc) : $desc;
        }
    }

    // NOTA: se INCLUYE CERRADA (Cod_paro=11) en el histograma para poder ver los
    // intervalos en que la máquina estuvo cerrada (se pintan en gris en el front).
    // El filtro temporal se añade más abajo ("Filtro temporal sobre el paro").
    $where = [
        "hpp.Fecha_fin IS NOT NULL",
    ];
    $params = [];

    if ($todasLasMaquinas) {
        $where[] = "mq.Cod_maquina NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')";
    } elseif (!empty($maqIn)) {
        // Selección múltiple: solo estas máquinas (siempre excluye auxiliares).
        $ph = implode(',', array_fill(0, count($maqIn), '?'));
        $where[] = "mq.Desc_maquina IN ($ph)";
        $where[] = "mq.Cod_maquina NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')";
        $params  = array_merge($params, $maqIn);
    } elseif (!empty($maqExcl)) {
        // Selección múltiple: todas EXCEPTO estas + las auxiliares.
        $ph = implode(',', array_fill(0, count($maqExcl), '?'));
        $where[] = "mq.Desc_maquina NOT IN ($ph)";
        $where[] = "mq.Cod_maquina NOT IN ('Improductivos','AUX000','AUXI1','SOLD4','SOLD5')";
        $params  = array_merge($params, $maqExcl);
    } elseif ($cod !== '' && $desc !== '' && $cod !== $desc) {
        // Tenemos ambos resueltos: usamos código (más fiable)
        $where[] = "mq.Cod_maquina = ?";
        $params[] = $cod;
    } elseif ($cod !== '') {
        $where[] = "mq.Cod_maquina = ?";
        $params[] = $cod;
    } else {
        $where[] = "mq.Desc_maquina = ?";
        $params[] = $desc;
    }
    if (!empty($turnos)) {
        $ph = implode(',', array_fill(0, count($turnos), '?'));
        $where[] = "ct.Cod_turno IN ($ph)";
        $params = array_merge($params, $turnos);
    }

    // ── Filtro temporal sobre el paro ────────────────────────────────
    //   · Modo jornada: CAST(hp.Dia_productivo AS DATE) BETWEEN fdesde AND fhasta.
    //     Es el mismo criterio que F_his_ct y el resto de módulos del v2, así que
    //     las cifras cuadran con el panel principal. MAPEX corta his_prod exactamente
    //     a las 22:30:00, luego equivale a hpp.Fecha_ini ∈ [(fdesde-1) 22:30, fhasta 22:30).
    //     (Hasta 2026-08-31 se filtraba por día natural: CAST(hpp.Fecha_ini AS DATE).)
    //   · Modo rango: hpp.Fecha_ini ∈ [desde_dt, hasta_dt) (rango continuo).
    //   · Franja diaria legado (hora_* sin 'modo'): filtroFechaHora, que atribuye una
    //     franja que cruza medianoche (22:30→06:00) a la jornada SIGUIENTE, como
    //     OeeHorario y el panel principal (antes aquí se desplazaba al revés).
    if ($horaFiltroActivo) {
        [$fSql, $fParams] = filtroFechaHora('hpp.Fecha_ini', $fdesde, $fhasta, $horaIni, $horaFin);
    } else {
        [$fSql, $fParams] = filtroJornadaOrRango('hp.Dia_productivo', 'hpp.Fecha_ini', $rango);
    }
    $where[] = $fSql;
    $params  = array_merge($params, $fParams);

    // Para el cronograma necesitamos los EVENTOS individuales (un paro =
    // una fila), no un agregado por motivo. Cada evento se pintará como un
    // rectángulo en el timeline de su máquina, coloreado por motivo. TOP
    // 5000 protege contra rangos demasiado grandes — si se alcanza, el
    // frontend muestra un aviso pidiendo afinar filtros.
    $LIMITE_EVENTOS = 5000;
    $sql = "SELECT TOP $LIMITE_EVENTOS
                   cp.Desc_paro    AS motivo,
                   mq.Cod_maquina  AS cod_maquina,
                   mq.Desc_maquina AS desc_maquina,
                   prod.Cod_producto  AS cod_referencia,
                   prod.Desc_producto AS referencia,
                   ac.Desc_actividad  AS actividad,
                   hpp.Fecha_ini   AS fecha_ini,
                   hpp.Fecha_fin   AS fecha_fin,
                   DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) AS segundos
            FROM his_prod_paro hpp
            INNER JOIN cfg_paro    cp  ON cp.Id_paro     = hpp.Id_paro
            INNER JOIN his_prod    hp  ON hp.Id_his_prod = hpp.Id_his_prod
            INNER JOIN cfg_maquina mq  ON mq.Id_maquina  = hp.Id_maquina
            INNER JOIN cfg_turno   ct  ON ct.Id_turno    = hp.Id_turno
            LEFT  JOIN cfg_actividad ac ON ac.Id_actividad = hp.Id_actividad
            LEFT  JOIN his_fase    fa  ON fa.Id_his_fase = hp.Id_his_fase
            LEFT  JOIN his_of      o   ON o.Id_his_of    = fa.Id_his_of
            LEFT  JOIN cfg_producto prod ON prod.Id_producto = o.Id_producto
            WHERE " . implode(' AND ', $where) . "
              AND DATEDIFF(SECOND, hpp.Fecha_ini, hpp.Fecha_fin) > 0
            ORDER BY hpp.Fecha_ini, mq.Desc_maquina, hpp.Id_his_prod_paro"; // desempate determinista: muchos paros empiezan a las 22:30:00 exactas

    $rows = fetchAll('mapex', $sql, $params);

    // Construcción de la respuesta:
    //   - $eventos: lista plana de paros con ini/fin/motivo/máquina.
    //   - $totMot:  acumulado de segundos por motivo (para leyenda + Pareto).
    //   - $totMaq:  acumulado por máquina (para ordenar filas del timeline).
    // El "nombre_maquina" usa Desc_maquina (fallback Cod_maquina) para
    // coincidir con lo que el usuario ve en pantalla.
    $eventos = [];
    $totMot  = [];
    $totMaq  = [];
    $totSeg  = 0;
    foreach ($rows as $r) {
        $mot  = (string)($r['motivo'] ?: '(sin nombre)');
        $nMaq = trim((string)($r['desc_maquina'] ?? '')) ?: (string)$r['cod_maquina'];
        $seg  = (int)$r['segundos'];
        // Las fechas vienen como strings 'YYYY-MM-DD HH:MM:SS[.fff]'.
        // Normalizamos a 'YYYY-MM-DD HH:MM:SS' para que Date() del navegador
        // las parsee bien (sin zona horaria — se interpretan como locales).
        $ini = substr((string)$r['fecha_ini'], 0, 19);
        $fin = substr((string)$r['fecha_fin'], 0, 19);
        $ref = trim((string)($r['referencia'] ?? '')) ?: (trim((string)($r['cod_referencia'] ?? '')) ?: '(sin referencia)');
        $eventos[] = [
            'maquina'     => $nMaq,
            'motivo'      => $mot,
            'referencia'  => $ref,
            'actividad'   => trim((string)($r['actividad'] ?? '')),
            'inicio'      => $ini,
            'fin'         => $fin,
            'segundos'    => $seg,
        ];
        $totMot[$mot]  = ($totMot[$mot]  ?? 0) + $seg;
        $totMaq[$nMaq] = ($totMaq[$nMaq] ?? 0) + $seg;
        $totSeg += $seg;
    }

    // Listas auxiliares (motivos ordenados por total DESC — el orden se
    // usa también para asignar el color/posición de cada motivo en el
    // chart frontend). Máquinas también DESC por horas acumuladas.
    arsort($totMot);
    arsort($totMaq);

    $motivos = [];
    foreach ($totMot as $mot => $seg) {
        $motivos[] = [
            'motivo' => $mot,
            'horas'  => round($seg / 3600, 2),
            'pct'    => $totSeg > 0 ? round($seg / $totSeg * 100, 2) : 0,
        ];
    }
    $maquinas = [];
    foreach ($totMaq as $nMaq => $seg) {
        $maquinas[] = [
            'maquina' => $nMaq,
            'horas'   => round($seg / 3600, 2),
        ];
    }

    jsonOk([
        'cod_maquina'           => $cod,
        'desc_maquina'          => $desc,
        'todas_las_maquinas'    => $todasLasMaquinas,
        'fecha_desde'           => $fdesde,
        'fecha_hasta'           => $fhasta,
        'turnos'                => $turnos ?: ['M','T','N'],
        'hora_desde'            => $horaFiltroActivo ? $horaIni : null,
        'hora_hasta'            => $horaFiltroActivo ? $horaFin : null,
        'hora_cruza_medianoche' => $horaCruzaMedia,
        'total_horas'           => round($totSeg / 3600, 2),
        'motivos'               => $motivos,
        'maquinas'              => $maquinas,
        'eventos'               => $eventos,
        'eventos_limitados'     => count($rows) >= $LIMITE_EVENTOS,
        'rango_efectivo'        => rangoEfectivoJson($rango),
    ]);

} catch (\Throwable $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
