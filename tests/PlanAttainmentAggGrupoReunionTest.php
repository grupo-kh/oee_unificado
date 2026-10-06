<?php
require_once __DIR__ . '/../lib/PlanAttainmentAgg.php';

$fallos = 0;
function assertEq($actual, $esperado, $msg) {
    global $fallos;
    if ($actual !== $esperado) {
        echo "FALLO: $msg — esperado " . var_export($esperado, true) . ", obtenido " . var_export($actual, true) . "\n";
        $fallos++;
    } else {
        echo "OK: $msg\n";
    }
}

assertEq(PlanAttainmentAgg::maquinaEnGrupoReunion('DOBL10'), 'DOBLADO_CNC', 'DOBL10 → DOBLADO_CNC');
assertEq(PlanAttainmentAgg::maquinaEnGrupoReunion('SOLD3B'), 'SOLDADURA', 'SOLD3B → SOLDADURA');
assertEq(PlanAttainmentAgg::maquinaEnGrupoReunion('TERM2'), 'TERMOCONFORMADO', 'TERM2 → TERMOCONFORMADO');
assertEq(PlanAttainmentAgg::maquinaEnGrupoReunion('AUX2'), null, 'AUX2 (montaje) → null, fuera de alcance');
assertEq(PlanAttainmentAgg::maquinaEnGrupoReunion('TROQ3'), null, 'TROQ3 (corte/troquelado) → null, fuera de alcance');
assertEq(PlanAttainmentAgg::maquinaEnGrupoReunion('BM30'), null, 'BM30 (varillas, no es grupo de reunión) → null');

if ($fallos > 0) { echo "\n$fallos test(s) fallaron.\n"; exit(1); }
echo "\nTodos los tests pasaron.\n";
