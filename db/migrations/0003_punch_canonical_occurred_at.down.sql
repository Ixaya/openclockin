-- Reversión de 0003: se vuelve a la función de la 0002, sin la comprobación del instante.

CREATE OR REPLACE FUNCTION openclockin_punch_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    doc            jsonb := NEW.canonical::jsonb;
    worker_code    text;
    site_code      text;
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

COMMENT ON FUNCTION openclockin_punch_before_insert() IS NULL;
