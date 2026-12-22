-- 0007_sealing_provider — el PSC deja de ser una variable de entorno y pasa a ser un registro.
--
-- Los doce prestadores acreditados por la Secretaría de Economía hablan el MISMO protocolo
-- (RFC 3161), así que «varios proveedores» no son doce clientes: es un registro con doce
-- filas y una sola implementación. Lo que cambia de uno a otro es el endpoint, la política,
-- la cadena de certificados y cómo se autentica la llamada, y todo eso es dato, no código.
--
-- Dos reglas que esta migración hace cumplir en la base, no en un documento:
--
--   1. **Ninguna credencial en claro.** `auth_secret_ref` es el NOMBRE del secreto (el de la
--      variable de entorno que lo trae), no el valor. El CHECK lo restringe a la forma de un
--      nombre de variable en mayúsculas: `usuario:clave`, un token pegado o una contraseña
--      con guiones o minúsculas no caben, así que no se pueden guardar ni por descuido.
--   2. **En producción no se activa un proveedor sin prueba de conformidad.** El trigger
--      mira que exista una prueba aprobada del MISMO prestador (`psc_code`) y que el
--      endpoint sea https. Reintentar contra producción un sello sintético no es una opción,
--      así que la conformidad se hace contra el entorno de pruebas del prestador (otra fila,
--      con el mismo `psc_code`).
--
-- Y una tercera cosa que se arregla aquí y es la que rompe la evidencia si se olvida: el
-- sello guarda **su** cadena (`provider_code`, `ca_chain_pem`, `ca_chain_sha256`). Si mañana
-- el cliente contrata a otro PSC, los sellos viejos se siguen verificando con la cadena con
-- la que se emitieron, sin depender de la configuración actual.

CREATE TABLE sealing_provider (
    uid                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    code                 text NOT NULL,
    psc_code             text NOT NULL,
    name                 text NOT NULL,
    legal_name           text NOT NULL,
    dof_accredited_on    date,
    environment          text NOT NULL,
    endpoint             text NOT NULL,
    policy_oid           text,
    ca_chain_pem         text,
    ca_chain_sha256      bytea,
    auth_kind            text NOT NULL DEFAULT 'none',
    auth_secret_ref      text,
    timeout_seconds      integer NOT NULL DEFAULT 10,
    active               boolean NOT NULL DEFAULT false,
    conformance_tested_at timestamptz,
    conformance_ok       boolean,
    conformance_detail   text,
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),

    CONSTRAINT sealing_provider_code_shape
        CHECK (code ~ '^[a-z0-9][a-z0-9-]{1,63}$'),
    CONSTRAINT sealing_provider_psc_code_shape
        CHECK (psc_code ~ '^[a-z0-9][a-z0-9-]{1,63}$'),
    CONSTRAINT sealing_provider_name_present
        CHECK (length(btrim(name)) > 0),
    CONSTRAINT sealing_provider_legal_name_present
        CHECK (length(btrim(legal_name)) > 0),
    CONSTRAINT sealing_provider_environment_valid
        CHECK (environment IN ('test', 'production')),
    -- El endpoint es una URL por la que se manda una huella: nunca un fichero ni una ruta.
    CONSTRAINT sealing_provider_endpoint_is_url
        CHECK (endpoint ~ '^https?://[^[:space:]]+$'),
    CONSTRAINT sealing_provider_policy_oid_shape
        CHECK (policy_oid IS NULL OR policy_oid ~ '^[0-9]+(\.[0-9]+)+$'),
    CONSTRAINT sealing_provider_auth_kind_valid
        CHECK (auth_kind IN ('none', 'basic', 'mtls', 'ip_allowlist')),
    -- O se autentica sin credencial ninguna, o se referencia un secreto. Nunca «las dos» ni
    -- «ninguna de las dos».
    CONSTRAINT sealing_provider_auth_secret_paired
        CHECK ((auth_kind = 'none') = (auth_secret_ref IS NULL)),
    -- Un secreto se referencia por NOMBRE (variable de entorno en mayúsculas). Un valor
    -- (`usuario:clave`, un token, una ruta) no encaja, y eso es la mitad del candado; la otra
    -- mitad es que el código nunca escribe en esta columna lo que lee del entorno.
    CONSTRAINT sealing_provider_auth_secret_is_a_name
        CHECK (auth_secret_ref IS NULL OR auth_secret_ref ~ '^[A-Z][A-Z0-9_]{2,63}$'),
    CONSTRAINT sealing_provider_ca_chain_paired
        CHECK ((ca_chain_pem IS NULL) = (ca_chain_sha256 IS NULL)),
    CONSTRAINT sealing_provider_ca_chain_sha_len
        CHECK (ca_chain_sha256 IS NULL OR octet_length(ca_chain_sha256) = 32),
    CONSTRAINT sealing_provider_conformance_paired
        CHECK ((conformance_ok IS NULL) = (conformance_tested_at IS NULL)),
    CONSTRAINT sealing_provider_timeout_range
        CHECK (timeout_seconds BETWEEN 1 AND 120),
    CONSTRAINT sealing_provider_code_unique
        UNIQUE (code),
    CONSTRAINT sealing_provider_code_per_environment
        UNIQUE (psc_code, environment)
);

COMMENT ON TABLE sealing_provider IS 'Registro de proveedores de sellado (PSC acreditados y TSA de pruebas). Es configuración, no evidencia: aquí no vive ningún token.';
COMMENT ON COLUMN sealing_provider.code IS 'Identificador de ESTA fila (endpoint concreto): seguridata, seguridata-test, fixture-alpha…';
COMMENT ON COLUMN sealing_provider.psc_code IS 'Identidad del prestador, compartida por su entorno de pruebas y el de producción. Es lo que enlaza la conformidad con la activación.';
COMMENT ON COLUMN sealing_provider.dof_accredited_on IS 'Fecha de acreditación publicada en el DOF (directorio de la Secretaría de Economía). Nula en una TSA de pruebas: no es un PSC y no se le inventa fecha.';
COMMENT ON COLUMN sealing_provider.environment IS 'test (entorno de pruebas: sella registros sintéticos) | production (sella marcas reales).';
COMMENT ON COLUMN sealing_provider.endpoint IS 'URL del servicio RFC 3161 (POST application/timestamp-query).';
COMMENT ON COLUMN sealing_provider.policy_oid IS 'Política (reqPolicy) que se pide al proveedor. Si está, el token tiene que traerla.';
COMMENT ON COLUMN sealing_provider.ca_chain_pem IS 'Cadena de certificados (raíz e intermedias) en PEM con la que se verifica la firma del token. Se copia a cada sello emitido.';
COMMENT ON COLUMN sealing_provider.auth_kind IS 'none | basic | mtls | ip_allowlist. ip_allowlist no manda nada: es un control del prestador y se registra para que conste.';
COMMENT ON COLUMN sealing_provider.auth_secret_ref IS 'NOMBRE del secreto (variable de entorno), nunca su valor.';
COMMENT ON COLUMN sealing_provider.conformance_ok IS 'Resultado de la última prueba de conformidad: true aprobada, false fallada, NULL sin probar.';

-- Sólo un proveedor activo por instancia: la selección es una lista, no texto libre.
CREATE UNIQUE INDEX sealing_provider_one_active ON sealing_provider (active) WHERE active;

-- Lo que consulta el worker en cada pasada, y lo que mira /salud.
CREATE INDEX sealing_provider_by_psc ON sealing_provider (psc_code);

-- --------------------------------------------------- la puerta de producción
CREATE FUNCTION openclockin_sealing_provider_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.active AND NEW.environment = 'production' THEN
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

COMMENT ON FUNCTION openclockin_sealing_provider_guard() IS 'Candado de la activación: producción exige https y una prueba de conformidad aprobada del mismo psc_code. También protege al dueño de la tabla.';

CREATE TRIGGER sealing_provider_guard_trg
    BEFORE INSERT OR UPDATE ON sealing_provider
    FOR EACH ROW EXECUTE FUNCTION openclockin_sealing_provider_guard();

-- ------------------------------------------- la cadena viaja con el sello
-- Tres columnas nulas a propósito: los sellos emitidos antes de esta migración no tienen
-- proveedor declarado, y `bin/verify-chain` los sigue verificando con la CA que le den. Un
-- sello nuevo siempre las lleva.
ALTER TABLE seal
    ADD COLUMN provider_code    text,
    ADD COLUMN ca_chain_pem     text,
    ADD COLUMN ca_chain_sha256  bytea;

ALTER TABLE seal
    ADD CONSTRAINT seal_provider_code_shape
        CHECK (provider_code IS NULL OR provider_code ~ '^[a-z0-9][a-z0-9-]{1,63}$'),
    ADD CONSTRAINT seal_ca_chain_paired
        CHECK ((ca_chain_pem IS NULL) = (ca_chain_sha256 IS NULL)),
    ADD CONSTRAINT seal_ca_chain_sha_len
        CHECK (ca_chain_sha256 IS NULL OR octet_length(ca_chain_sha256) = 32),
    -- Una cadena sin proveedor no dice de quién es; se guardan juntos o no se guardan.
    ADD CONSTRAINT seal_ca_chain_has_provider
        CHECK (ca_chain_pem IS NULL OR provider_code IS NOT NULL);

COMMENT ON COLUMN seal.provider_code IS 'Proveedor que emitió ESTA constancia, copiado de sealing_provider.code en el momento de sellar. Sin clave foránea a propósito: la evidencia no puede depender de que la fila del proveedor siga existiendo o siga siendo la misma.';
COMMENT ON COLUMN seal.ca_chain_pem IS 'Cadena CA con la que se verificó el token al sellarlo. Es lo que permite verificar este sello años después de cambiar de PSC.';
COMMENT ON COLUMN seal.ca_chain_sha256 IS 'SHA-256 de ca_chain_pem, para detectar que nadie la cambió.';
