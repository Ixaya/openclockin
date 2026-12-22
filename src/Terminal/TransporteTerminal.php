<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use OpenClockIn\Alternativo\EventoAlternativo;

/**
 * Cómo habla el terminal con el servidor.
 *
 * Es una interfaz para que el kiosko no sepa si al otro lado hay HTTP, un cable o una prueba:
 * lo único que el kiosko necesita saber es que hay dos finales posibles —entregado o red
 * caída— y que «red caída» no es un error que haya que arreglar, sino el estado para el que
 * existe la cola local.
 */
interface TransporteTerminal
{
    /**
     * Entrega los eventos. Devuelve el acta del servidor.
     *
     * @param list<EventoAlternativo> $eventos
     * @return array{aceptadas: int, duplicadas: int, marcas: list<array<string, mixed>>}
     *
     * @throws RedCaida si no se pudo hablar con el servidor
     * @throws TerminalRechazado si el servidor contestó y dijo que no (token, configuración)
     */
    public function enviar(array $eventos): array;
}
