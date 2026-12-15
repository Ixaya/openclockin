-- 0003_auth — quién entra y qué puede hacer: credenciales, roles, sesión y bloqueo.
--
-- Tres decisiones de producto que se ven en este esquema:
--   * Tres roles fijos: worker | supervisor | admin. El rol vive en la base porque el
--     permiso no puede depender de lo que diga el formulario.
--   * Nunca se guarda una contraseña ni un PIN: sólo su hash (password_hash de PHP). Si
--     alguien lee la tabla, no obtiene credenciales.
--   * El contador de intentos y la caducidad del bloqueo se escriben con now() de
--     PostgreSQL, igual que la hora de una marca: la hora del proceso web no decide.
--
-- Estas tablas NO son evidencia: se actualizan (contador, active, último acceso) y se
-- borran (sesiones caducadas o revocadas). Por eso no llevan los triggers de la 0002.

ALTER TABLE site ADD COLUMN active boolean NOT NULL DEFAULT true;
COMMENT ON COLUMN site.active IS 'Centro activo. Desactivarlo no borra sus marcas ni cambia los hashes ya emitidos.';

CREATE TABLE account (
    uid             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    worker_id       uuid REFERENCES worker (uid),
    code            text NOT NULL UNIQUE,
    role            text NOT NULL,
    password_hash   text NOT NULL,
    pin_hash        text,
    active          boolean NOT NULL DEFAULT true,
    failed_attempts integer NOT NULL DEFAULT 0,
    locked_until    timestamptz,
    last_login_at   timestamptz,
    created_at      timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT account_role_valid CHECK (role IN ('worker', 'supervisor', 'admin')),
    CONSTRAINT account_code_format CHECK (code ~ '^[A-Za-z0-9][A-Za-z0-9._@+-]{0,127}$'),
    CONSTRAINT account_password_hash_present CHECK (length(btrim(password_hash)) > 0),
    CONSTRAINT account_pin_hash_present CHECK (pin_hash IS NULL OR length(btrim(pin_hash)) > 0),
    CONSTRAINT account_failed_attempts_not_negative CHECK (failed_attempts >= 0),
    CONSTRAINT account_worker_required_for_roles CHECK (role = 'admin' OR worker_id IS NOT NULL)
);

COMMENT ON TABLE account IS 'Credenciales y rol. worker_id enlaza con la persona que ficha; NULL para un administrador que no ficha.';
COMMENT ON COLUMN account.code IS 'Identificador de acceso. No es el código del trabajador, aunque por defecto se siembra igual.';
COMMENT ON COLUMN account.password_hash IS 'Salida de password_hash(): nunca la contraseña.';
COMMENT ON COLUMN account.pin_hash IS 'Hash del PIN de 4 dígitos del terminal. NULL si la persona no ficha por terminal.';
COMMENT ON COLUMN account.failed_attempts IS 'Fallos consecutivos de contraseña. Se pone a 0 al entrar.';
COMMENT ON COLUMN account.locked_until IS 'Fin del bloqueo por intentos, escrito con now() + intervalo. NULL = sin bloqueo.';

CREATE TABLE session (
    uid          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    token_hash   bytea NOT NULL,
    account_uid  uuid REFERENCES account (uid),
    csrf_token   text NOT NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    last_seen_at timestamptz NOT NULL DEFAULT now(),
    expires_at   timestamptz NOT NULL,
    CONSTRAINT session_token_hash_len CHECK (octet_length(token_hash) = 32),
    CONSTRAINT session_csrf_present CHECK (length(csrf_token) >= 32)
);

COMMENT ON TABLE session IS 'Sesión web. Guarda el SHA-256 del token de la cookie, nunca el token: de la base no se puede sacar una cookie viva.';
COMMENT ON COLUMN session.token_hash IS 'sha256 del valor que viaja en la cookie. Se compara con hash_equals.';
COMMENT ON COLUMN session.account_uid IS 'NULL mientras la sesión es anónima: el formulario de entrada necesita su CSRF antes de saber quién es.';
COMMENT ON COLUMN session.csrf_token IS 'Token del formulario (_csrf). Se renueva al entrar, junto con el token de sesión.';

CREATE UNIQUE INDEX session_token_hash_idx ON session (token_hash);
CREATE INDEX session_account_idx ON session (account_uid);
CREATE INDEX session_expires_idx ON session (expires_at);

-- Una cuenta por persona: dos logins para el mismo `worker_code` harían que la lista de
-- personas saliera duplicada y que «restablecer la contraseña» eligiera una al azar.
-- Índice parcial y no restricción porque los administradores van con worker_id NULL y
-- puede haber varios.
CREATE UNIQUE INDEX account_worker_idx ON account (worker_id) WHERE worker_id IS NOT NULL;
