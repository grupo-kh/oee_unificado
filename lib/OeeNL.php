<?php
/**
 * OEE con el criterio de la Night Letter de QlikView (night letter_prototipo.qvw, revisión 2026-12-14:
 * mDisponibilidadFecha / mRendimientoFecha / mCalidadFecha). Común a todas las pantallas.
 *
 *   D = ΣM / Σ(M + PNP)
 *   R = Σ(M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO) / Σ(M + PPERF + PCALIDAD)
 *   Q = ΣM_OK_TEO / ΣDCALIDAD          (DCALIDAD = M_OKNOK_TEO + PCALIDAD + M_REPRO_TEO)
 *   OEE = D × R × Q
 *
 * En los totales (planta, sección, grupo, día de una evolución...) solo cuentan las máquinas que cuenta la
 * Night Letter: fuera las de EXCLUIDAS, las inactivas en MAPEX y las que, en esa unidad de agregación, no pasan de 900 s de
 * marcha + PNP. Máquina a máquina el OEE es el mismo que con la fórmula anterior
 * (R = (M_OKNOK_TEO + PCALIDAD)/(M + PPERF + PCALIDAD), C = M_OK_TEO/(M_OKNOK_TEO + PCALIDAD)); cambia el
 * reparto entre Rendimiento y Calidad: el retrabajo (M_REPRO_TEO) cuenta como no calidad.
 * El PNP es el de F_his_ct (= his_prod_paro sin CERRADA).
 *
 * Donde no hay M_REPRO_TEO/DCALIDAD (recálculo desde his_prod, OeeHorario) se toma MR = 0 y
 * DC = M_OKNOK_TEO + PCALIDAD, que es la misma fórmula sin retrabajo.
 */
final class OeeNL
{
    /** Máquinas fuera de la tabla de máquinas de la Night Letter (no suman en ningún total). */
    const EXCLUIDAS = ['AUX000', 'SOLD5', 'AUXI1', 'SOLD4', 'Improductivos', 'TROQ3', // R2105TF (DOBL14) cuenta desde el 14/12 (ingeniería)
        'CTM1', 'CTM2', 'CTM3', 'CTM4', 'CTM5', 'CTM6', 'TROQ2', 'SYSCO'];
    /** Umbral de la Night Letter: una máquina cuenta si M + PNP > 900 s en la unidad de agregación. */
    const UMBRAL_SEG = 900;

    /** Lista SQL entre comillas de EXCLUIDAS, para "WorkGroup NOT IN (...)" / "Cod_maquina NOT IN (...)". */
    public static function sqlExcluidas(): string
    {
        return "'" . implode("','", self::EXCLUIDAS) . "'";
    }

    /**
     * Fuera de los totales: las de EXCLUIDAS y las que no están activas en MAPEX (cfg_maquina.Activo = 1).
     * La Night Letter solo cuenta las máquinas de su tabla de máquinas (IS_Maquinas = las activas): una
     * inactiva con datos (p. ej. LECTRA/CORT001, con 24 h de PNP al día) no suma.
     */
    public static function excluida(?string $cod): bool
    {
        $cod = trim((string)$cod);
        return in_array($cod, self::EXCLUIDAS, true) || !isset(self::activas()[$cod]);
    }

    /** Códigos de las máquinas activas en MAPEX (memorizado por petición). */
    public static function activas(): array
    {
        static $memo = null;
        if ($memo === null) {
            $memo = [];
            foreach (fetchAll('mapex', "SELECT Cod_maquina FROM cfg_maquina WHERE Activo = 1") as $r) {
                $memo[trim((string)$r['Cod_maquina'])] = true;
            }
        }
        return $memo;
    }

    /** ¿Cuenta la máquina en un total? $M y $PNP en segundos, de esa máquina en esa unidad de agregación. */
    public static function cuenta(?string $cod, float $M, float $PNP): bool
    {
        return !self::excluida($cod) && ($M + $PNP) > self::UMBRAL_SEG;
    }

    /** Motivo por el que no cuenta (null = cuenta), para mostrarlo en pantalla. */
    public static function motivoFuera(?string $cod, float $M, float $PNP): ?string
    {
        if (self::excluida($cod)) return 'fuera de la Night Letter';
        if (($M + $PNP) <= self::UMBRAL_SEG) return 'menos de 15 min de marcha + PNP';
        return null;
    }

    /**
     * D, R, Q y OEE como fracciones 0–1 (sin redondear). $MR y $DC opcionales (ver cabecera).
     * @return array{d: float, r: float, q: float, oee: float}
     */
    public static function calc(float $M, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
                                float $MR = 0.0, ?float $DC = null): array
    {
        $DC ??= $MOT + $PC + $MR;
        $d = ($M + $PNP) > 0 ? $M / ($M + $PNP) : 0.0;
        $r = ($M + $PP + $PC) > 0 ? ($MOT + $PC + $MR) / ($M + $PP + $PC) : 0.0;
        $q = $DC > 0 ? $MOKT / $DC : 0.0;
        return ['d' => $d, 'r' => $r, 'q' => $q, 'oee' => $d * $r * $q];
    }

    /** Igual que calc() pero en % redondeado a 2 decimales (formato de las APIs de OEE). */
    public static function calcPct(float $M, float $MOT, float $MOKT, float $PP, float $PC, float $PNP,
                                   float $MR = 0.0, ?float $DC = null): array
    {
        $c = self::calc($M, $MOT, $MOKT, $PP, $PC, $PNP, $MR, $DC);
        return ['disponibilidad' => round($c['d'] * 100, 2), 'rendimiento' => round($c['r'] * 100, 2),
                'calidad' => round($c['q'] * 100, 2), 'oee' => round($c['oee'] * 100, 2)];
    }
}
