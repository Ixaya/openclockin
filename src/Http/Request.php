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
     * @param array<string, string> $headers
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

        // El cuerpo crudo, tal cual: es lo que lee `POST /api/alternativo`. No se parsea aquí
        // para que un cuerpo grande (un fichero de contingencia) no se convierta en superglobales.
        $body = (string) file_get_contents('php://input');

        $headers = [];
        foreach ($_SERVER as $clave => $valor) {
            if (str_starts_with((string) $clave, 'HTTP_') && is_string($valor)) {
                $headers[strtolower(str_replace('_', '-', substr((string) $clave, 5)))] = $valor;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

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
            $body,
            $headers,
        );
    }

    /** Una cabecera de la petición, en minúsculas y sin el prefijo HTTP_. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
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
}
