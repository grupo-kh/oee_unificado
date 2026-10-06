<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/Db.php';

/**
 * Guarda (upsert) la incidencia de una referencia fabricada en una máquina
 * durante un turno, dentro del Informe OEE Turno. Autosave por campo desde
 * el frontend (al perder el foco del textarea), sin estado de "cierre" de
 * informe: cada fila es independiente.
 *
 * No hay login en oee_unificado_v2.html, así que `operario` es el texto
 * libre que el operario/responsable indica en la cabecera del informe.
 *
 * POST application/json | application/x-www-form-urlencoded
 * Campos:
 *   - fecha        (req, YYYY-MM-DD)  jornada productiva
 *   - turno        (req, M|T|N)
 *   - cod_maquina  (req)
 *   - cod_producto (opcional; '' si la referencia no tiene código)
 *   - incidencia   (opcional; texto libre, se guarda tal cual, incluso vacío para borrar)
 *   - operario     (opcional; texto libre)
 *
 * Respuesta: { ok: true, data: { guardado: true } }
 */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Método no permitido', 405);
}

$payload = [];
$ct = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($ct, 'application/json') !== false) {
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw, true);
    if (!is_array($payload)) $payload = [];
} else {
    $payload = $_POST;
}

try {
    $fecha = trim((string)($payload['fecha'] ?? ''));
    $turno = strtoupper(trim((string)($payload['turno'] ?? '')));
    $codMaquina = trim((string)($payload['cod_maquina'] ?? ''));
    $codProducto = trim((string)($payload['cod_producto'] ?? ''));
    $incidencia = (string)($payload['incidencia'] ?? '');
    $operario = trim((string)($payload['operario'] ?? ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida (YYYY-MM-DD)');
    if (!in_array($turno, ['M', 'T', 'N'], true)) jsonError('turno inválido (M, T o N)');
    if ($codMaquina === '') jsonError('cod_maquina requerido');
    // Límite razonable para evitar payloads desmedidos (la columna es TEXT, sin límite en BD).
    if (strlen($incidencia) > 10000) jsonError('incidencia demasiado larga (máx. 10000 caracteres)');
    if (strlen($operario) > 100) jsonError('operario demasiado largo (máx. 100 caracteres)');

    Db::pgExec(
        'INSERT INTO oee_incidencia_turno (fecha, turno, cod_maquina, cod_producto, incidencia, operario, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, now())
         ON CONFLICT (fecha, turno, cod_maquina, cod_producto)
         DO UPDATE SET incidencia = EXCLUDED.incidencia,
                       operario   = EXCLUDED.operario,
                       updated_at = now()',
        [$fecha, $turno, $codMaquina, $codProducto, $incidencia, $operario !== '' ? $operario : null]
    );

    jsonOk(['guardado' => true]);
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
