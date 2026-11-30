<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/ScadaMural.php';

/**
 * Mural SCADA: estado y métricas en tiempo real de todas las máquinas operativas.
 *
 * Una sola llamada devuelve TODAS las máquinas que están trabajando.
 * Fuente: MAPEX (cfg_maquina Rt_*, his_fase, F_his_ct). Réplica del panel scada.png.
 *
 * NORMA: sin polling. Sin parámetros devuelve lo último calculado (caché sin
 * caducidad; solo consulta MAPEX si no hay caché). Con ?refrescar=1 (botón
 * «Actualizar») recalcula, como mucho una vez cada 60 s entre todas las pantallas.
 *
 * Respuesta (vía jsonOk): { ok:true, data:{ ahora, generado, edad_seg,
 *   recalculado, maquinas:[ ... ], contadores } }
 */
try {
    $refrescar = isset($_GET['refrescar']) && $_GET['refrescar'] !== '0' && $_GET['refrescar'] !== '';
    jsonOk(ScadaMural::mural($refrescar));
} catch (Throwable $e) {
    error_log('scada_mural: ' . $e->getMessage());
    jsonError('No se pudo cargar el mural SCADA', 500);
}
