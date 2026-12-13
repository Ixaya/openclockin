-- 0002_append_only — la inmutabilidad vive en la base, no en la aplicación.
--
-- Dos garantías distintas, y hacen falta las dos:
--   1) Nadie puede UPDATE/DELETE/TRUNCATE una fila de evidencia (trigger de rechazo).
--   2) El hash que la aplicación calculó se puede comprobar contra el documento
--      canónico guardado, sin volver a ejecutar el código de la aplicación: si el
--      documento canónico dice una cosa y record_hash dice otra, el INSERT no entra.
--
-- Ojo: un trigger se dispara también para el dueño de la tabla, que es lo que hace
-- falta aquí (un GRANT/REVOKE no protege al dueño ni al superusuario). En producción
-- se recomienda además que la aplicación conecte con un rol que sólo tenga
-- INSERT/SELECT/REFERENCES sobre punch, punch_correction, seal, seal_refresh y
-- evidence_bundle; ver docs/EVIDENCE.md.

CREATE FUNCTION openclockin_reject_mutation() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'append-only: % en % no está permitido', TG_OP, TG_TABLE_NAME
        USING ERRCODE = 'insufficient_privilege',
              HINT = 'La evidencia no se edita ni se borra. Para corregir una marca: INSERT de una marca nueva con supersedes_uid más una fila en punch_correction.';
END;
$$;

COMMENT ON FUNCTION openclockin_reject_mutation() IS 'Rechaza toda mutación sobre tablas de evidencia (SQLSTATE 42501).';

DO $$
DECLARE
    t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['punch', 'punch_correction', 'seal', 'seal_refresh', 'evidence_bundle'] LOOP
        EXECUTE format(
            'CREATE TRIGGER %I_append_only BEFORE UPDATE OR DELETE ON %I '
            'FOR EACH ROW EXECUTE FUNCTION openclockin_reject_mutation()', t, t);
        EXECUTE format(
            'CREATE TRIGGER %I_no_truncate BEFORE TRUNCATE ON %I '
            'FOR EACH STATEMENT EXECUTE FUNCTION openclockin_reject_mutation()', t, t);
    END LOOP;
END
$$;

REVOKE UPDATE, DELETE, TRUNCATE ON punch, punch_correction, seal, seal_refresh, evidence_bundle FROM PUBLIC;

-- ---------------------------------------------------------------- punch (marca)

CREATE FUNCTION openclockin_punch_before_insert() RETURNS trigger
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

CREATE TRIGGER punch_verify_canonical BEFORE INSERT ON punch
FOR EACH ROW EXECUTE FUNCTION openclockin_punch_before_insert();

-- ---------------------------------------------------- punch_correction

CREATE FUNCTION openclockin_correction_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    doc             jsonb := NEW.canonical::jsonb;
    corrected_hash  bytea;
    replaced_supersedes uuid;
    corrected_worker uuid;
    corrected_site   uuid;
    replaced_worker  uuid;
    replaced_site    uuid;
BEGIN
    IF sha256(convert_to(NEW.canonical, 'UTF8')) <> NEW.record_hash THEN
        RAISE EXCEPTION 'punch_correction.record_hash no corresponde a sha256(canonical)'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'correction_uid' IS DISTINCT FROM NEW.uid::text THEN
        RAISE EXCEPTION 'canonical.correction_uid no coincide con punch_correction.uid'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'supersedes_punch_uid' IS DISTINCT FROM NEW.corrects_uid::text THEN
        RAISE EXCEPTION 'canonical.supersedes_punch_uid no coincide con punch_correction.corrects_uid'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'replaces_punch_uid' IS DISTINCT FROM NEW.replaces_uid::text THEN
        RAISE EXCEPTION 'canonical.replaces_punch_uid no coincide con punch_correction.replaces_uid'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'supersedes_hash' IS DISTINCT FROM encode(NEW.corrects_hash, 'hex') THEN
        RAISE EXCEPTION 'canonical.supersedes_hash no coincide con punch_correction.corrects_hash'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'author' IS DISTINCT FROM NEW.author THEN
        RAISE EXCEPTION 'canonical.author no coincide con punch_correction.author'
            USING ERRCODE = 'check_violation';
    END IF;

    IF doc ->> 'reason' IS DISTINCT FROM NEW.reason THEN
        RAISE EXCEPTION 'canonical.reason no coincide con punch_correction.reason'
            USING ERRCODE = 'check_violation';
    END IF;

    SELECT record_hash, worker_id, site_id
      INTO corrected_hash, corrected_worker, corrected_site
      FROM punch WHERE uid = NEW.corrects_uid;

    IF corrected_hash IS DISTINCT FROM NEW.corrects_hash THEN
        RAISE EXCEPTION 'punch_correction.corrects_hash no es el hash vigente de la marca corregida'
            USING ERRCODE = 'check_violation',
                  HINT = 'Se corrige sobre el último eslabón de la cadena, no sobre un hash inventado.';
    END IF;

    SELECT supersedes_uid, worker_id, site_id
      INTO replaced_supersedes, replaced_worker, replaced_site
      FROM punch WHERE uid = NEW.replaces_uid;

    IF replaced_supersedes IS DISTINCT FROM NEW.corrects_uid THEN
        RAISE EXCEPTION 'la marca sustituta debe declarar supersedes_uid = marca corregida'
            USING ERRCODE = 'check_violation';
    END IF;

    IF replaced_worker IS DISTINCT FROM corrected_worker OR replaced_site IS DISTINCT FROM corrected_site THEN
        RAISE EXCEPTION 'la marca sustituta no puede cambiar de trabajador ni de centro de trabajo'
            USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER punch_correction_verify_canonical BEFORE INSERT ON punch_correction
FOR EACH ROW EXECUTE FUNCTION openclockin_correction_before_insert();

-- ------------------------------------------------------------------ seal

CREATE FUNCTION openclockin_seal_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    punch_hash bytea;
BEGIN
    SELECT record_hash INTO punch_hash FROM punch WHERE uid = NEW.punch_uid;

    IF NEW.message_imprint IS DISTINCT FROM punch_hash THEN
        RAISE EXCEPTION 'seal.message_imprint no es el record_hash de la marca sellada'
            USING ERRCODE = 'check_violation',
                  HINT = 'NOM-151 A.2.2: se sella la huella de la marca, y tiene que ser esa.';
    END IF;

    IF sha256(NEW.token) <> NEW.token_sha256 THEN
        RAISE EXCEPTION 'seal.token_sha256 no corresponde a sha256(token)'
            USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER seal_verify_token BEFORE INSERT ON seal
FOR EACH ROW EXECUTE FUNCTION openclockin_seal_before_insert();

-- ------------------------------------------------------------ seal_refresh

CREATE FUNCTION openclockin_seal_refresh_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    parent_token_sha bytea;
BEGIN
    SELECT token_sha256 INTO parent_token_sha FROM seal WHERE uid = NEW.seal_uid;

    IF NEW.message_imprint IS DISTINCT FROM parent_token_sha THEN
        RAISE EXCEPTION 'seal_refresh.message_imprint no es el SHA-256 del token refrendado'
            USING ERRCODE = 'check_violation',
                  HINT = 'El refrendo (A.4.2.f) sella la constancia anterior, no la marca.';
    END IF;

    IF sha256(NEW.token) <> NEW.token_sha256 THEN
        RAISE EXCEPTION 'seal_refresh.token_sha256 no corresponde a sha256(token)'
            USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER seal_refresh_verify_token BEFORE INSERT ON seal_refresh
FOR EACH ROW EXECUTE FUNCTION openclockin_seal_refresh_before_insert();

-- --------------------------------------------------------- evidence_bundle

CREATE FUNCTION openclockin_evidence_bundle_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF sha256(convert_to(NEW.canonical, 'UTF8')) <> NEW.bundle_sha256 THEN
        RAISE EXCEPTION 'evidence_bundle.bundle_sha256 no corresponde a sha256(canonical)'
            USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER evidence_bundle_verify_hash BEFORE INSERT ON evidence_bundle
FOR EACH ROW EXECUTE FUNCTION openclockin_evidence_bundle_before_insert();
