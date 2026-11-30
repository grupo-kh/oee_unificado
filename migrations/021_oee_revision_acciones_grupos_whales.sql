-- ============================================================
--  021 - Reunión de turno: grupos TROQUELADOS y AUXILIARES
-- ============================================================
--
-- La pestaña "Reunión de turno" de Revisión de Operaciones añade las pastillas
-- Troquelados (máquinas MAPEX de la sección + Lectra/Sysco/Kiss desde Whales) y
-- Auxiliares (solo Whales). Las acciones acordadas se guardan por grupo, así
-- que el CHECK de la columna grupo debe admitir los dos valores nuevos.
-- ============================================================

BEGIN;

ALTER TABLE oee_revision_acciones DROP CONSTRAINT IF EXISTS oee_revision_acciones_grupo_check;
ALTER TABLE oee_revision_acciones ADD CONSTRAINT oee_revision_acciones_grupo_check
    CHECK (grupo IN ('PLANTA', 'DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO', 'TROQUELADOS', 'AUXILIARES'));

COMMENT ON COLUMN oee_revision_acciones.grupo IS 'PLANTA (toda la planta) | DOBLADO_CNC | SOLDADURA | TERMOCONFORMADO | TROQUELADOS | AUXILIARES';

INSERT INTO schema_migrations (version, description) VALUES
    ('021', 'oee_revision_acciones: grupos TROQUELADOS y AUXILIARES en la reunión de turno')
ON CONFLICT (version) DO NOTHING;

COMMIT;
