-- 0009_alternativo (down) — se retira el registro alternativo.
--
-- Se borra la anotación y el trigger, y `punch.origin` vuelve a admitir sólo web/terminal/api.
-- Si en la base ya hay marcas alternativas, el `ADD CONSTRAINT` final fallará: es lo correcto,
-- porque esas marcas no se pueden reinterpretar como si nunca hubieran sido alternativas.
-- Para bajarla de verdad en una instalación con datos, primero hay que decidir qué se hace con
-- esas marcas (exportarlas y limpiar), y eso no lo puede decidir una migración.

DROP TRIGGER IF EXISTS punch_alternativo_verify_marca ON punch_alternativo;
DROP FUNCTION IF EXISTS openclockin_alternativo_before_insert();
DROP TRIGGER IF EXISTS punch_alternativo_no_truncate ON punch_alternativo;
DROP TRIGGER IF EXISTS punch_alternativo_append_only ON punch_alternativo;
DROP TABLE IF EXISTS punch_alternativo;

ALTER TABLE punch DROP CONSTRAINT punch_origin_valid;
ALTER TABLE punch ADD CONSTRAINT punch_origin_valid
    CHECK (origin IN ('web', 'terminal', 'api'));

COMMENT ON COLUMN punch.origin IS 'Origen de la marca: web, terminal fija o API.';
