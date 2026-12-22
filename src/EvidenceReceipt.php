<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;
use JsonException;

/**
 * Un recibo descargado: el paquete de evidencia de una marca (`openclockin/evidence/v1`)
 * en texto JSON, tal como lo emitió el libro.
 *
 * Esta clase sólo **lee** el paquete y decide el veredicto; las comprobaciones las hace
 * `ChainVerifier::verifyDocument()`, que es el mismo código que verifica la base. Aquí vive
 * lo que hace falta para que el papel no mienta por omisión: el formato lleva los dos
 * instantes —`occurred_at` y `gen_time`— y la frase que dice qué acredita cada uno.
 *
 * El veredicto tiene cuatro valores posibles y ninguno es «bueno» por defecto:
 *   - `verificado`: todas las comprobaciones pasan y el token lo acepta openssl con la CA;
 *   - `marca sin constancia`: el paquete es coherente pero no hay sello que lo comprometa
 *     (la marca se registró y el PSC todavía no emitió nada);
 *   - `sin verificar`: falta openssl o la CA del PSC, así que no se puede afirmar nada del
 *     token. Nunca se degrada a «verificado»;
 *   - `falla`: algo no cuadra (un byte cambiado, un hash que no sale, un refrendo que sella
 *     otra cosa).
 */
final class EvidenceReceipt
{
    public const FORMAT = 'openclockin/evidence/v1';

    public const VERIFIED = 'verificado';
    public const WITHOUT_WITNESS = 'marca sin constancia';
    public const UNVERIFIED = 'sin verificar';
    public const FAILED = 'falla';

    /**
     * Qué acredita cada instante del recibo. Se escribe en el paquete (clave `attests`) y se
     * imprime en la verificación: el sello prueba existencia **desde** `gen_time`, no que la
     * persona estuviera ahí a la hora marcada (V1-INSTALABLE.md §6.1).
     *
     * @var array{gen_time: string, occurred_at: string}
     */
    public const ATTESTED = [
        'gen_time' => 'instante en que el PSC emitió la constancia: el sello prueba que este documento existía con este contenido desde entonces, no que la persona estuviera ahí a la hora marcada',
        'occurred_at' => 'instante que el servidor asignó a la marca; lo que lo protege es el registro del libro append-only, no el sello',
    ];

    /** @param array<string, mixed> $document */
    private function __construct(private readonly array $document)
    {
    }

    /**
     * @throws InvalidArgumentException si el texto no es un paquete de esta versión
     */
    public static function fromJson(string $json): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('el paquete no es JSON: ' . $e->getMessage(), 0, $e);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('el paquete no es un objeto JSON');
        }

        $format = $decoded['canon'] ?? null;
        if (! is_string($format) || $format === '') {
            throw new InvalidArgumentException('el paquete no declara su formato (clave "canon")');
        }
        if ($format !== self::FORMAT) {
            throw new InvalidArgumentException(sprintf(
                'formato no soportado: «%s» (esta versión verifica «%s»)',
                $format,
                self::FORMAT,
            ));
        }

        $record = $decoded['record'] ?? null;
        if (! is_array($record)) {
            throw new InvalidArgumentException('el paquete no trae el bloque "record"');
        }
        foreach (['canonical', 'sha256', 'punch_uid'] as $key) {
            if (! is_string($record[$key] ?? null) || $record[$key] === '') {
                throw new InvalidArgumentException(sprintf('el bloque "record" no trae "%s"', $key));
            }
        }

        $seal = $decoded['seal'] ?? null;
        if ($seal !== null && ! is_array($seal)) {
            throw new InvalidArgumentException('"seal" tiene que ser un objeto o null');
        }
        foreach (['seal_refreshes', 'corrections', 'anchors'] as $key) {
            if (isset($decoded[$key]) && ! is_array($decoded[$key])) {
                throw new InvalidArgumentException(sprintf('"%s" tiene que ser una lista', $key));
            }
        }

        return new self($decoded);
    }

    /**
     * @throws InvalidArgumentException si el fichero no se puede leer o no es un paquete
     */
    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException('no existe el fichero ' . $path);
        }

        $json = file_get_contents($path);
        if ($json === false) {
            throw new InvalidArgumentException('no se pudo leer ' . $path);
        }

        return self::fromJson($json);
    }

    /** @return array<string, mixed> */
    public function document(): array
    {
        return $this->document;
    }

    public function format(): string
    {
        return self::FORMAT;
    }

    /** @return array<string, string> */
    public function attests(): array
    {
        $attests = $this->document['attests'] ?? null;

        return is_array($attests) ? array_map(static fn (mixed $text): string => is_string($text) ? $text : '', $attests) : self::ATTESTED;
    }

    /**
     * El veredicto, a partir del informe de `ChainVerifier::verifyDocument()`.
     *
     * El orden importa: un fallo manda sobre todo lo demás; sin sello no se puede decir
     * «verificado» aunque el documento cuadre; y si openssl no pudo mirar el token, el
     * resultado es «sin verificar», nunca «verificado».
     *
     * @param array<string, mixed> $report
     */
    public static function verdictOf(array $report): string
    {
        foreach (self::listOf($report, 'checks') as $check) {
            if (($check['ok'] ?? false) !== true) {
                return self::FAILED;
            }
        }

        if (($report['seal'] ?? null) === null && self::listOf($report, 'anchors') === []) {
            return self::WITHOUT_WITNESS;
        }

        return self::externalVerificationSkipped($report) ? self::UNVERIFIED : self::VERIFIED;
    }

    /** Código de salida del comando: 0 verifica, 1 no cuadra, 2 no se puede afirmar. */
    public static function exitCodeOf(string $verdict): int
    {
        return match ($verdict) {
            self::VERIFIED, self::WITHOUT_WITNESS => 0,
            self::UNVERIFIED => 2,
            default => 1,
        };
    }

    /** @param array<string, mixed> $report */
    private static function externalVerificationSkipped(array $report): bool
    {
        $seal = $report['seal'] ?? null;
        if (is_array($seal) && ($seal['openssl'] ?? null) === 'skipped') {
            return true;
        }

        foreach (self::listOf($report, 'seal_refreshes') as $refresh) {
            if (($refresh['openssl'] ?? null) === 'skipped') {
                return true;
            }
        }

        // Un anclaje cuya prueba no se puede comprobar (falta la cabecera del bloque) deja el
        // recibo en «sin verificar»: no se degrada a «verificado».
        foreach (self::listOf($report, 'anchors') as $anchor) {
            if (($anchor['state'] ?? null) === 'unverified') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $report
     * @return list<array<string, mixed>>
     */
    private static function listOf(array $report, string $key): array
    {
        $value = $report[$key] ?? null;
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $entry): bool => is_array($entry)));
    }
}
