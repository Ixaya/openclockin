-- Reversión de 0007_sealing_provider.
--
-- Se deshace en el orden inverso al que se construyó: primero el candado (si no, un UPDATE
-- sobre la tabla que se va a borrar puede dispararse), luego la tabla del registro, y al
-- final las tres columnas del sello.
--
-- Los sellos ya emitidos **no** pierden su token ni su cadena en la base: se pierden las
-- columnas donde la cadena quedó copiada, que es justo lo que esta migración añadía. Es una
-- vuelta atrás de verdad (el esquema queda como estaba), y por eso se dice: revertirla
-- después de haber sellado con dos proveedores deja los sellos verificándose con la CA
-- global otra vez.

DROP TRIGGER IF EXISTS sealing_provider_guard_trg ON sealing_provider;
DROP FUNCTION IF EXISTS openclockin_sealing_provider_guard();
DROP TABLE IF EXISTS sealing_provider;

ALTER TABLE seal
    DROP CONSTRAINT IF EXISTS seal_ca_chain_has_provider,
    DROP CONSTRAINT IF EXISTS seal_ca_chain_sha_len,
    DROP CONSTRAINT IF EXISTS seal_ca_chain_paired,
    DROP CONSTRAINT IF EXISTS seal_provider_code_shape;

ALTER TABLE seal
    DROP COLUMN IF EXISTS ca_chain_sha256,
    DROP COLUMN IF EXISTS ca_chain_pem,
    DROP COLUMN IF EXISTS provider_code;
