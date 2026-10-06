-- ============================================================
--  020 - Revisión de Operaciones: acciones acordadas en la reunión de turno
-- ============================================================
--
-- Soporta el módulo oculto "Revisión de Operaciones" (clic en la palabra
-- "Rango" del infobar de oee_unificado_v2.html), pestaña "Reunión de
-- turno": recuadro de acciones acordadas durante la reunión diaria con el
-- encargado y los supervisores, por grupo de máquinas (o PLANTA para toda
-- la planta).
--
-- A diferencia del Excel de referencia (texto libre sin seguimiento), aquí
-- se estructura con responsable/plazo/estado para dar seguimiento real
-- (decisión de alcance 2026-10-06).
--
-- No hay login en oee_unificado_v2.html, así que `responsable` es texto
-- libre, igual que `operario` en oee_incidencia_turno (migración 018).
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS oee_revision_acciones (
    id            BIGSERIAL    PRIMARY KEY,
    fecha         DATE         NOT NULL,
    turno         VARCHAR(1)   NOT NULL CHECK (turno IN ('M', 'T', 'N')),
    grupo         VARCHAR(40)  NOT NULL CHECK (grupo IN ('PLANTA', 'DOBLADO_CNC', 'SOLDADURA', 'TERMOCONFORMADO')),
    accion        TEXT         NOT NULL,
    maquina       VARCHAR(120),
    responsable   VARCHAR(100),
    plazo         DATE,
    estado        VARCHAR(20)  NOT NULL DEFAULT 'PENDIENTE' CHECK (estado IN ('PENDIENTE', 'HECHO')),
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);

COMMENT ON TABLE  oee_revision_acciones             IS 'Acciones acordadas en la reunión diaria de turno (módulo "Revisión de Operaciones"), por fecha+turno+grupo';
COMMENT ON COLUMN oee_revision_acciones.fecha       IS 'Jornada productiva (Dia_productivo), no fecha natural';
COMMENT ON COLUMN oee_revision_acciones.turno       IS 'Turno: M (Mañana) | T (Tarde) | N (Noche)';
COMMENT ON COLUMN oee_revision_acciones.grupo       IS 'PLANTA (toda la planta) | DOBLADO_CNC | SOLDADURA | TERMOCONFORMADO';
COMMENT ON COLUMN oee_revision_acciones.accion      IS 'Texto libre: qué se va a hacer';
COMMENT ON COLUMN oee_revision_acciones.maquina     IS 'Máquina concreta a la que se refiere la acción, opcional (Cod_maquina o Desc_maquina)';
COMMENT ON COLUMN oee_revision_acciones.responsable IS 'Nombre de quien se responsabiliza, texto libre (sin login en esta app)';
COMMENT ON COLUMN oee_revision_acciones.plazo       IS 'Fecha límite acordada, opcional';
COMMENT ON COLUMN oee_revision_acciones.estado      IS 'PENDIENTE | HECHO';

CREATE INDEX IF NOT EXISTS idx_oee_revision_acciones_fecha_turno_grupo
    ON oee_revision_acciones (fecha, turno, grupo);

INSERT INTO schema_migrations (version, description) VALUES
    ('020', 'oee_revision_acciones: acciones acordadas en la reunión de turno, por fecha/turno/grupo')
ON CONFLICT (version) DO NOTHING;

COMMIT;
