-- ============================================================
--  022 - Revisión de Operaciones: Control coste M. Obra (MOD)
-- ============================================================
--
-- Sustituye al Excel PLAN_ATTAINMENT/docs/Control_Costes_MOD.xlsx (2026-12-01).
-- El volcado "Datos Mapex Operario" ya no se pega a mano: se lee de MAPEX
-- (F_HIS_OPERARIO, ver lib/ControlCosteMod.php). Aquí solo se guardan los
-- dos bloques que en el Excel eran manuales:
--
--   * oee_control_mod_param  → hoja 'Parámetros' (objetivos, coste por día,
--     máquinas de la SEC02, ocupación fija, criterios de jornada pagada).
--     Una sola fila (id = 1) con el JSON completo.
--   * oee_control_mod_precio → hoja 'Precio Venta piezas' (€/ud por artículo).
--     Se recarga subiendo el Excel desde la propia pantalla.
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS oee_control_mod_param (
    id          SMALLINT     PRIMARY KEY CHECK (id = 1),
    data        JSONB        NOT NULL,
    updated_at  TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS oee_control_mod_precio (
    cod_producto  VARCHAR(60)    PRIMARY KEY,
    precio        NUMERIC(14,6)  NOT NULL CHECK (precio >= 0),
    origen        VARCHAR(200),
    updated_at    TIMESTAMPTZ    NOT NULL DEFAULT now()
);

COMMIT;
