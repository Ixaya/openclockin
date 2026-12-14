-- 0001_ledger — modelo de datos del registro de fichaje.
--
-- Regla que manda: una corrección no borra ni edita una marca, crea otra marca.
-- Por eso `punch` no tiene ninguna columna "estado" ni "corregida": eso se deriva
-- en la vista `punch_status` a partir de `punch_correction`. Si la marca original
-- tuviera que cambiar para "marcarse como corregida", la evidencia no valdría nada.
--
-- Consecuencias de diseño que se ven en este esquema:
--   * Ninguna PK es autoincremental en `punch`: el uid lo genera la aplicación,
--     porque es parte del documento canónico que se hashea (ver docs/EVIDENCE.md).
--   * Cada fila guarda DOS cosas: el documento canónico exacto (`canonical`, texto)
--     y su huella (`record_hash`, bytea). La migración 0002 impone en la base que
--     record_hash = sha256(canonical), para que el hash no dependa de la aplicación.
--   * Los códigos de trabajador y centro de trabajo (no los uuid de la base) son lo
--     que entra en el hash: así el mismo registro hashea igual en dos bases distintas.

CREATE TABLE worker (
    uid         uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    code        text NOT NULL UNIQUE,
    full_name   text NOT NULL,
    active      boolean NOT NULL DEFAULT true,
    created_at  timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT worker_code_format CHECK (code ~ '^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$'),
    CONSTRAINT worker_full_name_present CHECK (length(btrim(full_name)) > 0)
);

COMMENT ON TABLE worker IS 'Persona que ficha. `code` es el identificador estable que entra en el hash.';

CREATE TABLE site (
    uid         uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    code        text NOT NULL UNIQUE,
    name        text NOT NULL,
    timezone    text NOT NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT site_code_format CHECK (code ~ '^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$'),
    CONSTRAINT site_timezone_format CHECK (timezone ~ '^[A-Za-z][A-Za-z0-9_+-]*(/[A-Za-z0-9_+-]+)*$')
);

COMMENT ON TABLE site IS 'Centro de trabajo. La zona horaria es informativa: todo instante se guarda en UTC.';

CREATE TABLE shift (
    uid         uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    worker_id   uuid NOT NULL REFERENCES worker (uid),
    site_id     uuid NOT NULL REFERENCES site (uid),
    work_date   date NOT NULL,
    opened_at   timestamptz NOT NULL,
    closed_at   timestamptz,
    created_at  timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT shift_closes_after_open CHECK (closed_at IS NULL OR closed_at >= opened_at)
);

COMMENT ON TABLE shift IS 'Jornada: agrupa las marcas de un trabajador en un día de trabajo.';
CREATE INDEX shift_worker_date_idx ON shift (worker_id, work_date);

CREATE TABLE punch (
    uid             uuid PRIMARY KEY,
    worker_id       uuid NOT NULL REFERENCES worker (uid),
    site_id         uuid NOT NULL REFERENCES site (uid),
    shift_id        uuid REFERENCES shift (uid),
    shift_date      date NOT NULL,
    kind            text NOT NULL,
    occurred_at     timestamptz NOT NULL,
    origin          text NOT NULL,
    supersedes_uid  uuid REFERENCES punch (uid),
    canonical       text NOT NULL,
    record_hash     bytea NOT NULL,
    created_at      timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT punch_kind_valid CHECK (kind IN ('in', 'out', 'meal_start', 'meal_end', 'break_start', 'break_end')),
    CONSTRAINT punch_origin_valid CHECK (origin IN ('web', 'terminal', 'api')),
    CONSTRAINT punch_record_hash_len CHECK (octet_length(record_hash) = 32),
    CONSTRAINT punch_canonical_is_json CHECK (canonical::jsonb IS NOT NULL),
    CONSTRAINT punch_supersedes_not_self CHECK (supersedes_uid IS DISTINCT FROM uid)
);

COMMENT ON TABLE punch IS 'Marca de fichaje. Append-only: sólo INSERT (ver migración 0002).';
COMMENT ON COLUMN punch.occurred_at IS 'Instante del servidor, en UTC. La hora del dispositivo nunca decide.';
COMMENT ON COLUMN punch.shift_date IS 'Día de trabajo al que pertenece la marca. Entra en el hash, por eso es columna propia.';
COMMENT ON COLUMN punch.origin IS 'Origen de la marca: web, terminal fija o API.';
COMMENT ON COLUMN punch.canonical IS 'Documento canónico exacto que se hasheó, campos ordenados y sin datos de la base.';
COMMENT ON COLUMN punch.record_hash IS 'SHA-256 del documento canónico. La base verifica que coincida (0002).';
COMMENT ON COLUMN punch.supersedes_uid IS 'Si esta marca corrige a otra, apunta a la corregida. La corregida no se toca.';

CREATE UNIQUE INDEX punch_superseded_once_idx ON punch (supersedes_uid) WHERE supersedes_uid IS NOT NULL;
CREATE INDEX punch_worker_time_idx ON punch (worker_id, occurred_at);

CREATE TABLE punch_correction (
    uid             uuid PRIMARY KEY,
    corrects_uid    uuid NOT NULL REFERENCES punch (uid),
    replaces_uid    uuid NOT NULL REFERENCES punch (uid),
    corrects_hash   bytea NOT NULL,
    author          text NOT NULL,
    reason          text NOT NULL,
    corrected_at    timestamptz NOT NULL,
    canonical       text NOT NULL,
    record_hash     bytea NOT NULL,
    created_at      timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT punch_correction_once UNIQUE (corrects_uid),
    CONSTRAINT punch_correction_replaces_once UNIQUE (replaces_uid),
    CONSTRAINT punch_correction_distinct CHECK (corrects_uid <> replaces_uid),
    CONSTRAINT punch_correction_author_format CHECK (author ~ '^[A-Za-z0-9][A-Za-z0-9._@+-]{0,127}$'),
    CONSTRAINT punch_correction_reason_length CHECK (length(btrim(reason)) BETWEEN 3 AND 1000),
    CONSTRAINT punch_correction_hash_len CHECK (octet_length(record_hash) = 32),
    CONSTRAINT punch_correction_corrects_hash_len CHECK (octet_length(corrects_hash) = 32),
    CONSTRAINT punch_correction_canonical_is_json CHECK (canonical::jsonb IS NOT NULL)
);

COMMENT ON TABLE punch_correction IS 'Corrección editorial: quién, por qué y a qué marca. Append-only y una sola por marca (cadena lineal).';
COMMENT ON COLUMN punch_correction.corrects_hash IS 'Hash de la marca corregida en el momento de corregir: enlaza y compromete el eslabón anterior.';
COMMENT ON COLUMN punch_correction.replaces_uid IS 'La marca nueva que sustituye a la corregida (la corrección se materializa como otra marca).';

CREATE TABLE seal (
    uid             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    punch_uid       uuid NOT NULL REFERENCES punch (uid),
    message_imprint bytea NOT NULL,
    hash_algorithm  text NOT NULL DEFAULT 'sha256',
    policy_oid      text NOT NULL,
    serial_number   text NOT NULL,
    gen_time        timestamptz NOT NULL,
    tsa_subject     text,
    token           bytea NOT NULL,
    token_sha256    bytea NOT NULL,
    sealed_at       timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT seal_one_per_punch UNIQUE (punch_uid),
    CONSTRAINT seal_imprint_len CHECK (octet_length(message_imprint) = 32),
    CONSTRAINT seal_token_sha_len CHECK (octet_length(token_sha256) = 32),
    CONSTRAINT seal_token_present CHECK (octet_length(token) > 0),
    CONSTRAINT seal_hash_algorithm_known CHECK (hash_algorithm IN ('sha256'))
);

COMMENT ON TABLE seal IS 'Constancia de tiempo por marca (RFC 3161, NOM-151 A.4.1). El token se guarda tal cual llegó, sin reescribirlo.';
COMMENT ON COLUMN seal.message_imprint IS 'Huella que el PSC selló. Debe ser igual a punch.record_hash (lo verifica la migración 0002).';
COMMENT ON COLUMN seal.serial_number IS 'serialNumber del TSTInfo como texto: puede exceder el rango de un bigint.';
COMMENT ON COLUMN seal.gen_time IS 'genTime del TSTInfo: desde cuándo existe la marca (A.5.2).';

CREATE TABLE seal_refresh (
    uid             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    seal_uid        uuid NOT NULL REFERENCES seal (uid),
    message_imprint bytea NOT NULL,
    policy_oid      text NOT NULL,
    serial_number   text NOT NULL,
    gen_time        timestamptz NOT NULL,
    token           bytea NOT NULL,
    token_sha256    bytea NOT NULL,
    refreshed_at    timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT seal_refresh_imprint_len CHECK (octet_length(message_imprint) = 32),
    CONSTRAINT seal_refresh_token_sha_len CHECK (octet_length(token_sha256) = 32),
    CONSTRAINT seal_refresh_token_present CHECK (octet_length(token) > 0)
);

COMMENT ON TABLE seal_refresh IS 'Refrendo de una constancia ya emitida (NOM-151 A.4.2.f): se sella de nuevo para extender la conservación.';
COMMENT ON COLUMN seal_refresh.message_imprint IS 'Huella refrendada: SHA-256 del token de la constancia anterior.';

CREATE TABLE evidence_bundle (
    uid             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    punch_uid       uuid NOT NULL REFERENCES punch (uid),
    format_version  text NOT NULL,
    canonical       text NOT NULL,
    bundle_sha256   bytea NOT NULL,
    generated_at    timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT evidence_bundle_sha_len CHECK (octet_length(bundle_sha256) = 32),
    CONSTRAINT evidence_bundle_canonical_is_json CHECK (canonical::jsonb IS NOT NULL),
    CONSTRAINT evidence_bundle_format_version_present CHECK (length(btrim(format_version)) > 0)
);

COMMENT ON TABLE evidence_bundle IS 'Paquete de evidencia generado para descarga/verificación offline. Cada emisión queda registrada e inmutable.';

CREATE INDEX seal_punch_idx ON seal (punch_uid);
CREATE INDEX seal_refresh_seal_idx ON seal_refresh (seal_uid);
CREATE INDEX evidence_bundle_punch_idx ON evidence_bundle (punch_uid);

-- Estado derivado: aquí es donde una marca "queda marcada como corregida",
-- sin tocar la fila original.
CREATE VIEW punch_status AS
SELECT
    p.uid,
    p.worker_id,
    p.site_id,
    p.shift_id,
    p.kind,
    p.occurred_at,
    p.origin,
    p.supersedes_uid,
    p.record_hash,
    p.created_at,
    c.uid            AS correction_uid,
    c.replaces_uid   AS superseded_by_uid,
    (c.uid IS NOT NULL) AS is_corrected,
    (s.uid IS NOT NULL) AS is_sealed
FROM punch p
LEFT JOIN punch_correction c ON c.corrects_uid = p.uid
LEFT JOIN seal s ON s.punch_uid = p.uid;

COMMENT ON VIEW punch_status IS 'Vista de lectura: si una marca fue corregida y por cuál. Derivado, nunca almacenado.';
