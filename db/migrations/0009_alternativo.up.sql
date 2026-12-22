-- 0009_alternativo — el registro alternativo entra al libro por la puerta de siempre.
--
-- STPS, DOF 16/12/2026, Disposición Séptima fracción VI: cuando no hay red, ni luz, ni la
-- persona puede llegar al terminal, la marca tiene que poder tomarse igual y **incorporarse
-- al sistema al restablecerse las condiciones**, conservando *la fecha y hora originales*.
--
-- Lo que esta migración NO hace, a propósito:
--   · no toca el documento canónico v1 (sigue con sus nueve campos): la marca alternativa
--     entra como cualquier otra, con su `occurred_at` —la hora declarada por el terminal— y
--     su hash. Si se añadiera un campo al canónico, cambiarían todos los hashes ya emitidos;
--   · no relaja la cadena: `punch` sigue siendo append-only y con el mismo trigger de hash.
--
-- Lo que sí cambia:
--   · `punch.origin` admite un cuarto valor, `alternativo`, que es un campo que ya estaba en
--     el canónico: no hay campo nuevo, hay un valor nuevo. Por eso el hash de las marcas
--     anteriores no se mueve ni un byte;
--   · nace `punch_alternativo`, la anotación de la marca: de dónde vino (kiosko o fichero de
--     contingencia), qué identificador de evento tenía (la clave de idempotencia), qué hora
--     declaró el terminal, contra qué última referencia de reloj se tomó, cuánto se desviaba
--     su reloj y cuándo se incorporó. Esto **no es evidencia del libro** —el hash ya está en
--     `punch`— sino la trazabilidad de la incorporación, que es justo lo que la norma pide
--     poder declarar en el documento exportado.
--
-- `captured_at` repite `punch.occurred_at` a propósito: es la hora tal como la declaró el
-- terminal, guardada aparte para poder compararla contra el instante que entró al libro. Un
-- trigger impide que las dos se separen: si la anotación no coincide con la marca, no entra.

ALTER TABLE punch DROP CONSTRAINT punch_origin_valid;
ALTER TABLE punch ADD CONSTRAINT punch_origin_valid
    CHECK (origin IN ('web', 'terminal', 'api', 'alternativo'));

COMMENT ON COLUMN punch.origin IS
    'Origen de la marca: web, terminal fija, API o alternativo (tomada sin red/contingencia y incorporada después).';

CREATE TABLE punch_alternativo (
    uid                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    event_id            text NOT NULL,
    punch_uid           uuid NOT NULL REFERENCES punch (uid),
    canal               text NOT NULL,
    device_code         text,
    captured_at         timestamptz NOT NULL,
    clock_reference_at  timestamptz,
    offset_seconds      integer,
    incorporated_at     timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT punch_alternativo_event_once UNIQUE (event_id),
    CONSTRAINT punch_alternativo_una_por_marca UNIQUE (punch_uid),
    CONSTRAINT punch_alternativo_event_id_format
        CHECK (event_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$'),
    CONSTRAINT punch_alternativo_canal_valid CHECK (canal IN ('kiosco', 'fichero')),
    CONSTRAINT punch_alternativo_device_format
        CHECK (device_code IS NULL OR device_code ~ '^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$'),
    -- O hay referencia de reloj y desvío conocido, o no hay ninguna de las dos cosas y se
    -- declara como desconocido. Media verdad (una sin la otra) no se guarda.
    CONSTRAINT punch_alternativo_offset_pair
        CHECK ((clock_reference_at IS NULL) = (offset_seconds IS NULL)),
    CONSTRAINT punch_alternativo_offset_range
        CHECK (offset_seconds IS NULL OR abs(offset_seconds) <= 86400)
);

COMMENT ON TABLE punch_alternativo IS
    'Anotación de una marca tomada de forma alternativa (sin red, corte de energía, fichero de contingencia). No es evidencia: el hash vive en punch.';
COMMENT ON COLUMN punch_alternativo.event_id IS
    'Identificador del evento en el terminal (o en el fichero de contingencia). Es la clave de idempotencia: un evento entra una sola vez.';
COMMENT ON COLUMN punch_alternativo.captured_at IS
    'Hora tal como la declaró el terminal: es la hora original que entra al libro como occurred_at.';
COMMENT ON COLUMN punch_alternativo.clock_reference_at IS
    'Último reloj de referencia sincronizado contra el que se tomó la marca. NULL = el terminal no tenía referencia.';
COMMENT ON COLUMN punch_alternativo.offset_seconds IS
    'Desvío conocido del reloj del terminal respecto de la referencia, en segundos (positivo = el terminal iba adelantado).';
COMMENT ON COLUMN punch_alternativo.incorporated_at IS
    'Cuándo entró la marca al libro. Junto con captured_at, es el desfase de incorporación que se declara en el registro exportado.';

-- La anotación es inmutable, igual que el libro: se escribe una vez y no se corrige a mano.
-- (Corregir una marca alternativa se hace como cualquier otra: otra marca + punch_correction.)
CREATE TRIGGER punch_alternativo_append_only BEFORE UPDATE OR DELETE ON punch_alternativo
FOR EACH ROW EXECUTE FUNCTION openclockin_reject_mutation();
CREATE TRIGGER punch_alternativo_no_truncate BEFORE TRUNCATE ON punch_alternativo
FOR EACH STATEMENT EXECUTE FUNCTION openclockin_reject_mutation();

REVOKE UPDATE, DELETE, TRUNCATE ON punch_alternativo FROM PUBLIC;

-- La anotación y la marca no pueden contar cosas distintas: si no coinciden, no entra.
CREATE FUNCTION openclockin_alternativo_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    marca record;
BEGIN
    SELECT p.occurred_at, p.origin INTO marca FROM punch p WHERE p.uid = NEW.punch_uid;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'punch_alternativo apunta a una marca que no existe (%)', NEW.punch_uid
            USING ERRCODE = 'check_violation';
    END IF;

    IF marca.origin IS DISTINCT FROM 'alternativo' THEN
        RAISE EXCEPTION 'la marca % no es de origen alternativo (origin=%)', NEW.punch_uid, marca.origin
            USING ERRCODE = 'check_violation',
                  HINT = 'La anotación va con una marca que declaró origin = alternativo en su documento canónico.';
    END IF;

    IF NEW.captured_at IS DISTINCT FROM marca.occurred_at THEN
        RAISE EXCEPTION 'captured_at (%) no coincide con punch.occurred_at (%)',
            NEW.captured_at, marca.occurred_at
            USING ERRCODE = 'check_violation',
                  HINT = 'La hora original que se declara y la que entró al libro tienen que ser la misma: no se reescribe la hora.';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER punch_alternativo_verify_marca BEFORE INSERT ON punch_alternativo
FOR EACH ROW EXECUTE FUNCTION openclockin_alternativo_before_insert();

CREATE INDEX punch_alternativo_incorporado_idx ON punch_alternativo (incorporated_at);
