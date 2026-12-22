<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use OpenClockIn\Alternativo\EventoAlternativo;
use OpenClockIn\Instant;

/**
 * El transporte real: HTTP contra la instancia (`POST /api/alternativo`).
 *
 * Se hace con el envoltorio de flujos de PHP y no con la extensión `curl` a propósito: el
 * terminal tiene que funcionar en la instalación mínima (y la extensión no siempre está). Lo
 * que sí es obligatorio es que un fallo de red se distinga de un rechazo del servidor:
 *
 *  · sin respuesta / 5xx / timeout → `RedCaida` (la marca se queda en la cola);
 *  · 401 / 403 → `TerminalRechazado` (el token no vale: reintentar no arregla nada);
 *  · 200 con JSON → el acta del servidor.
 *
 * El token va en `Authorization: Bearer`, nunca en la URL: una URL acaba en un registro de
 * accesos y un token en un registro de accesos es un token perdido.
 */
final class TransporteHttpTerminal implements TransporteTerminal
{
    public function __construct(
        private readonly string $base,
        private readonly string $token,
        private readonly int $timeoutSeconds = 10,
    ) {
    }

    /** @param list<EventoAlternativo> $eventos */
    public function enviar(array $eventos): array
    {
        if ($eventos === []) {
            return ['aceptadas' => 0, 'duplicadas' => 0, 'marcas' => []];
        }

        $carga = [
            'eventos' => array_map(static fn (EventoAlternativo $e): array => $e->toWire(), $eventos),
        ];

        $contexto = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", [
                    'Content-Type: application/json; charset=UTF-8',
                    'Accept: application/json',
                    'Authorization: Bearer ' . $this->token,
                ]),
                'content' => json_encode($carga, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);

        $url = rtrim($this->base, '/') . '/api/alternativo';
        $respuesta = @file_get_contents($url, false, $contexto);
        $cabeceras = $http_response_header ?? [];
        $estado = self::estadoDe($cabeceras);

        if ($estado === null) {
            throw RedCaida::porque(sprintf('sin respuesta de %s', $url));
        }
        if ($estado === 401 || $estado === 403) {
            throw TerminalRechazado::porque('el servidor contestó ' . $estado . ' (revisa el token del terminal)');
        }
        if ($estado >= 500) {
            throw RedCaida::porque('el servidor contestó ' . $estado);
        }
        if ($estado >= 400) {
            throw TerminalRechazado::porque('el servidor contestó ' . $estado . ': ' . substr((string) $respuesta, 0, 300));
        }

        try {
            $datos = json_decode((string) $respuesta, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw TerminalRechazado::porque('la respuesta no es JSON: ' . $e->getMessage());
        }
        if (! is_array($datos) || ! isset($datos['aceptadas'])) {
            throw TerminalRechazado::porque('la respuesta no trae el acta de la entrega');
        }

        return [
            'aceptadas' => (int) $datos['aceptadas'],
            'duplicadas' => (int) ($datos['duplicadas'] ?? 0),
            'marcas' => is_array($datos['marcas'] ?? null) ? array_values($datos['marcas']) : [],
        ];
    }

    /**
     * El reloj de referencia del servidor (`GET /salud`, cabecera `X-Hora-Del-Servidor`).
     *
     * Es lo que el kiosko usa para sincronizar su reloj: la hora de referencia la pone el
     * servidor, no el aparato.
     */
    public function referenciaDelServidor(): \DateTimeImmutable
    {
        $contexto = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);
        $url = rtrim($this->base, '/') . '/salud';
        @file_get_contents($url, false, $contexto);
        foreach ($http_response_header ?? [] as $cabecera) {
            if (preg_match('#^X-Hora-Del-Servidor:\s*(.+)$#i', $cabecera, $m) === 1) {
                return Instant::fromCanonical(trim($m[1]));
            }
        }

        throw RedCaida::porque('el servidor no publicó su hora en ' . $url);
    }

    /** @param list<string> $cabeceras */
    private static function estadoDe(array $cabeceras): ?int
    {
        foreach ($cabeceras as $cabecera) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $cabecera, $m) === 1) {
                $estado = (int) $m[1];
            }
        }

        return $estado ?? null;
    }
}
