<?php

declare(strict_types=1);

namespace OpenClockIn\Http;

/**
 * La petición, ya normalizada y sin superglobales dentro.
 *
 * Nada de `$_SERVER` se lee fuera de `fromGlobals()`: así la capa de arriba se puede
 * probar sin servidor web y el resto del código no puede «mirar el entorno» por su cuenta.
 */
final class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $cookies
     * @param array<string, string> $headers cabeceras normalizadas a minúsculas
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $cookies = [],
        public readonly bool $secure = false,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $path = '/' . trim((string) preg_replace('#/+#', '/', $path), '/');

        $query = [];
        parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $query);

        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        $forwarded = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        $secure = ($https !== '' && $https !== 'off')
            || $forwarded === 'https'
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

        return new self(
            $method,
            $path,
            self::strings($query),
            self::strings($_POST),
            self::strings($_COOKIE),
            $secure,
            self::body(),
            self::headers(),
        );
    }

    /** Una cabecera por nombre, sin distinguir mayúsculas; '' si no vino. */
    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function query(string $name, string $default = ''): string
    {
        return $this->query[$name] ?? $default;
    }

    public function post(string $name, string $default = ''): string
    {
        return $this->post[$name] ?? $default;
    }

    /**
     * Sólo cadenas: un campo que llega como array (`name[]=`) no puede colarse en una
     * consulta ni en un `hash_equals`.
     *
     * @param array<array-key, mixed> $values
     * @return array<string, string>
     */
    private static function strings(array $values): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $clean[(string) $key] = $value;
            }
        }

        return $clean;
    }

    /** Cuerpo crudo de la petición (JSON del kiosko). Acotado: no se aceptan cuerpos enormes. */
    private static function body(): string
    {
        $body = file_get_contents('php://input');
        if (! is_string($body)) {
            return '';
        }

        return strlen($body) > 2 * 1024 * 1024 ? '' : $body;
    }

    /**
     * Cabeceras HTTP normalizadas a minúsculas. `HTTP_X_TERMINAL_TOKEN` llega como
     * `x-terminal-token`; el `Content-Type` no lleva el prefijo `HTTP_`.
     *
     * @return array<string, string>
     */
    private static function headers(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (! is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }

        return $headers;
    }
}
