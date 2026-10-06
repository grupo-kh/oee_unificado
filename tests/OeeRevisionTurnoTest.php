<?php
$base = 'http://127.0.0.1:8091/api/oee_revision_turno.php';
$fallos = 0;
function call($url) {
    $resp = file_get_contents($url);
    $code = isset($http_response_header[0]) && preg_match('/\d{3}/', $http_response_header[0], $m) ? (int)$m[0] : 0;
    return [$code, json_decode($resp, true)];
}
function assertTrue($cond, $msg) { global $fallos; if (!$cond) { echo "FALLO: $msg\n"; $fallos++; } else { echo "OK: $msg\n"; } }

// Grupo fuera de alcance → 400
[$code, $data] = call("$base?mode=resumen&fecha=2026-10-05&turno=M&grupo=MONTAJE");
assertTrue($code === 400, "grupo MONTAJE fuera de alcance devuelve 400 (obtenido $code)");

// Resumen de planta, día/turno con datos reales conocidos.
[$code, $data] = call("$base?mode=resumen&fecha=2026-10-05&turno=M&grupo=PLANTA");
assertTrue($code === 200, "resumen PLANTA devuelve 200");
assertTrue(isset($data['data']['turno']['pnp']), "resumen trae turno.pnp");
assertTrue(isset($data['data']['media_7d']['pnp']), "resumen trae media_7d.pnp");

// Top PNP causas: Termoconformado puede tener menos de 5 máquinas (spec §4.2) — no debe fallar.
[$code, $data] = call("$base?mode=top_pnp_causas&fecha=2026-10-05&turno=M&grupo=TERMOCONFORMADO");
assertTrue($code === 200, "top_pnp_causas TERMOCONFORMADO devuelve 200 incluso con pocas máquinas");
assertTrue(count($data['data']['maquinas']) <= 5, "top_pnp_causas nunca devuelve más de 5 máquinas");
foreach ($data['data']['maquinas'] as $m) {
    assertTrue(count($m['causas']) <= 3, "cada máquina tiene como máximo 3 causas");
}

// Día/turno sin ninguna máquina activa en un grupo: debe devolver maquinas: [], no error.
[$code, $data] = call("$base?mode=top_pnp_causas&fecha=2020-01-01&turno=N&grupo=TERMOCONFORMADO");
assertTrue($code === 200 && $data['data']['maquinas'] === [], "día sin datos devuelve maquinas: [] (obtenido $code)");

[$code, $data] = call("$base?mode=top_rendimiento_causas&fecha=2026-10-05&turno=M&grupo=DOBLADO_CNC");
assertTrue($code === 200, "top_rendimiento_causas devuelve 200");
assertTrue(count($data['data']['maquinas']) <= 5, "top_rendimiento_causas nunca devuelve más de 5 máquinas");

if ($fallos > 0) { echo "\n$fallos test(s) fallaron.\n"; exit(1); }
echo "\nTodos los tests pasaron.\n";
