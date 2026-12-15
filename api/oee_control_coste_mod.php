<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/Db.php';
require_once __DIR__ . '/../lib/ControlCosteMod.php';

/**
 * Revisión de Operaciones → "Control coste M. Obra" (sustituye a Control_Costes_MOD.xlsx).
 *
 * GET  ?mode=periodo&fecha_desde=YYYY-MM-DD&fecha_hasta=YYYY-MM-DD
 *        → KPI por sección (SEC09/SEC02), serie diaria, máquinas, detalle, operarios, sin precio.
 * GET  ?mode=evolucion&hasta=YYYY-MM-DD[&semanas=12]  → evolución semanal por sección.
 * GET  ?mode=parametros                                  → parámetros + info de precios.
 * POST ?mode=parametros  (JSON con los parámetros)       → guarda y devuelve los parámetros.
 * GET  ?mode=referencias                                → todas las referencias (con precio y detectadas) para el formulario.
 * POST ?mode=precios     (JSON {cambios:[{cod,precio,desde,antes}]}) → guarda precios con fecha de vigencia.
 * POST ?mode=borrar_tramo (JSON {cod,desde,antes})       → borra un tramo de vigencia (no el único).
 */

function ccmFecha($f): bool {
    return is_string($f) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        && $f >= ControlCosteMod::FECHA_MIN && $f <= date('Y-m-d', strtotime('+1 day'));
}

header('Content-Type: application/json; charset=utf-8');
try {
    $mode = is_string($_GET['mode'] ?? null) ? $_GET['mode'] : 'periodo';
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($mode === 'parametros' && $metodo === 'POST') {
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($in)) throw new InvalidArgumentException('Cuerpo JSON no válido.');
        echo json_encode(['parametros' => ControlCosteMod::guardarParametros($in), 'precios' => ControlCosteMod::infoPrecios()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mode === 'parametros') {
        echo json_encode(['parametros' => ControlCosteMod::parametros(), 'precios' => ControlCosteMod::infoPrecios(),
                          'maquinas' => ControlCosteMod::maquinasConocidas()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mode === 'referencias') {
        set_time_limit(120);
        ControlCosteMod::detectarEnCache(); // solo jornadas ya descargadas: no consulta MAPEX
        echo json_encode(ControlCosteMod::referencias() + ['precios' => ControlCosteMod::infoPrecios()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mode === 'precios' && $metodo === 'POST') {
        if (!empty($_FILES)) throw new InvalidArgumentException('La carga de precios por Excel se ha sustituido por el formulario «Precios por referencia». Recarga la página (F5).');
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($in) || !is_array($in['cambios'] ?? null)) throw new InvalidArgumentException('Cuerpo JSON no válido.');
        $info = ControlCosteMod::guardarPrecios($in['cambios']);
        echo json_encode(['precios' => $info] + ControlCosteMod::referencias(), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mode === 'borrar_tramo' && $metodo === 'POST') {
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($in)) throw new InvalidArgumentException('Cuerpo JSON no válido.');
        $info = ControlCosteMod::borrarTramo($in['cod'] ?? null, $in['desde'] ?? null, $in['antes'] ?? null);
        echo json_encode(['precios' => $info] + ControlCosteMod::referencias(), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mode === 'evolucion') {
        $hasta = $_GET['hasta'] ?? date('Y-m-d');
        if (!ccmFecha($hasta)) throw new InvalidArgumentException('Fecha no válida (desde ' . ControlCosteMod::FECHA_MIN . ' hasta hoy).');
        $sem = max(4, min(26, (int)($_GET['semanas'] ?? 12)));
        set_time_limit(280);
        echo json_encode(ControlCosteMod::evolucion($hasta, $sem), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mode === 'periodo') {
        $desde = $_GET['fecha_desde'] ?? $_GET['fecha'] ?? null;
        $hasta = $_GET['fecha_hasta'] ?? $desde;
        if (!ccmFecha($desde) || !ccmFecha($hasta)) throw new InvalidArgumentException('Fechas no válidas (desde ' . ControlCosteMod::FECHA_MIN . ' hasta hoy).');
        if ($desde > $hasta) throw new InvalidArgumentException('La fecha "desde" es posterior a "hasta".');
        if (count(ControlCosteMod::dias($desde, $hasta)) > ControlCosteMod::RANGO_MAX_DIAS)
            throw new InvalidArgumentException('El periodo no puede superar ' . ControlCosteMod::RANGO_MAX_DIAS . ' días.');
        set_time_limit(280);
        echo json_encode(ControlCosteMod::periodo($desde, $hasta), JSON_UNESCAPED_UNICODE);
        exit;
    }
    throw new InvalidArgumentException('Modo no válido.');
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('oee_control_coste_mod: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Error al calcular el control de coste de MOD. Consulta el log del servidor.'], JSON_UNESCAPED_UNICODE);
}
