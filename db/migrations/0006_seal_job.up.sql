-- 0006_seal_job — cola de sellado: una fila por marca que aún no tiene constancia.
--
-- Por qué una tabla y no «buscar las marcas que no están en seal»: entre que la marca
-- entra y el PSC contesta hay un viaje de red que puede fallar veinte veces, y cada
-- intento hay que contarlo, con su error y su próxima fecha. Eso no cabe en `punch`
-- (append-only, y el documento canónico está cerrado) ni en `seal` (que sólo existe
-- cuando el PSC ya concedió el token).
--
-- La fila se crea en la MISMA transacción que la marca (`Ledger::appendPunch`). Si se
-- creara después, un fallo entre las dos dejaría una marca sin constancia y sin nadie
-- que se acordara de sellarla: la evidencia quedaría incompleta para siempre.
--
-- Esta tabla NO es evidencia y a diferencia de `punch`/`seal` sí se actualiza
-- (estado, intentos, último error). No lleva los triggers de la 0002 a propósito; su
-- inmutable es el `seal` que apunta a la marca, no esta cola. Se puede vaciar de
-- trabajos ya sellados sin tocar una sola marca.
--
-- Estados:
--   pending  recién creado, o reclamado por un worker cuyo turno caducó.
--   sent     reclamado y en vuelo; `next_attempt_at` hace de alquiler, así que si el
--            proceso muere la fila vuelve a estar disponible en vez de quedarse colgada.
--   failed   el último intento falló; se reintenta cuando toque (`next_attempt_at`).
--   sealed   ya hay constancia en `seal`; no se vuelve a tocar.
--
-- `permanent` separa lo que se arregla solo de lo que necesita a una persona: un
-- rechazo del PSC por política o algoritmo no cambia porque se reintente; una caída de
-- red sí.

CREATE TABLE seal_job (
    uid             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    punch_uid       uuid NOT NULL REFERENCES punch (uid),
    state           text NOT NULL DEFAULT 'pending',
    attempts        integer NOT NULL DEFAULT 0,
    permanent       boolean NOT NULL DEFAULT false,
    next_attempt_at timestamptz NOT NULL DEFAULT now(),
    last_error      text,
    last_attempt_at timestamptz,
    sealed_at       timestamptz,
    created_at      timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT seal_job_one_per_punch UNIQUE (punch_uid),
    CONSTRAINT seal_job_state_valid CHECK (state IN ('pending', 'sent', 'sealed', 'failed')),
    CONSTRAINT seal_job_attempts_not_negative CHECK (attempts >= 0),
    CONSTRAINT seal_job_error_length CHECK (last_error IS NULL OR length(last_error) <= 1000),
    CONSTRAINT seal_job_sealed_has_instant CHECK ((state = 'sealed') = (sealed_at IS NOT NULL)),
    CONSTRAINT seal_job_permanent_is_a_failure CHECK (NOT permanent OR state = 'failed')
);

COMMENT ON TABLE seal_job IS 'Cola de sellado: qué marca falta por sellar, cuántos intentos lleva y cuándo toca el siguiente. No es evidencia.';
COMMENT ON COLUMN seal_job.state IS 'pending | sent (reclamado, en vuelo) | failed | sealed.';
COMMENT ON COLUMN seal_job.attempts IS 'Intentos consumidos. Se incrementa al reclamar, no al fallar: un proceso que muere a mitad también cuenta.';
COMMENT ON COLUMN seal_job.next_attempt_at IS 'Cuándo toca el siguiente intento; mientras el trabajo está en `sent` hace de alquiler del worker.';
COMMENT ON COLUMN seal_job.permanent IS 'El fallo no se arregla reintentando (rechazo por política, algoritmo o huella): necesita intervención humana.';
COMMENT ON COLUMN seal_job.last_error IS 'Por qué falló el último intento, en una línea, para `bin/seal-worker --status`.';

-- Lo que consulta el consumidor en cada pasada: lo que toca y no está sellado.
CREATE INDEX seal_job_due_idx ON seal_job (next_attempt_at) WHERE state <> 'sealed';
