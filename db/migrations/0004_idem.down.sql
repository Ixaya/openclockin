-- Reversión de 0004_idem. Sólo se suelta lo que creó esta migración: ni `punch` ni
-- `worker` cambian, porque la clave de idempotencia nunca fue parte de ellos.

DROP TABLE punch_idem;
