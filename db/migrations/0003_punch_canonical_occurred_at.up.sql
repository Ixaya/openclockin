-- 0003_punch_canonical_occurred_at — el instante de la marca también queda atado al documento.
--
-- La 0002 comprobaba identidad, tipo, origen, día, trabajador, centro y supersedes contra
-- el documento canónico, pero no `occurred_at`. El hueco era real: un INSERT directo (o un
-- COPY) con la columna a una hora y el documento a otra entraba sin queja, y sólo
-- `bin/verify-chain` lo delataba después. La base puede hacerlo antes, porque el formato
-- del instante dentro del documento es fijo (UTC, microsegundos, ver `Instant::CANON_FORMAT`)
-- y `to_char` lo reproduce exactamente.
--
-- No se reimplementa aquí el resto de la canonicalización (orden de claves, escapes,
-- versión): eso sigue siendo trabajo del verificador, que sí sabe reconstruir el documento
-- completo. Aquí sólo se ata el campo que faltaba.

CREATE OR REPLACE FUNCTION openclockin_punch_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    doc            jsonb := NEW.canonical::jsonb;
    worker_code    text;
    site_code      text;
    occurred_canon text := to_char(NEW.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"');
BEGIN
    IF sha256(convert_to(NEW.canonical, 'UTF8')) <> NEW.record_hash THEN
        RAISE EXCEPTION 'punch.record_hash no corresponde a sha256(canonical)'
            USING ERRCODE = 'check_violation',
                  HINT = 'El hash se calcula sobre el documento canónico exacto que se guarda en la columna canonical.';
    END IF;

    IF doc ->> 'punch_uid' IS DISTINCT FROM NEW.uid::text THEN
        RAISE EXCEPTION 'canonical.punch_uid (% ) no coincide con punch.uid (%)', doc ->> 'punch_uid', NEW.uid
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'kind' IS DISTINCT FROM NEW.kind THEN
        RAISE EXCEPTION 'canonical.kind (%) no coincide con punch.kind (%)', doc ->> 'kind', NEW.kind
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'origin' IS DISTINCT FROM NEW.origin THEN
        RAISE EXCEPTION 'canonical.origin (%) no coincide con punch.origin (%)', doc ->> 'origin', NEW.origin
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'shift_date' IS DISTINCT FROM to_char(NEW.shift_date, 'YYYY-MM-DD') THEN
        RAISE EXCEPTION 'canonical.shift_date (%) no coincide con punch.shift_date (%)',
            doc ->> 'shift_date', NEW.shift_date
            USING ERRCODE = 'check_violation';
    END IF;

    -- El instante es el único dato que identifica el cuándo de la marca: si la columna y el
    -- documento pueden decir horas distintas, el documento deja de comprometer el momento.
    IF doc ->> 'occurred_at' IS DISTINCT FROM occurred_canon THEN
        RAISE EXCEPTION 'canonical.occurred_at (%) no coincide con punch.occurred_at (%)',
            doc ->> 'occurred_at', occurred_canon
            USING ERRCODE = 'check_violation',
                  HINT = 'occurred_at va dentro del documento canónico en UTC con seis decimales; no puede editarse por separado.';
    END IF;

    IF coalesce(doc ->> 'supersedes', '') IS DISTINCT FROM coalesce(NEW.supersedes_uid::text, '') THEN
        RAISE EXCEPTION 'canonical.supersedes no coincide con punch.supersedes_uid'
            USING ERRCODE = 'check_violation';
    END IF;

    SELECT code INTO worker_code FROM worker WHERE uid = NEW.worker_id;
    IF doc ->> 'worker_code' IS DISTINCT FROM worker_code THEN
        RAISE EXCEPTION 'canonical.worker_code (%) no coincide con el trabajador de la fila (%)', doc ->> 'worker_code', worker_code
            USING ERRCODE = 'check_violation';
    END IF;

    SELECT code INTO site_code FROM site WHERE uid = NEW.site_id;
    IF doc ->> 'site_code' IS DISTINCT FROM site_code THEN
        RAISE EXCEPTION 'canonical.site_code (%) no coincide con el centro de trabajo de la fila (%)', doc ->> 'site_code', site_code
            USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;

COMMENT ON FUNCTION openclockin_punch_before_insert() IS
    'Verifica, en la base, que el documento canónico y el hash cuadran con las columnas de la fila, incluido occurred_at.';
