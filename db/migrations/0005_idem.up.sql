-- 0005_idem — memoria del `_idem` del formulario de fichaje.
--
-- Por qué esta tabla y no una columna en `punch`: el documento canónico v1 está cerrado
-- en nueve campos (docs/EVIDENCE.md §3) y su hash es lo que da valor a la evidencia.
-- Añadirle un campo que depende de lo que mande el cliente cambiaría el hash de todas las
-- marcas y con él los ya emitidos. La clave de idempotencia es del transporte, no del
-- registro, así que vive aparte.
--
-- Esta tabla NO es evidencia: se puede borrar (por ejemplo, al depurar envíos viejos) sin
-- tocar una sola fila de `punch`. Por eso no lleva los triggers de la 0002.
--
-- Dos garantías:
--   * UNIQUE (worker_id, idem): el mismo `_idem` de la misma persona no crea dos marcas.
--     La clave es por trabajador a propósito: el mismo valor de dos personas distintas no
--     es el mismo envío.
--   * punch_uid REFERENCES punch: la clave apunta siempre a una marca que existe.

CREATE TABLE punch_idem (
    uid         uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    worker_id   uuid NOT NULL REFERENCES worker (uid),
    idem        text NOT NULL,
    punch_uid   uuid NOT NULL REFERENCES punch (uid),
    created_at  timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT punch_idem_once UNIQUE (worker_id, idem),
    CONSTRAINT punch_idem_value_format CHECK (idem ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$')
);

COMMENT ON TABLE punch_idem IS 'Clave `_idem` del formulario: qué marca contestó a qué envío. No es evidencia y se puede purgar.';
COMMENT ON COLUMN punch_idem.idem IS 'Valor de `_idem` recibido del formulario. Se compara byte a byte, sin normalizar.';
COMMENT ON COLUMN punch_idem.punch_uid IS 'La marca con la que se contestó ese envío.';

CREATE INDEX punch_idem_punch_idx ON punch_idem (punch_uid);
