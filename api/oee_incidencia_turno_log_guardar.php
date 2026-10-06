<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/Db.php';

/**
 * Añade una anotación general de incidencia al turno/día del Informe OEE
 * Turno (no ligada a una máquina concreta). A diferencia de
 * oee_incidencia_turno_guardar.php, esto es un INSERT puro: cada nota
 * queda archivada tal cual, sin edición ni borrado posterior.
 *
 * No hay login en oee_unificado_v2.html, así que `operario` es el texto
 * libre que el operario/responsable indica en la cabecera del informe.
 *
 * POST application/json | application/x-www-form-urlencoded
 * Campos:
 *   - fecha        (req, YYYY-MM-DD)  jornada productiva
 *   - turno        (req, M|T|N)
 *   - incidencia   (req, texto libre, no vacío)
 *   - operario     (opcional; texto libre)
 *
 * Respuesta: { ok: true, data: { id, fecha, turno, incidencia, operario, created_at } }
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
    $incidencia = trim((string)($payload['incidencia'] ?? ''));
    $operario = trim((string)($payload['operario'] ?? ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida (YYYY-MM-DD)');
    if (!in_array($turno, ['M', 'T', 'N'], true)) jsonError('turno inválido (M, T o N)');
    if ($incidencia === '') jsonError('incidencia requerida');
    if (strlen($incidencia) > 10000) jsonError('incidencia demasiado larga (máx. 10000 caracteres)');
    if (strlen($operario) > 100) jsonError('operario demasiado largo (máx. 100 caracteres)');

    $row = Db::pgFetchOne(
        'INSERT INTO oee_incidencia_turno_log (fecha, turno, incidencia, operario)
         VALUES (?, ?, ?, ?)
         RETURNING id, fecha, turno, incidencia, operario, created_at',
        [$fecha, $turno, $incidencia, $operario !== '' ? $operario : null]
    );

    jsonOk($row);
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
