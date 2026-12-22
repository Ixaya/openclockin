-- 0009_alternativo — registro alternativo (STPS, Disposiciones Cuarta y Séptima, fracción VI).
--
-- El problema que resuelve: si el terminal no tiene red, hoy no hay marca. La norma pide un
-- mecanismo que la capture y que la incorpore después **conservando la fecha y hora
-- originales**, con integridad y trazabilidad.
--
-- Por qué una bandeja y no una columna en `punch`:
--   * `event_uid` es la clave de idempotencia del evento y es, además, el uid de la marca.
--     El PRIMARY KEY impone «una sola fila por marca» sin un SELECT previo que dos procesos
--     puedan romper a la vez.
--   * Los datos del alternativo (referencia de reloj, desvío declarado, hora de captura, hora
--     de incorporación, firma) no entran al documento canónico v1: si entraran, cambiarían
--     los hashes ya emitidos. Viven aquí y se unen por `punch_uid`.
--   * La tabla es append-only como el libro: sólo se permite UNA transición por fila, de
--     «pendiente» (`punch_uid` NULL) a «incorporada». Ni un UPDATE de los datos de captura
--     ni un DELETE.
--
-- `occurred_at` es la hora original declarada por el terminal (su último reloj de referencia
-- sincronizado más el tiempo transcurrido), no la hora de llegada. `captured_at` es la hora
-- de pared del terminal, que puede estar desviada; `clock_offset_seconds` dice cuánto, para
-- que el desfase se vea en el registro exportado en vez de esconderse.

CREATE TABLE alternative_event (
    event_uid            uuid PRIMARY KEY,
    terminal_code        text NOT NULL,
    source               text NOT NULL,
    worker_code          text NOT NULL,
    site_code            text NOT NULL,
    kind                 text NOT NULL,
    occurred_at          timestamptz NOT NULL,
    captured_at          timestamptz NOT NULL,
    clock_reference_at   timestamptz,
    clock_offset_seconds integer NOT NULL,
    signature            text NOT NULL,
    payload              text NOT NULL,
    payload_sha256       bytea NOT NULL,
    received_at          timestamptz NOT NULL DEFAULT now(),
    punch_uid            uuid UNIQUE REFERENCES punch (uid),
    incorporated_at      timestamptz,
    CONSTRAINT alternative_source_valid CHECK (source IN ('kiosk', 'file')),
    CONSTRAINT alternative_kind_valid CHECK (kind IN ('in', 'out', 'meal_start', 'meal_end', 'break_start', 'break_end')),
    CONSTRAINT alternative_terminal_format CHECK (terminal_code ~ '^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$'),
    CONSTRAINT alternative_worker_format CHECK (worker_code ~ '^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$'),
    CONSTRAINT alternative_site_format CHECK (site_code ~ '^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$'),
    CONSTRAINT alternative_offset_range CHECK (clock_offset_seconds BETWEEN -86400 AND 86400),
    CONSTRAINT alternative_signature_format CHECK (signature ~ '^[0-9a-f]{64}$'),
    CONSTRAINT alternative_payload_is_json CHECK (payload::jsonb IS NOT NULL),
    CONSTRAINT alternative_payload_hash_len CHECK (octet_length(payload_sha256) = 32),
    CONSTRAINT alternative_incorporated_pair CHECK ((punch_uid IS NULL) = (incorporated_at IS NULL)),
    CONSTRAINT alternative_captured_before_incorporation CHECK (incorporated_at IS NULL OR incorporated_at >= received_at)
);

COMMENT ON TABLE alternative_event IS 'Bandeja de eventos alternativos (kiosko sin red o fichero de contingencia). Append-only; una sola incorporación por evento.';
COMMENT ON COLUMN alternative_event.event_uid IS 'Identificador del evento en el terminal. Es también el uid de la marca al incorporarse: la PK impone la idempotencia.';
COMMENT ON COLUMN alternative_event.occurred_at IS 'Hora original de la marca, según el último reloj de referencia sincronizado del terminal. Es la que se incorpora al libro.';
COMMENT ON COLUMN alternative_event.captured_at IS 'Hora de pared del terminal al capturar. Puede estar desviada; el desvío se declara en clock_offset_seconds.';
COMMENT ON COLUMN alternative_event.clock_reference_at IS 'Instante del último reloj de referencia sincronizado con el servidor, si el terminal lo conoce.';
COMMENT ON COLUMN alternative_event.clock_offset_seconds IS 'Desvío declarado del reloj del terminal frente a la referencia, en segundos (positivo = terminal adelantado).';
COMMENT ON COLUMN alternative_event.signature IS 'HMAC-SHA256 del evento con la clave de la instalación: un fichero manipulado no se incorpora.';
COMMENT ON COLUMN alternative_event.payload IS 'Documento canónico exacto del evento tal como se recibió y firmó.';
COMMENT ON COLUMN alternative_event.payload_sha256 IS 'SHA-256 del payload, atado por trigger para que no se edite por separado.';
COMMENT ON COLUMN alternative_event.punch_uid IS 'La marca del libro que se creó al incorporar. NULL mientras espera.';
COMMENT ON COLUMN alternative_event.incorporated_at IS 'Hora del servidor en que se incorporó al libro: junto a occurred_at deja ver el desfase de la incorporación.';

CREATE INDEX alternative_event_pending_idx ON alternative_event (received_at) WHERE punch_uid IS NULL;
CREATE INDEX alternative_event_occurred_idx ON alternative_event (occurred_at);
CREATE INDEX alternative_event_punch_idx ON alternative_event (punch_uid);

-- Ataduras de la bandeja: el hash del payload y la coherencia mínima se comprueban en la base.
CREATE OR REPLACE FUNCTION openclockin_alternative_event_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    doc jsonb := NEW.payload::jsonb;
BEGIN
    IF sha256(convert_to(NEW.payload, 'UTF8')) <> NEW.payload_sha256 THEN
        RAISE EXCEPTION 'alternative_event.payload_sha256 no corresponde a sha256(payload)'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'event_uid' IS DISTINCT FROM NEW.event_uid::text THEN
        RAISE EXCEPTION 'payload.event_uid no coincide con event_uid'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'occurred_at' IS DISTINCT FROM to_char(NEW.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') THEN
        RAISE EXCEPTION 'payload.occurred_at no coincide con occurred_at'
            USING ERRCODE = 'check_violation',
                  HINT = 'La hora original va dentro del payload firmado y en la columna: no pueden decir horas distintas.';
    END IF;

    IF doc ->> 'captured_at' IS DISTINCT FROM to_char(NEW.captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') THEN
        RAISE EXCEPTION 'payload.captured_at no coincide con captured_at'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'clock_offset_seconds' IS DISTINCT FROM NEW.clock_offset_seconds::text THEN
        RAISE EXCEPTION 'payload.clock_offset_seconds no coincide con la columna'
            USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;

-- Inmutabilidad: ni borrado, ni edición de la captura, ni una segunda incorporación.
CREATE OR REPLACE FUNCTION openclockin_alternative_event_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'alternative_event es append-only: no se borra'
            USING ERRCODE = 'check_violation';
    END IF;

    IF NEW.event_uid IS DISTINCT FROM OLD.event_uid
       OR NEW.terminal_code IS DISTINCT FROM OLD.terminal_code
       OR NEW.source IS DISTINCT FROM OLD.source
       OR NEW.worker_code IS DISTINCT FROM OLD.worker_code
       OR NEW.site_code IS DISTINCT FROM OLD.site_code
       OR NEW.kind IS DISTINCT FROM OLD.kind
       OR NEW.occurred_at IS DISTINCT FROM OLD.occurred_at
       OR NEW.captured_at IS DISTINCT FROM OLD.captured_at
       OR NEW.clock_reference_at IS DISTINCT FROM OLD.clock_reference_at
       OR NEW.clock_offset_seconds IS DISTINCT FROM OLD.clock_offset_seconds
       OR NEW.signature IS DISTINCT FROM OLD.signature
       OR NEW.payload IS DISTINCT FROM OLD.payload
       OR NEW.payload_sha256 IS DISTINCT FROM OLD.payload_sha256
       OR NEW.received_at IS DISTINCT FROM OLD.received_at
    THEN
        RAISE EXCEPTION 'los datos de captura de alternative_event no se editan'
            USING ERRCODE = 'check_violation',
                  HINT = 'Sólo se permite pasar de pendiente a incorporada (punch_uid e incorporated_at).';
    END IF;

    IF OLD.punch_uid IS NOT NULL THEN
        RAISE EXCEPTION 'el evento % ya está incorporado: no se incorpora dos veces', OLD.event_uid
            USING ERRCODE = 'check_violation';
    END IF;

    IF NEW.punch_uid IS NULL OR NEW.incorporated_at IS NULL THEN
        RAISE EXCEPTION 'la incorporación marca punch_uid e incorporated_at a la vez'
            USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER alternative_event_before_insert
    BEFORE INSERT ON alternative_event
    FOR EACH ROW EXECUTE FUNCTION openclockin_alternative_event_before_insert();

CREATE TRIGGER alternative_event_guard
    BEFORE UPDATE ON alternative_event
    FOR EACH ROW EXECUTE FUNCTION openclockin_alternative_event_guard();

CREATE TRIGGER alternative_event_no_delete
    BEFORE DELETE ON alternative_event
    FOR EACH ROW EXECUTE FUNCTION openclockin_alternative_event_guard();
