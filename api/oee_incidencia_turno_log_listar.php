<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/Db.php';

/**
 * Lista las anotaciones generales de incidencia (oee_incidencia_turno_log)
 * de un turno/día concreto, de más reciente a más antigua. Es el archivo
 * histórico que consulta mantenimiento desde el Informe OEE Turno.
 *
 * GET
 * Parámetros:
 *   - fecha  (req, YYYY-MM-DD)  jornada productiva
 *   - turno  (req, M|T|N)
 *
 * Respuesta: { ok: true, data: { notas: [{ id, fecha, turno, incidencia, operario, created_at }] } }
 */

try {
    $fecha = getParam('fecha', '');
    $turno = strtoupper((string)getParam('turno', ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) jsonError('fecha inválida (YYYY-MM-DD)');
    if (!in_array($turno, ['M', 'T', 'N'], true)) jsonError('turno inválido (M, T o N)');

    $notas = Db::pgFetchAll(
        'SELECT id, fecha, turno, incidencia, operario, created_at
           FROM oee_incidencia_turno_log
          WHERE fecha = ? AND turno = ?
          ORDER BY created_at DESC',
        [$fecha, $turno]
    );

    jsonOk(['notas' => $notas]);
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
