-- ============================================================
--  023 - Control coste M. Obra: formulario de precios por referencia
-- ============================================================
--
-- La subida del Excel de precios se sustituye por un formulario donde se
-- ven todas las referencias y se edita su €/ud (2026-12-02).
--
--   * oee_control_mod_ref → referencias DETECTADAS en la producción de MAPEX
--     (cada vez que se calcula un periodo y al abrir el formulario). Una
--     referencia detectada que no está en oee_control_mod_precio es NUEVA:
--     sale arriba del formulario para que se le asigne precio.
--   * oee_control_mod_precio_hist → trazabilidad de cada cambio de precio.
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS oee_control_mod_ref (
    cod_producto  VARCHAR(60)  PRIMARY KEY,
    seccion       VARCHAR(10),            -- sección de la máquina principal
    maquina       VARCHAR(40),            -- máquina con más tiempo en su última producción
    maquinas      TEXT,                   -- todas las máquinas donde se ha visto, separadas por ', '
    primera_vez   DATE         NOT NULL,  -- primera jornada en que se detectó
    ultima_vez    DATE         NOT NULL,  -- última jornada con producción/tiempo
    updated_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS oee_control_mod_precio_hist (
    id            BIGSERIAL      PRIMARY KEY,
    cod_producto  VARCHAR(60)    NOT NULL,
    precio_ant    NUMERIC(14,6),          -- NULL = la referencia no tenía precio (nueva)
    precio_nuevo  NUMERIC(14,6)  NOT NULL,
    origen        VARCHAR(200),
    fecha         TIMESTAMPTZ    NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS oee_control_mod_precio_hist_cod ON oee_control_mod_precio_hist (cod_producto, fecha DESC);

COMMIT;
