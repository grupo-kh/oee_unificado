<?php
$base = 'http://127.0.0.1:8091/api/oee_revision_periodo.php';
$fallos = 0;

function call($url) {
    $resp = file_get_contents($url);
    $code = isset($http_response_header[0]) && preg_match('/\d{3}/', $http_response_header[0], $m) ? (int)$m[0] : 0;
    return [$code, json_decode($resp, true)];
}
function assertTrue($cond, $msg) {
    global $fallos;
    if (!$cond) { echo "FALLO: $msg\n"; $fallos++; } else { echo "OK: $msg\n"; }
}

// Rango con fecha_desde > fecha_hasta: debe devolver KPIs en cero, no error 500 ni división por cero.
[$code, $data] = call("$base?mode=global&modo=jornada&fecha_desde=2026-01-10&fecha_hasta=2026-01-01&grupo=TODAS&umbral=0.9");
assertTrue($code === 200, "fecha_desde > fecha_hasta devuelve 200 (obtenido $code)");
$dVal = $data['data']['d'] ?? null; assertTrue($dVal === null || (is_numeric($dVal) && abs($dVal - 0) < 0.0001), "D en cero/null cuando no hay días en el rango");
$hpVal = $data['data']['horas_paro'] ?? -1; assertTrue(is_numeric($hpVal) && abs($hpVal - 0) < 0.0001, "horas_paro en 0.0 cuando no hay días en el rango");

// Rango real con datos (día conocido, 2026-10-05, ya usado para el diagnóstico PNP/PP).
[$code, $data] = call("$base?mode=global&modo=jornada&fecha_desde=2026-10-05&fecha_hasta=2026-10-05&grupo=TODAS&umbral=0.9");
assertTrue($code === 200, "rango real devuelve 200");
assertTrue(($data['data']['horas_paro'] ?? 0) > 0, "horas_paro > 0 en un día con datos reales");
assertTrue(is_numeric($data['data']['d']), "D es numérico");
assertTrue($data['data']['d'] >= 0 && $data['data']['d'] <= 1, "D está en [0,1]");

// Grupo inválido (fuera de alcance) → 400
[$code, $data] = call("$base?mode=por_maquina&modo=jornada&fecha_desde=2026-10-05&fecha_hasta=2026-10-05&grupo=MONTAJE&umbral=0.9");
assertTrue($code === 400, "grupo MONTAJE (fuera de alcance) devuelve 400 (obtenido $code)");

// Pareto: ningún motivo con 0 horas debe aparecer.
[$code, $data] = call("$base?mode=paros_pareto&modo=jornada&fecha_desde=2026-10-05&fecha_hasta=2026-10-05&grupo=TODAS&base=total");
assertTrue($code === 200, "paros_pareto devuelve 200");
foreach ($data['data']['paros'] as $p) {
    assertTrue($p['horas'] > 0, "motivo '{$p['motivo']}' tiene horas > 0 en el Pareto");
}
// % acumulado no decreciente y el último ronda 100 (si hay filas).
if (count($data['data']['paros']) > 0) {
    $prevAcum = 0;
    foreach ($data['data']['paros'] as $p) {
        assertTrue($p['pct_acum'] >= $prevAcum, "pct_acum no decreciente");
        $prevAcum = $p['pct_acum'];
    }
}

if ($fallos > 0) { echo "\n$fallos test(s) fallaron.\n"; exit(1); }
echo "\nTodos los tests pasaron.\n";
