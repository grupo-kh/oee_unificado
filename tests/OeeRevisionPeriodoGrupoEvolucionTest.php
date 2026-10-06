<?php
$base = 'http://127.0.0.1:8091/api/oee_revision_periodo.php';
$fallos = 0;
function call($url) {
    $resp = file_get_contents($url);
    $code = isset($http_response_header[0]) && preg_match('/\d{3}/', $http_response_header[0], $m) ? (int)$m[0] : 0;
    return [$code, json_decode($resp, true)];
}
function assertTrue($cond, $msg) { global $fallos; if (!$cond) { echo "FALLO: $msg\n"; $fallos++; } else { echo "OK: $msg\n"; } }

[$code, $data] = call("$base?mode=por_grupo&modo=jornada&fecha_desde=2026-10-05&fecha_hasta=2026-10-05&grupo=TODAS&umbral=0.9");
assertTrue($code === 200, "por_grupo devuelve 200");
$nombresGrupo = array_column($data['data']['grupos'], 'grupo');
assertTrue(!in_array('MONTAJE', $nombresGrupo, true), "MONTAJE (fuera de alcance) nunca aparece en por_grupo");
assertTrue(!in_array('CORTE_TROQUELADO', $nombresGrupo, true), "CORTE_TROQUELADO (fuera de alcance) nunca aparece en por_grupo");

[$code, $data] = call("$base?mode=evolucion&modo=jornada&fecha_desde=2026-10-01&fecha_hasta=2026-10-05&grupo=TODAS&umbral=0.9");
assertTrue($code === 200, "evolucion devuelve 200");
assertTrue(count($data['data']['dias']) === 5, "evolucion devuelve exactamente 5 días para un rango de 5 días (obtenido " . count($data['data']['dias']) . ")");
$fechas = array_column($data['data']['dias'], 'fecha');
assertTrue($fechas === ['2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04', '2026-10-05'], "las fechas de evolucion están en orden y completas");

// fecha_desde > fecha_hasta: evolucion debe devolver lista vacía, no error.
[$code, $data] = call("$base?mode=evolucion&modo=jornada&fecha_desde=2026-01-10&fecha_hasta=2026-01-01&grupo=TODAS&umbral=0.9");
assertTrue($code === 200 && $data['data']['dias'] === [], "evolucion con rango invertido devuelve dias: [] (obtenido $code)");

if ($fallos > 0) { echo "\n$fallos test(s) fallaron.\n"; exit(1); }
echo "\nTodos los tests pasaron.\n";
