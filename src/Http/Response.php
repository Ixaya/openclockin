<?php

declare(strict_types=1);

namespace OpenClockIn\Http;

/**
 * La respuesta, construida como valor y enviada al final.
 *
 * Nada de `header()` dentro de los manejadores: se devuelve el objeto y `send()` lo
 * escribe. Es lo que permite probar una petición completa sin servidor web.
 */
final class Response
{
    /** @param array<string, string> $headers */
    private function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /** @param array<string, string> $headers */
    public static function html(string $body, int $status = 200, array $headers = []): self
    {
        return new self($status, $headers + ['Content-Type' => 'text/html; charset=UTF-8'], $body);
    }

    /** @param array<string, mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        return new self(
            $status,
            ['Content-Type' => 'application/json; charset=UTF-8'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * 303 y no 302: después de un POST el navegador debe pedir la página con GET, para que
     * un F5 no vuelva a enviar el formulario.
     */
    public static function redirect(string $location, int $status = 303): self
    {
        return new self($status, [
            'Location' => $location,
            'Content-Type' => 'text/html; charset=UTF-8',
        ], '');
    }

    /**
     * Un fichero para descargar. `header=present` dice que la primera línea son cabeceras, y
     * el nombre va acotado a caracteres seguros porque lo forma la aplicación, no el usuario.
     */
    public static function csv(string $body, string $filename): self
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $filename) ?? 'informe.csv';

        return new self(200, [
            'Content-Type' => 'text/csv; charset=UTF-8; header=present',
            'Content-Disposition' => 'attachment; filename="' . $safe . '"',
        ], $body);
    }

    /**
     * Un recibo para descargar. El cuerpo va **tal cual** se emitió y registró (el JSON
     * canónico del paquete), sin volver a serializarlo: si se reescribiera, el fichero
     * dejaría de ser el documento que quedó en `evidence_bundle` y lo que verifica
     * `bin/verify-receipt` sería otra cosa.
     */
    public static function jsonDownload(string $body, string $filename): self
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $filename) ?? 'recibo.json';

        return new self(200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $safe . '"',
        ], $body);
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;

        return new self($this->status, $headers, $this->body);
    }

    /** Escribe la respuesta en la salida del proceso web. */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $this->body;
    }
}
