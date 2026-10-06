<?php
$url = 'http://127.0.0.1:8091/api/oee_revision_turno_export_pdf.php?fecha=2026-10-05&turno=M&grupo=PLANTA';
$fallos = 0;
function assertTrue($cond, $msg) { global $fallos; if (!$cond) { echo "FALLO: $msg\n"; $fallos++; } else { echo "OK: $msg\n"; } }

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
$resp = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);

assertTrue($code === 200, "export PDF devuelve 200 (obtenido $code)");
assertTrue(stripos((string)$contentType, 'application/pdf') !== false, "Content-Type es application/pdf (obtenido '$contentType')");

// Grupo inválido → 400, no un PDF corrupto.
$ch = curl_init('http://127.0.0.1:8091/api/oee_revision_turno_export_pdf.php?fecha=2026-10-05&turno=M&grupo=MONTAJE');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$resp2 = curl_exec($ch);
$code2 = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assertTrue($code2 === 400, "grupo inválido en export PDF devuelve 400 (obtenido $code2)");

if ($fallos > 0) { echo "\n$fallos test(s) fallaron.\n"; exit(1); }
echo "\nTodos los tests pasaron.\n";
