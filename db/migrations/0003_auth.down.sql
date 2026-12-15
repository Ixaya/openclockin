-- Reversión de 0003_auth. El orden importa: session referencia account, y account
-- referencia worker (0001), así que sólo se sueltan las que creó esta migración.

DROP TABLE session;
DROP TABLE account;
ALTER TABLE site DROP COLUMN active;
