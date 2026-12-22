-- 0009_alternativo (reversión). La bandeja no es evidencia ya emitida: se puede deshacer
-- mientras no haya marcas incorporadas. Si las hay, el DROP fallará por la referencia de
-- `punch_uid` a `punch`; es deliberado: primero se decide qué se hace con el libro, que es
-- append-only y no se toca desde una migración.

DROP TRIGGER IF EXISTS alternative_event_no_delete ON alternative_event;
DROP TRIGGER IF EXISTS alternative_event_guard ON alternative_event;
DROP TRIGGER IF EXISTS alternative_event_before_insert ON alternative_event;

DROP FUNCTION IF EXISTS openclockin_alternative_event_guard();
DROP FUNCTION IF EXISTS openclockin_alternative_event_before_insert();

DROP TABLE IF EXISTS alternative_event;
