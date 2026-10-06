<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/Db.php';

/**
 * Devuelve, para un rango de fechas, qué jornadas tienen al menos una
 * incidencia anotada en el Informe OEE Turno — ya sea una nota general
 * (oee_incidencia_turno_log, 019) o una incidencia por máquina/referencia
 * con texto no vacío (oee_incidencia_turno, 018). Usado para marcar esos
 * días junto al selector de fechas del panel principal.
 *
 * GET
 * Parámetros:
 *   - desde  (req, YYYY-MM-DD)
 *   - hasta  (req, YYYY-MM-DD)
 *
 * Respuesta: { ok: true, data: { dias: ["YYYY-MM-DD", ...] } }
 */

try {
    $desde = getParam('desde', '');
    $hasta = getParam('hasta', '');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) jsonError('desde inválido (YYYY-MM-DD)');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta)) jsonError('hasta inválido (YYYY-MM-DD)');

    $rows = Db::pgFetchAll(
        'SELECT fecha FROM oee_incidencia_turno_log WHERE fecha BETWEEN ? AND ?
         UNION
         SELECT fecha FROM oee_incidencia_turno WHERE fecha BETWEEN ? AND ? AND btrim(incidencia) <> \'\'
         ORDER BY fecha',
        [$desde, $hasta, $desde, $hasta]
    );

    jsonOk(['dias' => array_column($rows, 'fecha')]);
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
