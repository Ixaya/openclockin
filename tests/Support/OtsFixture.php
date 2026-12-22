<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use OpenClockIn\Anchor\OtsProof;

/**
 * Vectores de prueba de anclaje, fabricados a mano.
 *
 * Hay dos clases de vector aquí y conviene no confundirlas:
 *
 *  · **uno real**, copiado de una prueba que devolvió un calendario público (el `.ots` de una
 *    huella de demostración). Prueba que el lector entiende el formato de verdad, no el que yo
 *    creo que es.
 *  · **fabricados**, para llegar a los casos que un calendario tarda horas en producir: una
 *    atestación de bloque y su cabecera. La cabecera se construye con la raíz de merkle que la
 *    prueba compromete y con un objetivo de dificultad trivial (`bits` 0x207fffff), así que su
 *    prueba de trabajo se cumple de forma determinista sin minar nada.
 */
final class OtsFixture
{
    /** Un `.ots` real: huella 51a52201…, calendario alice, pendiente de bloque (342 bytes). */
    public const REAL_PROOF_BASE64 = 'AE9wZW5UaW1lc3RhbXBzAABQcm9vZgC/ieLohOiSlAEIUaUiAfvhx7Gc2yg/HkIBNLuF5bn9AVyFwNkCHxrLm+LwCJbP3blEdgONCPAgbSa9h1wpsKmwCLRLFsCFGolr9iMaN/ej8UGhcwL1LdEI8SDh2fON+l9TRzzRsZ0C1npfNcUy3a0Q8CSXb97tUPo/bgjwEF5QsuMQ7R2FVHJ00UA2Iz8I8SCoMOQaIbQw712Umm6k1sKwlgRPDA1D/0E0mRW7tOHtDAjwIDenFCakiY0sEiEqgwrd/KgqSLTrJxWG+6XdWdI5Y08xCPAgcy/M5pedr5IzkGtSDaHt9xbOLYzRK8cLMyyurozSZqMI8QRrKoZg8Ah2Um+XK/2S3wCD3+MNLvkMji4taHR0cHM6Ly9hbGljZS5idGMuY2FsZW5kYXIub3BlbnRpbWVzdGFtcHMub3Jn';

    public const REAL_DIGEST = '51a52201fbe1c7b19cdb283f1e420134bb85e5b9fd015c85c0d9021f1acb9be2';

    public static function realProof(): OtsProof
    {
        return OtsProof::parse((string) base64_decode(self::REAL_PROOF_BASE64, true));
    }

    /**
     * Construye una prueba con una atestación de Bitcoin y la cabecera del bloque que la respalda.
     *
     * El camino es digest → `append` 32 bytes → `sha256`, y la raíz de merkle de la cabecera es
     * exactamente el resultado de ese camino (al revés, como la guarda el bloque).
     *
     * @return array{proof: string, header: string, height: int, digest: string}
     */
    public static function confirmed(string $digestRaw, int $height = 870_000): array
    {
        $suffix = str_repeat("\x11", 32);
        $commitment = hash('sha256', $digestRaw . $suffix, true);

        $header = self::headerFor($commitment);

        $node = "\xf0" . self::varbytes($suffix)          // append
            . "\x08"                                          // sha256
            . "\x00" . OtsProof::ATTESTATION_BITCOIN . self::varbytes(self::varuint($height));

        $proof = OtsProof::MAGIC . chr(OtsProof::VERSION) . OtsProof::HASH_OP_SHA256 . $digestRaw . $node;

        return ['proof' => $proof, 'header' => bin2hex($header), 'height' => $height, 'digest' => bin2hex($digestRaw)];
    }

    /** La cabecera de un bloque que compromete `$commitment` y cumple una dificultad trivial. */
    public static function headerFor(string $commitment, int $time = 1_766_000_000): string
    {
        return pack('V', 0x20000000)
            . str_repeat("\x00", 32)                 // bloque anterior
            . $commitment                            // raíz de merkle, en orden interno
            . pack('V', $time)
            . pack('V', 0x2100ffff)                  // objetivo enorme: cualquier hash sirve
            . pack('V', 0);
    }

    public static function varuint(int $value): string
    {
        $out = '';
        do {
            $byte = $value & 0x7f;
            $value >>= 7;
            $out .= chr($value > 0 ? $byte | 0x80 : $byte);
        } while ($value > 0);

        return $out;
    }

    public static function varbytes(string $bytes): string
    {
        return self::varuint(strlen($bytes)) . $bytes;
    }
}
