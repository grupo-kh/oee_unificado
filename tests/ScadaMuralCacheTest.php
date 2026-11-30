<?php
/**
 * Norma «sin polling»: el mural SCADA solo recalcula contra MAPEX bajo petición
 * explícita (?refrescar=1), como mucho una vez cada 60 s, y sin duplicar
 * recálculos con peticiones simultáneas. Provoca COMO MÁXIMO un recálculo.
 *
 * Uso: php tests/ScadaMuralCacheTest.php   (contra el servidor vivo :8091)
 */
$base = 'http://127.0.0.1:8091/api/scada_mural.php';
$fallos = 0;
function assertTrue($cond, $msg) { global $fallos; if (!$cond) { echo "FALLO: $msg\n"; $fallos++; } else { echo "OK: $msg\n"; } }

// 1) Dos peticiones simultáneas con refrescar=1 → como mucho una recalcula.
$mh = curl_multi_init();
$hs = [];
for ($i = 0; $i < 2; $i++) {
    $h = curl_init("$base?refrescar=1");
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120]);
    curl_multi_add_handle($mh, $h);
    $hs[] = $h;
}
do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run > 0);
$resp = array_map(fn($h) => json_decode(curl_multi_getcontent($h), true), $hs);
foreach ($resp as $i => $r) {
    assertTrue(($r['ok'] ?? false) === true, "petición simultánea $i responde ok");
    assertTrue(isset($r['data']['generado'], $r['data']['edad_seg']), "petición $i trae generado y edad_seg");
}
$recalc = count(array_filter($resp, fn($r) => !empty($r['data']['recalculado'])));
assertTrue($recalc <= 1, "peticiones simultáneas: recalculan $recalc (≤1)");
assertTrue(($resp[0]['data']['generado'] ?? 'a') === ($resp[1]['data']['generado'] ?? 'b'),
    "ambas devuelven el mismo cálculo");

// 2) Refrescar de nuevo enseguida (<60 s) → devuelve lo recién calculado.
$r = json_decode(file_get_contents("$base?refrescar=1"), true);
assertTrue(($r['data']['recalculado'] ?? true) === false, "refrescar antes de 60 s no recalcula");
assertTrue(($r['data']['generado'] ?? '') === ($resp[0]['data']['generado'] ?? '-'), "mismo 'generado'");

// 3) Sin refrescar → nunca recalcula (caché sin caducidad).
$r = json_decode(file_get_contents($base), true);
assertTrue(($r['data']['recalculado'] ?? true) === false, "sin refrescar sirve la caché");
assertTrue(is_array($r['data']['maquinas'] ?? null), "la caché trae máquinas");

echo $fallos ? "\n$fallos FALLO(S)\n" : "\nTODO OK\n";
exit($fallos ? 1 : 0);
