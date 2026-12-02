-- ============================================================
--  024 - Control coste M. Obra: fechas de vigencia de los precios
-- ============================================================
--
-- Hasta ahora había un único precio por referencia y cambiarlo recalculaba
-- también el pasado. Desde 2026-12-02 cada referencia tiene tramos de precio:
--
--   oee_control_mod_precio (cod_producto, desde) → precio
--
-- Una jornada usa el tramo con la mayor 'desde' <= jornada. Las jornadas
-- anteriores al primer tramo usan el primer tramo (el precio inicial de una
-- referencia vale también hacia atrás). Los precios ya cargados quedan como
-- tramo inicial desde 2024-01-01 (FECHA_MIN), así que no cambia ningún cálculo.
-- ============================================================

BEGIN;

ALTER TABLE oee_control_mod_precio ADD COLUMN IF NOT EXISTS desde DATE NOT NULL DEFAULT DATE '2024-01-01';
ALTER TABLE oee_control_mod_precio ALTER COLUMN desde DROP DEFAULT;
UPDATE oee_control_mod_precio SET cod_producto = UPPER(TRIM(cod_producto)) WHERE cod_producto <> UPPER(TRIM(cod_producto));
ALTER TABLE oee_control_mod_precio DROP CONSTRAINT IF EXISTS oee_control_mod_precio_pkey;
ALTER TABLE oee_control_mod_precio ADD CONSTRAINT oee_control_mod_precio_pkey PRIMARY KEY (cod_producto, desde);

ALTER TABLE oee_control_mod_precio_hist ADD COLUMN IF NOT EXISTS desde DATE;
ALTER TABLE oee_control_mod_precio_hist ADD COLUMN IF NOT EXISTS accion VARCHAR(10) NOT NULL DEFAULT 'guardar'; -- guardar | borrar

COMMIT;
