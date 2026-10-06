<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/Db.php';

/**
 * CRUD de acciones acordadas en la reunión de turno (módulo "Revisión de
 * Operaciones", pestaña "Reunión de turno"). Ver migración 020.
 *
 * GET  ?fecha=YYYY-MM-DD&turno=M|T|N&grupo=PLANTA|DOBLADO_CNC|SOLDADURA|TERMOCONFORMADO
 *   → { acciones: [...] }
 * POST (JSON):
 *   - sin "id": crea una acción nueva. Campos: fecha, turno, grupo, accion (todos
 *     requeridos), maquina/responsable/plazo (opcionales), estado (opcional,
 *     default PENDIENTE).
 *   - con "id" y solo "estado": cambia solo el estado de esa acción.
 *   - con "id" y el resto de campos: edita la acción completa.
 *   → { accion: {...fila completa...} }
 */

const GRUPOS_VALIDOS = ['PLANTA', 'DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO'];
const ESTADOS_VALIDOS = ['PENDIENTE', 'HECHO'];

function validarFecha(?string $f): bool {
    return $f !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) === 1;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $fecha = getParam('fecha');
        $turno = strtoupper((string)getParam('turno', ''));
        $grupo = strtoupper((string)getParam('grupo', ''));

        if (!validarFecha($fecha)) jsonError('fecha inválida (YYYY-MM-DD)');
        if (!in_array($turno, ['M', 'T', 'N'], true)) jsonError('turno inválido (M, T o N)');
        if (!in_array($grupo, GRUPOS_VALIDOS, true)) jsonError('grupo inválido');

        $rows = Db::pgFetchAll(
            'SELECT id, fecha, turno, grupo, accion, maquina, responsable, plazo, estado, created_at, updated_at
               FROM oee_revision_acciones
              WHERE fecha = ? AND turno = ? AND grupo = ?
              ORDER BY created_at ASC',
            [$fecha, $turno, $grupo]
        );
        jsonOk(['acciones' => $rows]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $ct = $_SERVER['CONTENT_TYPE'] ?? '';
        $payload = [];
        if (stripos($ct, 'application/json') !== false) {
            $payload = json_decode(file_get_contents('php://input'), true);
            if (!is_array($payload)) $payload = [];
        } else {
            $payload = $_POST;
        }

        $id = isset($payload['id']) ? (int)$payload['id'] : null;

        // Cambio de estado solamente: {id, estado} y nada más de contenido editable.
        if ($id !== null && isset($payload['estado']) && count(array_diff_key($payload, ['id' => 0, 'estado' => 0])) === 0) {
            $estado = strtoupper((string)$payload['estado']);
            if (!in_array($estado, ESTADOS_VALIDOS, true)) jsonError('estado inválido');
            Db::pgExec('UPDATE oee_revision_acciones SET estado = ?, updated_at = now() WHERE id = ?', [$estado, $id]);
            $fila = Db::pgFetchOne('SELECT * FROM oee_revision_acciones WHERE id = ?', [$id]);
            if (!$fila) jsonError('acción no encontrada', 404);
            jsonOk(['accion' => $fila]);
        }

        // Crear o editar completo.
        $fecha = trim((string)($payload['fecha'] ?? ''));
        $turno = strtoupper(trim((string)($payload['turno'] ?? '')));
        $grupo = strtoupper(trim((string)($payload['grupo'] ?? '')));
        $accion = trim((string)($payload['accion'] ?? ''));
        $maquina = trim((string)($payload['maquina'] ?? ''));
        $responsable = trim((string)($payload['responsable'] ?? ''));
        $plazo = trim((string)($payload['plazo'] ?? ''));
        $estado = strtoupper(trim((string)($payload['estado'] ?? 'PENDIENTE')));

        if (!validarFecha($fecha)) jsonError('fecha inválida (YYYY-MM-DD)');
        if (!in_array($turno, ['M', 'T', 'N'], true)) jsonError('turno inválido (M, T o N)');
        if (!in_array($grupo, GRUPOS_VALIDOS, true)) jsonError('grupo inválido');
        if ($accion === '') jsonError('accion requerida');
        if (!in_array($estado, ESTADOS_VALIDOS, true)) jsonError('estado inválido');
        if ($plazo !== '' && !validarFecha($plazo)) jsonError('plazo inválido (YYYY-MM-DD)');

        $plazoVal = $plazo !== '' ? $plazo : null;
        $maquinaVal = $maquina !== '' ? $maquina : null;
        $responsableVal = $responsable !== '' ? $responsable : null;

        if ($id === null) {
            $nuevoId = Db::pgFetchOne(
                'INSERT INTO oee_revision_acciones (fecha, turno, grupo, accion, maquina, responsable, plazo, estado)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [$fecha, $turno, $grupo, $accion, $maquinaVal, $responsableVal, $plazoVal, $estado]
            );
            $id = (int)$nuevoId['id'];
        } else {
            Db::pgExec(
                'UPDATE oee_revision_acciones
                    SET fecha = ?, turno = ?, grupo = ?, accion = ?, maquina = ?, responsable = ?, plazo = ?, estado = ?, updated_at = now()
                  WHERE id = ?',
                [$fecha, $turno, $grupo, $accion, $maquinaVal, $responsableVal, $plazoVal, $estado, $id]
            );
        }

        $fila = Db::pgFetchOne('SELECT * FROM oee_revision_acciones WHERE id = ?', [$id]);
        if (!$fila) jsonError('acción no encontrada tras guardar', 500);
        jsonOk(['accion' => $fila]);
    }

    jsonError('Método no permitido', 405);
} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
