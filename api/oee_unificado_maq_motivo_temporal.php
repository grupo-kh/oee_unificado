<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../lib/MaqMotivoTemporal.php';

/**
 * Drill temporal asociado al panel "Máquina/Referencia → Motivos" (paso intermedio
 * de Disponibilidad). Soporta tres modos para un motivo concreto filtrado por una
 * máquina (cod_maquina) o por una referencia (cod_referencia, según `por`):
 *
 *  - mode=por_dia        : serie temporal con total de horas por día del rango.
 *  - mode=por_hora_dia   : para un día concreto (param `dia`), 24 buckets horarios
 *                          con horas de paro de ese motivo en ese día.
 *  - mode=por_hora_motivos: para TODOS los motivos a la vez, 24 buckets horarios
 *                          acumulados sobre todo el rango (ver MaqMotivoTemporal.php).
 *  - mode=paros          : para un día (`dia`) y una hora (`hora`, 0–23), los paros
 *                          individuales (Fecha_ini, duración) que ocurrieron en
 *                          esa franja. En modo referencia incluye la máquina.
 *
 * Parámetros comunes (filtro temporal resuelto por resolverRango, ver helpers.php):
 *   modo=jornada (defecto): fecha_desde, fecha_hasta (jornadas YYYY-MM-DD) + turnos (CSV: M,T,N)
 *   modo=rango: desde_dt, hasta_dt (YYYY-MM-DD HH:MM, hasta exclusivo); turnos opcional.
 *     Las series/`dia` siguen siendo JORNADAS (Dia_productivo); en modo rango los paros se
 *     recortan por su Fecha_ini dentro de [desde_dt, hasta_dt).
 *   hora_desde, hora_hasta (HH:MM, franja diaria legado; solo sin `modo`, mode=por_dia)
 *   motivo  (string, Desc_paro)
 *   por     (maquina|referencia)
 *   cod_maquina    (requerido si por=maquina)
 *   cod_referencia (requerido si por=referencia)
 */

try {
    // Filtro temporal unificado (modo jornada / rango): $fdesde/$fhasta son las jornadas
    // cubiertas y $turnos llega saneado. Sin defaults para que fecha_desde/fecha_hasta sigan
    // siendo obligatorias en modo jornada (validación de abajo, como siempre).
    $rango  = resolverRango(['fdesde_default' => '', 'fhasta_default' => '']);
    $fdesde = $rango['fdesde'];
    $fhasta = $rango['fhasta'];
    $motivo = (string) ($_GET['motivo'] ?? '');
    $por    = (string) ($_GET['por']    ?? 'maquina');
    if (!in_array($por, ['maquina', 'referencia'], true)) $por = 'maquina';
    $cod    = $por === 'referencia'
              ? (string) ($_GET['cod_referencia'] ?? '')
              : (string) ($_GET['cod_maquina']    ?? '');
    $mode   = (string) ($_GET['mode'] ?? 'por_dia');
    if (!in_array($mode, ['por_dia', 'por_hora_dia', 'por_hora_motivos', 'paros'], true)) {
        jsonError('mode inválido (por_dia | por_hora_dia | por_hora_motivos | paros)');
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdesde)) jsonError('fecha_desde inválida');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fhasta)) jsonError('fecha_hasta inválida');
    // motivo vacío = TODOS los motivos (sumatorio del total de paros de la entidad).
    if ($cod    === '') jsonError(($por === 'referencia' ? 'cod_referencia' : 'cod_maquina') . ' requerido');

    $turnos = $rango['turnos'];
    // Todo sale de tablas base (his_prod_paro) filtrando por Fecha_ini: el cálculo es exacto
    // en ambos modos, sin recálculo ni ampliación a jornadas completas.
    $rango['calculo'] = 'exacto';

    if ($mode === 'por_dia') {
        $dias = _maqMotPorDia($fdesde, $fhasta, $turnos, $por, $cod, $motivo, $rango);
        jsonOk(['mode' => 'por_dia', 'dias' => $dias, 'rango_efectivo' => rangoEfectivoJson($rango)]);
    } elseif ($mode === 'por_hora_dia') {
        $dia = (string) ($_GET['dia'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia)) jsonError('dia inválido');
        $horas = _maqMotPorHoraDia($dia, $turnos, $por, $cod, $motivo, $rango);
        jsonOk(['mode' => 'por_hora_dia', 'dia' => $dia, 'horas' => $horas, 'rango_efectivo' => rangoEfectivoJson($rango)]);
    } elseif ($mode === 'por_hora_motivos') {
        $horas = _maqMotPorHoraMotivos($fdesde, $fhasta, $turnos, $por, $cod, $rango);
        $obsLista = [];
        try { $obsLista = _maqMotObsLista($fdesde, $fhasta, $turnos, $por, $cod, $rango); }
        catch (\Throwable $e) { error_log('obs lista: ' . $e->getMessage()); }
        jsonOk(['mode' => 'por_hora_motivos', 'fdesde' => $fdesde, 'fhasta' => $fhasta, 'horas' => $horas,
                'observaciones' => $obsLista, 'rango_efectivo' => rangoEfectivoJson($rango)]);
    } else {
        $dia  = (string) ($_GET['dia']  ?? '');
        $hora = (int)    ($_GET['hora'] ?? -1);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia)) jsonError('dia inválido');
        if ($hora < 0 || $hora > 23) jsonError('hora inválida (0-23)');
        $paros = _maqMotParos($dia, $hora, $turnos, $por, $cod, $motivo, $rango);
        jsonOk(['mode' => 'paros', 'dia' => $dia, 'hora' => $hora, 'paros' => $paros, 'rango_efectivo' => rangoEfectivoJson($rango)]);
    }

} catch (Exception $e) {
    jsonError('Error: ' . $e->getMessage(), 500);
}
