<?php
/**
 * Test de integración del endpoint oee_revision_acciones.php contra el
 * servicio PHP real (systemd oee-unificado-v2, puerto 8091). Requiere que
 * el servicio esté corriendo y la migración 020 ya aplicada.
 */
$base = 'http://127.0.0.1:8091/api/oee_revision_acciones.php';
$fallos = 0;

function call($method, $url, $body = null) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode($resp, true)];
}

function assertTrue($cond, $msg) {
    global $fallos;
    if (!$cond) { echo "FALLO: $msg\n"; $fallos++; } else { echo "OK: $msg\n"; }
}

// Fecha de prueba lejana en el pasado, para no chocar con datos reales de hoy.
$fecha = '2020-01-15';

// 1) Grupo inválido → 400
[$code, $data] = call('GET', "$base?fecha=$fecha&turno=M&grupo=MONTAJE");
assertTrue($code === 400, "grupo inválido (MONTAJE, fuera de alcance) devuelve 400 (obtenido $code)");

// 2) Crear una acción con máquina/responsable/plazo vacíos → debe aceptarse (opcionales)
[$code, $data] = call('POST', $base, [
    'fecha' => $fecha, 'turno' => 'M', 'grupo' => 'DOBLADO_CNC', 'accion' => 'Revisar ajuste DOBL10',
]);
assertTrue($code === 200 && $data['ok'] === true, "crear acción con campos opcionales vacíos devuelve 200 (obtenido $code)");
$id = $data['data']['accion']['id'] ?? null;
assertTrue($id !== null, "la acción creada tiene id");
assertTrue($data['data']['accion']['estado'] === 'PENDIENTE', "estado por defecto es PENDIENTE");

// 3) Listar esa misma fecha/turno/grupo → debe aparecer
[$code, $data] = call('GET', "$base?fecha=$fecha&turno=M&grupo=DOBLADO_CNC");
assertTrue($code === 200, "listar acciones devuelve 200");
$encontrada = false;
foreach ($data['data']['acciones'] as $a) if ((int)$a['id'] === (int)$id) $encontrada = true;
assertTrue($encontrada, "la acción creada aparece en el listado");

// 4) Cambiar solo el estado → HECHO
[$code, $data] = call('POST', $base, ['id' => $id, 'estado' => 'HECHO']);
assertTrue($code === 200 && $data['data']['accion']['estado'] === 'HECHO', "cambiar solo estado a HECHO funciona");

// 5) Limpieza: borrar la fila de prueba directamente (no hay endpoint DELETE en el spec)
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Db.php';
Db::pgExec('DELETE FROM oee_revision_acciones WHERE id = ?', [$id]);

if ($fallos > 0) { echo "\n$fallos test(s) fallaron.\n"; exit(1); }
echo "\nTodos los tests pasaron.\n";
