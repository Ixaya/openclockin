<?php

declare(strict_types=1);

namespace OpenClockIn\Alternativo;

use InvalidArgumentException;
use OpenClockIn\CanonicalJson;
use OpenClockIn\Instant;

/**
 * El fichero de contingencia: marcas tomadas en un centro sin terminal propio.
 *
 * Es el segundo camino de la fracción VI. El kiosko apunta en su propio almacenamiento; un
 * centro que no tiene kiosko apunta en papel o en una hoja, y alguien la convierte en un
 * fichero firmado que se importa. La importación entra por la **misma** incorporación que el
 * kiosko (`IngestaAlternativa`), así que la idempotencia, la hora original y la anotación son
 * las mismas: un fichero importado dos veces no duplica nada.
 *
 * Dos formatos, un mismo contenido:
 *
 *   JSON  `{"canon":"openclockin/contingencia/v1","canal":"fichero","marcas":[…],"firma":{…}}`
 *   CSV   `# openclockin/contingencia/v1` / `# firma: hmac-sha256=<hex>` / cabecera / filas `;`
 *
 * La firma es HMAC-SHA256 con un secreto que comparten quien emite el fichero y la instancia:
 *  · en JSON cubre el `CanonicalJson` del documento **sin** el campo `firma`;
 *  · en CSV cubre los bytes exactos del bloque de datos (la línea de cabecera y todas las
 *    filas), tal cual, sin reordenar nada.
 *
 * Si la instancia tiene secreto configurado, un fichero sin firma o con firma que no cuadra no
 * entra: es la diferencia entre «un fichero de contingencia» y «un fichero cualquiera».
 */
final class FicheroContingencia
{
    public const CANON = 'openclockin/contingencia/v1';
    public const ALG = 'hmac-sha256';

    /** Orden de las columnas del CSV. Va en la cabecera del fichero, no se adivina. */
    public const COLUMNAS = [
        'evento',
        'persona',
        'centro',
        'tipo',
        'hora',
        'desfase_segundos',
        'reloj_referencia',
    ];

    /**
     * Lee el fichero y devuelve sus eventos. No toca la base.
     *
     * @return array{eventos: list<EventoAlternativo>, firmado: bool, canal: string}
     *
     * @throws AlternativaRechazada si el fichero no se puede leer o la firma no cuadra
     */
    public function leer(string $contenido, ?string $secreto = null): array
    {
        $contenido = ltrim($contenido);
        if ($contenido === '') {
            throw AlternativaRechazada::fichero('el fichero de contingencia está vacío');
        }

        $firmado = str_starts_with($contenido, '{')
            ? $this->leerJson($contenido, $secreto)
            : $this->leerCsv($contenido, $secreto);

        return ['eventos' => $firmado['eventos'], 'firmado' => $firmado['firmado'], 'canal' => 'fichero'];
    }

    /**
     * @return array{eventos: list<EventoAlternativo>, firmado: bool}
     */
    private function leerJson(string $contenido, ?string $secreto): array
    {
        try {
            $documento = json_decode($contenido, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw AlternativaRechazada::fichero('el JSON no se puede leer: ' . $e->getMessage());
        }
        if (! is_array($documento)) {
            throw AlternativaRechazada::fichero('el JSON tiene que ser un objeto');
        }
        if (($documento['canon'] ?? '') !== self::CANON) {
            throw AlternativaRechazada::fichero(sprintf(
                'el fichero no declara canon "%s" (declara "%s")',
                self::CANON,
                (string) ($documento['canon'] ?? 'nada'),
            ));
        }

        $firma = $documento['firma'] ?? null;
        unset($documento['firma']);
        $firmado = $this->verificaFirma(
            $firma,
            fn (): string => CanonicalJson::encode($documento),
            $secreto,
        );

        $marcas = $documento['marcas'] ?? null;
        if (! is_array($marcas) || $marcas === []) {
            throw AlternativaRechazada::fichero('el fichero no trae marcas');
        }

        $eventos = [];
        foreach ($marcas as $i => $marca) {
            if (! is_array($marca)) {
                throw AlternativaRechazada::fichero(sprintf('la marca %d no es un objeto', (int) $i + 1));
            }
            $marca['canal'] = 'fichero';
            $marca['dispositivo'] = null;
            $eventos[] = $this->evento($marca, (int) $i + 1);
        }

        return ['eventos' => $eventos, 'firmado' => $firmado];
    }

    /**
     * @return array{eventos: list<EventoAlternativo>, firmado: bool}
     */
    private function leerCsv(string $contenido, ?string $secreto): array
    {
        $lineas = preg_split('/\r\n|\n|\r/', $contenido) ?: [];
        $firma = null;
        $datos = [];
        $canon = null;

        foreach ($lineas as $linea) {
            if (str_starts_with($linea, '#')) {
                $comentario = trim(ltrim($linea, '#'));
                if ($comentario === self::CANON) {
                    $canon = $comentario;
                } elseif (preg_match('/^firma:\s*([a-z0-9-]+)=(.*)$/i', $comentario, $m) === 1) {
                    $firma = ['alg' => strtolower($m[1]), 'valor' => trim($m[2])];
                }

                continue;
            }
            $datos[] = $linea;
        }

        if ($canon !== self::CANON) {
            throw AlternativaRechazada::fichero('el CSV no declara "' . self::CANON . '" en su cabecera de comentario');
        }

        // Los datos son lo que se firma: desde la línea de cabecera hasta el final, byte a byte.
        $bloque = implode("\n", $datos);
        $firmado = $this->verificaFirma($firma, static fn (): string => $bloque, $secreto);

        $filas = array_values(array_filter($datos, static fn (string $l): bool => trim($l) !== ''));
        if ($filas === []) {
            throw AlternativaRechazada::fichero('el CSV no trae filas');
        }

        $cabecera = array_map(static fn (string $c): string => strtolower(trim($c)), explode(';', array_shift($filas)));
        $faltan = array_diff(self::COLUMNAS, $cabecera);
        if ($faltan !== []) {
            throw AlternativaRechazada::fichero('al CSV le faltan columnas: ' . implode(', ', $faltan));
        }

        $eventos = [];
        foreach ($filas as $i => $fila) {
            $valores = explode(';', $fila);
            $marca = [];
            foreach ($cabecera as $pos => $columna) {
                $marca[$columna] = trim($valores[$pos] ?? '');
            }
            $marca['canal'] = 'fichero';
            $marca['dispositivo'] = null;
            $marca['tipo'] = $this->tipoDelLibro($marca['tipo']);
            $eventos[] = $this->evento($marca, (int) $i + 1);
        }

        return ['eventos' => $eventos, 'firmado' => $firmado];
    }

    /**
     * @param callable(): string $cuerpo devuelve los bytes que la firma cubre
     */
    private function verificaFirma(mixed $firma, callable $cuerpo, ?string $secreto): bool
    {
        $secreto = $secreto === null ? '' : trim($secreto);
        $alg = is_array($firma) ? strtolower((string) ($firma['alg'] ?? '')) : '';
        $valor = is_array($firma) ? trim((string) ($firma['valor'] ?? '')) : '';

        $presenta = $secreto !== '' || $valor !== '';

        if ($secreto === '') {
            // Instancia sin secreto: se importa, pero queda dicho que el fichero no se pudo
            // verificar. No se finge que estaba firmado.
            return false;
        }
        if ($valor === '') {
            throw AlternativaRechazada::sinFirma();
        }
        if ($alg !== self::ALG) {
            throw AlternativaRechazada::fichaAlgoritmo($alg);
        }

        $esperado = hash_hmac('sha256', $cuerpo(), $secreto);
        if (! hash_equals($esperado, $valor)) {
            throw AlternativaRechazada::firmaInvalida();
        }

        return $presenta;
    }

    /** @param array<string, mixed> $marca */
    private function evento(array $marca, int $numero): EventoAlternativo
    {
        try {
            return EventoAlternativo::fromWire($marca + ['canal' => 'fichero']);
        } catch (InvalidArgumentException $e) {
            throw AlternativaRechazada::fichero(sprintf('la marca %d no es válida: %s', $numero, $e->getMessage()));
        }
    }

    /** Acepta tanto el nombre del libro (`in`) como el de la interfaz (`entrada`). */
    private function tipoDelLibro(string $tipo): string
    {
        $tipo = trim($tipo);
        $delLibro = \OpenClockIn\TipoMarca::kindOf($tipo);

        return $delLibro ?? $tipo;
    }

    /** Firma un documento JSON de contingencia. Vive aquí para que el emisor (el centro sin
     * terminal) y el receptor usen exactamente la misma receta y no dos parecidas.
     *
     * @param array<string, mixed> $documento mismas claves que lee `leerJson()`, sin `firma`
     */
    public static function firmarJson(array $documento, string $secreto): string
    {
        $documento['canon'] = self::CANON;
        unset($documento['firma']);
        $documento['firma'] = [
            'alg' => self::ALG,
            'valor' => hash_hmac('sha256', CanonicalJson::encode($documento), $secreto),
        ];

        return json_encode(
            $documento,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        );
    }
}
