-- 0008_public_anchor — el anclaje público entra en el registro, con su nivel y sin disfrazarse
-- de constancia.
--
-- Qué añade y por qué cada cosa:
--
--   1. **`sealing_provider.kind`**: hasta la 0007 «proveedor» significaba «PSC que habla
--      RFC 3161». Un anclaje público (OpenTimestamps, un registro de transparencia) responde a
--      la misma pregunta —dame prueba de esta huella— pero NO es un PSC: no lo acredita la
--      Secretaría de Economía y no emite constancias de conservación. Se distinguen en la
--      base, no en un comentario, y por eso `psc_code`, `legal_name` y `dof_accredited_on`
--      pasan a ser nulos **sólo** para los tipos que no son PSC, con un CHECK que impide que
--      un anclaje se apunte la identidad de un prestador acreditado.
--
--   2. **Un activo por tipo, no uno por instancia**: «defensa en profundidad» es tener a la vez
--      el token del PSC y el anclaje público. La regla de la 0007 (un solo activo) queda como
--      «uno activo de cada tipo», así que puede haber un PSC y un anclaje a la vez, y nunca dos
--      del mismo tipo (dos anclajes simultáneos serían dos configuraciones peleándose).
--
--   3. **`seal.level`**: el nivel se derivaba de la implementación al sellar, pero un recibo se
--      lee años después, cuando la configuración ya es otra. Se copia con la constancia, como
--      se copia la cadena CA. Un token RFC 3161 jamás puede declararse `public_anchor`: lo
--      impide un CHECK.
--
--   4. **Tabla `anchor`**: la prueba de un anclaje (el `.ots` o la prueba de inclusión) con su
--      nivel y su estado (`pending` mientras el calendario no la confirma). Es evidencia: nace
--      inmutable, como `seal`, y la última prueba de una marca puede sustituir a la anterior
--      (`upgrades_uid`), que se conserva: un `.ots` pendiente de hoy es parte del expediente.
--
-- Lo que esta migración NO hace: llamar constancia a un anclaje. `anchor.level` sólo admite
-- `public_anchor`, y `anchor` no se puede confundir con `seal` porque son tablas distintas y
-- ninguna fila de `seal` puede nacer de un anclaje.

-- ------------------------------------------------------- de qué tipo es el proveedor
ALTER TABLE sealing_provider
    ADD COLUMN kind text NOT NULL DEFAULT 'rfc3161';

ALTER TABLE sealing_provider
    ADD CONSTRAINT sealing_provider_kind_valid
        CHECK (kind IN ('rfc3161', 'opentimestamps', 'transparency_log'));

-- Un PSC tiene identidad de prestador; un anclaje público no la tiene y no puede inventarla.
ALTER TABLE sealing_provider
    ALTER COLUMN psc_code DROP NOT NULL,
    ALTER COLUMN legal_name DROP NOT NULL;

ALTER TABLE sealing_provider
    ADD CONSTRAINT sealing_provider_psc_identity
        CHECK (
            (kind = 'rfc3161' AND psc_code IS NOT NULL AND legal_name IS NOT NULL)
            OR (kind <> 'rfc3161' AND psc_code IS NULL AND legal_name IS NULL AND dof_accredited_on IS NULL)
        );

COMMENT ON COLUMN sealing_provider.kind IS 'rfc3161 (PSC acreditado: emite constancias) | opentimestamps | transparency_log (anclajes públicos: acreditan existencia, no son constancias).';
COMMENT ON COLUMN sealing_provider.psc_code IS 'Identidad del prestador (sólo kind=rfc3161). NULL en un anclaje público: un calendario no es un PSC.';
COMMENT ON COLUMN sealing_provider.dof_accredited_on IS 'Fecha de acreditación publicada en el DOF (sólo kind=rfc3161, y nula en su entorno de pruebas). Un anclaje público no tiene fecha de acreditación.';

-- Un activo por tipo: el PSC y el anclaje conviven, dos del mismo tipo no.
DROP INDEX IF EXISTS sealing_provider_one_active;
CREATE UNIQUE INDEX sealing_provider_one_active_per_kind ON sealing_provider (kind) WHERE active;

COMMENT ON INDEX sealing_provider_one_active_per_kind IS 'Un proveedor activo de cada tipo: a lo sumo un PSC y a lo sumo un anclaje público. Encadenarlos es la defensa en profundidad.';

-- La puerta de producción sigue siendo la de la 0007, pero la conformidad la exige un PSC:
-- un anclaje público no tiene certificado que probar, y pedirle una prueba de PSC sería
-- pedirle que finja.
CREATE OR REPLACE FUNCTION openclockin_sealing_provider_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.active AND NEW.environment = 'production' AND NEW.kind = 'rfc3161' THEN
        IF NEW.endpoint NOT LIKE 'https://%' THEN
            RAISE EXCEPTION 'en producción el proveedor tiene que ir por HTTPS y % no lo es', NEW.endpoint;
        END IF;

        IF NOT EXISTS (
            SELECT 1
              FROM sealing_provider probado
             WHERE probado.psc_code = NEW.psc_code
               AND probado.uid <> NEW.uid
               AND probado.conformance_ok IS TRUE
               AND probado.conformance_tested_at IS NOT NULL
        ) THEN
            RAISE EXCEPTION
                'no se puede activar en producción un proveedor sin prueba de conformidad registrada (psc_code=%)',
                NEW.psc_code;
        END IF;
    END IF;

    RETURN NEW;
END;
$$;

COMMENT ON FUNCTION openclockin_sealing_provider_guard() IS 'Candado de la activación: un PSC en producción exige https y una prueba de conformidad aprobada del mismo psc_code. Un anclaje público no pasa por aquí: no tiene conformidad que probar.';

-- ------------------------------------------------------------- el nivel del sello
ALTER TABLE seal ADD COLUMN level text;

-- Backfill honesto: se deduce de la fila del proveedor que emitió cada sello.
UPDATE seal s
   SET level = CASE WHEN p.environment = 'test' THEN 'test' ELSE 'psc_nom151' END
  FROM sealing_provider p
 WHERE p.code = s.provider_code;

-- Los sellos anteriores a la 0007 (sin proveedor en la base) se sellaron con
-- OPENCLOCKIN_PSC_URL, que en la v1 era la URL de un PSC: se declaran como tal y se dice aquí.
UPDATE seal SET level = 'psc_nom151' WHERE level IS NULL;

ALTER TABLE seal ALTER COLUMN level SET NOT NULL;

ALTER TABLE seal
    ADD CONSTRAINT seal_level_valid
        CHECK (level IN ('psc_nom151', 'public_anchor', 'self_signed', 'test')),
    -- Un token RFC 3161 es una constancia de un tercero; no puede nacer con nivel de anclaje.
    ADD CONSTRAINT seal_level_is_not_an_anchor
        CHECK (level <> 'public_anchor');

COMMENT ON COLUMN seal.level IS 'Nivel de prueba de ESTA constancia, copiado del proveedor al sellar: psc_nom151 (PSC acreditado) o test (TSA de pruebas). Nunca public_anchor: eso vive en la tabla anchor.';

-- --------------------------------------------------------------- el anclaje público
CREATE TABLE anchor (
    uid             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    punch_uid       uuid NOT NULL REFERENCES punch (uid),
    provider_code   text NOT NULL,
    kind            text NOT NULL,
    level           text NOT NULL DEFAULT 'public_anchor',
    digest          bytea NOT NULL,
    proof           bytea NOT NULL,
    proof_sha256    bytea NOT NULL,
    state           text NOT NULL,
    attested_at     timestamptz,
    headers         jsonb,
    detail          text,
    upgrades_uid    uuid REFERENCES anchor (uid),
    anchored_at     timestamptz NOT NULL DEFAULT now(),

    CONSTRAINT anchor_provider_code_shape
        CHECK (provider_code ~ '^[a-z0-9][a-z0-9-]{1,63}$'),
    CONSTRAINT anchor_kind_valid
        CHECK (kind IN ('opentimestamps', 'transparency_log')),
    -- El nivel de un anclaje público es siempre el mismo y nunca se escribe a mano.
    CONSTRAINT anchor_level_is_public
        CHECK (level = 'public_anchor'),
    CONSTRAINT anchor_digest_len
        CHECK (octet_length(digest) = 32),
    CONSTRAINT anchor_proof_present
        CHECK (octet_length(proof) > 0),
    CONSTRAINT anchor_proof_sha_len
        CHECK (octet_length(proof_sha256) = 32),
    CONSTRAINT anchor_state_valid
        CHECK (state IN ('pending', 'confirmed')),
    -- Un anclaje pendiente no acredita ningún instante todavía: si dijera una fecha, mentiría.
    CONSTRAINT anchor_state_has_instant
        CHECK ((state = 'confirmed') = (attested_at IS NOT NULL)),
    CONSTRAINT anchor_detail_length
        CHECK (detail IS NULL OR length(detail) <= 1000),
    -- Una prueba por proveedor y marca: la cadena de pruebas de una marca es una por tercero.
    CONSTRAINT anchor_one_per_provider UNIQUE (punch_uid, provider_code)
);

COMMENT ON TABLE anchor IS 'Prueba de anclaje público de una marca (OpenTimestamps o registro de transparencia). Acredita existencia desde un instante; NO es una constancia NOM-151 y no sustituye a seal.';
COMMENT ON COLUMN anchor.provider_code IS 'Proveedor que emitió la prueba, copiado de sealing_provider.code. Sin clave foránea: la evidencia no puede depender de que la fila del proveedor siga existiendo.';
COMMENT ON COLUMN anchor.digest IS 'SHA-256 del documento canónico de la marca: lo único que se publica. Ni contenido, ni nombre, ni código de trabajador.';
COMMENT ON COLUMN anchor.proof IS 'La prueba tal cual: el fichero .ots (OpenTimestamps) o la prueba de inclusión del registro. Se verifica sin base y sin red.';
COMMENT ON COLUMN anchor.state IS 'pending (el calendario la aceptó y aún no hay bloque) | confirmed (hay atestación que se puede verificar).';
COMMENT ON COLUMN anchor.attested_at IS 'Instante que acredita la prueba ya confirmada (la hora del bloque). Nulo mientras está pendiente.';
COMMENT ON COLUMN anchor.headers IS 'Cabeceras de bloque necesarias para verificar el anclaje sin red: [{height, header}], en hex. Sin ellas la verificación dice «sin verificar», nunca «verificado».';
COMMENT ON COLUMN anchor.upgrades_uid IS 'Prueba anterior de la que ésta es una mejora (pendiente → confirmada). Se conserva: el pendiente forma parte del expediente.';

CREATE INDEX anchor_by_punch ON anchor (punch_uid);
CREATE INDEX anchor_pending_idx ON anchor (provider_code) WHERE state = 'pending';

DO $$
DECLARE
    t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['anchor'] LOOP
        EXECUTE format(
            'CREATE TRIGGER %I_append_only BEFORE UPDATE OR DELETE ON %I '
            'FOR EACH ROW EXECUTE FUNCTION openclockin_reject_mutation()', t, t);
        EXECUTE format(
            'CREATE TRIGGER %I_no_truncate BEFORE TRUNCATE ON %I '
            'FOR EACH STATEMENT EXECUTE FUNCTION openclockin_reject_mutation()', t, t);
    END LOOP;
END
$$;

REVOKE UPDATE, DELETE, TRUNCATE ON anchor FROM PUBLIC;

-- Lo que la base comprueba sola, porque es lo que se publica fuera y no admite un byte de más:
--   * la huella anclada es la de la marca (no otra cosa, ni una huella inventada);
--   * el sha256 de la prueba es su sha256;
--   * quien mejora una prueba apunta a una prueba de la MISMA marca.
CREATE FUNCTION openclockin_anchor_before_insert() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    punch_hash bytea;
    parent_punch uuid;
BEGIN
    SELECT record_hash INTO punch_hash FROM punch WHERE uid = NEW.punch_uid;

    IF NEW.digest IS DISTINCT FROM punch_hash THEN
        RAISE EXCEPTION 'anchor.digest no es el record_hash de la marca anclada'
            USING ERRCODE = 'check_violation',
                  HINT = 'Se ancla la huella del documento canónico, y sólo esa.';
    END IF;

    IF sha256(NEW.proof) <> NEW.proof_sha256 THEN
        RAISE EXCEPTION 'anchor.proof_sha256 no corresponde a sha256(proof)'
            USING ERRCODE = 'check_violation';
    END IF;

    IF NEW.upgrades_uid IS NOT NULL THEN
        SELECT punch_uid INTO parent_punch FROM anchor WHERE uid = NEW.upgrades_uid;
        IF parent_punch IS DISTINCT FROM NEW.punch_uid THEN
            RAISE EXCEPTION 'anchor.upgrades_uid pertenece a otra marca'
                USING ERRCODE = 'check_violation';
        END IF;
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER anchor_verify_proof BEFORE INSERT ON anchor
FOR EACH ROW EXECUTE FUNCTION openclockin_anchor_before_insert();
