-- ============================================================
--  019 - Informe OEE Turno: log de incidencias generales de turno/día
-- ============================================================
--
-- Complementa `oee_incidencia_turno` (018), que guarda una incidencia por
-- máquina+referencia y se SOBREESCRIBE al reeditar (upsert: sirve para
-- corregir el texto mientras se rellena el informe).
--
-- Esta tabla es distinta a propósito: anotaciones GENERALES del turno/día
-- (no ligadas a una máquina concreta), pensadas como archivo histórico
-- para consultas posteriores de mantenimiento. Solo se INSERTA, nunca se
-- edita ni se borra (log inmutable) — varias notas pueden acumularse en
-- el mismo turno/día.
--
-- No hay login en oee_unificado_v2.html, así que el autor se guarda como
-- texto libre en `operario`, igual que en 018.
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS oee_incidencia_turno_log (
    id            BIGSERIAL    PRIMARY KEY,
    fecha         DATE         NOT NULL,
    turno         VARCHAR(1)   NOT NULL CHECK (turno IN ('M', 'T', 'N')),
    incidencia    TEXT         NOT NULL,
    operario      VARCHAR(100),
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);

COMMENT ON TABLE  oee_incidencia_turno_log            IS 'Log inmutable de incidencias/anotaciones generales de turno o día (no ligadas a una máquina), para archivo y consulta posterior desde el Informe OEE Turno';
COMMENT ON COLUMN oee_incidencia_turno_log.fecha      IS 'Jornada productiva (Dia_productivo), no fecha natural';
COMMENT ON COLUMN oee_incidencia_turno_log.turno      IS 'Turno: M (Mañana) | T (Tarde) | N (Noche)';
COMMENT ON COLUMN oee_incidencia_turno_log.incidencia IS 'Texto libre de la anotación; una vez guardada no se edita ni se borra';
COMMENT ON COLUMN oee_incidencia_turno_log.operario   IS 'Nombre indicado por quien anota (sin login en esta app)';

CREATE INDEX IF NOT EXISTS idx_oee_incidencia_turno_log_fecha_turno
    ON oee_incidencia_turno_log (fecha, turno);

INSERT INTO schema_migrations (version, description) VALUES
    ('019', 'oee_incidencia_turno_log: log inmutable de incidencias generales de turno/día')
ON CONFLICT (version) DO NOTHING;

COMMIT;
