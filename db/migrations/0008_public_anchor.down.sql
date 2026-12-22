-- 0008_public_anchor — vuelta atrás.
--
-- Se lleva la tabla `anchor` y el nivel del sello, y devuelve el registro de proveedores a
-- «sólo PSC» con un único activo por instancia. Lo que **no** se puede devolver es lo ya
-- publicado: un anclaje en una cadena pública no se despublica, y por eso revertir esta
-- migración después de haber anclado marcas deja las marcas sin su prueba en la base (la
-- prueba sigue existiendo fuera, en el calendario, y en el recibo que se haya descargado).

DROP TRIGGER IF EXISTS anchor_verify_proof ON anchor;
DROP FUNCTION IF EXISTS openclockin_anchor_before_insert();
DROP TABLE IF EXISTS anchor;

ALTER TABLE seal
    DROP CONSTRAINT IF EXISTS seal_level_is_not_an_anchor,
    DROP CONSTRAINT IF EXISTS seal_level_valid,
    DROP COLUMN IF EXISTS level;

DROP INDEX IF EXISTS sealing_provider_one_active_per_kind;
CREATE UNIQUE INDEX sealing_provider_one_active ON sealing_provider (active) WHERE active;

CREATE OR REPLACE FUNCTION openclockin_sealing_provider_guard() RETURNS trigger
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

-- Con la forma de la 0007 no hay anclajes posibles: quitarlos antes de cerrar el registro.
DELETE FROM sealing_provider WHERE kind <> 'rfc3161';

ALTER TABLE sealing_provider
    DROP CONSTRAINT IF EXISTS sealing_provider_psc_identity,
    DROP CONSTRAINT IF EXISTS sealing_provider_kind_valid,
    DROP COLUMN IF EXISTS kind;

DELETE FROM sealing_provider WHERE psc_code IS NULL OR legal_name IS NULL;

ALTER TABLE sealing_provider
    ALTER COLUMN psc_code SET NOT NULL,
    ALTER COLUMN legal_name SET NOT NULL;
