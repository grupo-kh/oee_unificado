-- ============================================================
--  018 - Informe OEE Turno: incidencias por máquina/referencia
-- ============================================================
--
-- Soporta el nuevo informe "Informe OEE Turno" (menú ☰ Opciones de
-- oee_unificado_v2.html): al final de su turno, el operario/responsable
-- de mantenimiento anota una incidencia por cada referencia fabricada
-- en las máquinas cuyo OEE del turno quedó por debajo del 75%.
--
-- No hay login en oee_unificado_v2.html (a diferencia del módulo de
-- Mantenimiento), así que el autor se guarda como texto libre en
-- `operario`, igual que `created_by`/`marcada_por` en mant_plan /
-- mant_completions (migraciones 001 y 002).
--
-- Clave (fecha, turno, cod_maquina, cod_producto): una incidencia por
-- referencia fabricada en esa máquina y turno. `cod_producto` admite
-- NULL para el caso de una referencia sin código identificado (his
-- his_prod con Cod_producto vacío); el índice único trata NULL como
-- valor distinto por fila en Postgres, así que se normaliza a '' en
-- el backend antes de insertar (ver api/oee_incidencia_turno_guardar.php).
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS oee_incidencia_turno (
    id            BIGSERIAL    PRIMARY KEY,
    fecha         DATE         NOT NULL,
    turno         VARCHAR(1)   NOT NULL CHECK (turno IN ('M', 'T', 'N')),
    cod_maquina   VARCHAR(120) NOT NULL,
    cod_producto  VARCHAR(80)  NOT NULL DEFAULT '',
    incidencia    TEXT         NOT NULL DEFAULT '',
    operario      VARCHAR(100),
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
    UNIQUE (fecha, turno, cod_maquina, cod_producto)
);

COMMENT ON TABLE  oee_incidencia_turno               IS 'Incidencias de operario/responsable de mto. por máquina+referencia+turno, para el Informe OEE Turno (máquinas con OEE < 75%)';
COMMENT ON COLUMN oee_incidencia_turno.fecha         IS 'Jornada productiva (Dia_productivo), no fecha natural';
COMMENT ON COLUMN oee_incidencia_turno.turno         IS 'Turno: M (Mañana) | T (Tarde) | N (Noche)';
COMMENT ON COLUMN oee_incidencia_turno.cod_maquina   IS 'Cod_maquina (WorkGroup en MAPEX)';
COMMENT ON COLUMN oee_incidencia_turno.cod_producto  IS 'Cod_producto de la referencia fabricada; cadena vacía si no hay referencia identificada';
COMMENT ON COLUMN oee_incidencia_turno.incidencia    IS 'Texto libre: incidencia/motivo a destacar, para estudio posterior';
COMMENT ON COLUMN oee_incidencia_turno.operario      IS 'Nombre indicado por el operario/responsable al cumplimentar el informe (sin login en esta app)';

CREATE INDEX IF NOT EXISTS idx_oee_incidencia_turno_fecha_turno
    ON oee_incidencia_turno (fecha, turno);

INSERT INTO schema_migrations (version, description) VALUES
    ('018', 'oee_incidencia_turno: incidencias por máquina/referencia/turno para el Informe OEE Turno')
ON CONFLICT (version) DO NOTHING;

COMMIT;
