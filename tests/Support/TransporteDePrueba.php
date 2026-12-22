<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use OpenClockIn\Alternativo\AlternativaRechazada;
use OpenClockIn\Alternativo\EventoAlternativo;
use OpenClockIn\Alternativo\IngestaAlternativa;
use OpenClockIn\Terminal\RedCaida;
use OpenClockIn\Terminal\TransporteTerminal;
use PDO;

/**
 * El «servidor» del terminal, dentro del mismo proceso y contra la base de prueba.
 *
 * Sirve para lo que hay que demostrar sin montar un servidor web: con `caida = true` el
 * terminal se queda sin red de verdad (el transporte lanza `RedCaida` sin tocar la base), y con
 * `caida = false` entrega de verdad (llama a la misma `IngestaAlternativa` que usará la ruta
 * `POST /api/alternativo`). No es un doble que finge: es la misma puerta, sin el HTTP.
 */
final class TransporteDePrueba implements TransporteTerminal
{
    /** Red caída a propósito: es el estado que hay que poder reproducir. */
    public bool $caida = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function enviar(array $eventos): array
    {
        if ($this->caida) {
            throw RedCaida::porque('caída simulada para la prueba');
        }

        $ingesta = new IngestaAlternativa($this->pdo);
        $aceptadas = 0;
        $duplicadas = 0;
        $marcas = [];

        foreach ($eventos as $evento) {
            if (! $evento instanceof EventoAlternativo) {
                continue;
            }
            try {
                $resultado = $ingesta->incorporar($evento);
            } catch (AlternativaRechazada) {
                continue;
            }
            $resultado['duplicado'] ? $duplicadas++ : $aceptadas++;
            $resultado['evento'] = $resultado['event_id'];
            $marcas[] = $resultado;
        }

        return ['aceptadas' => $aceptadas, 'duplicadas' => $duplicadas, 'marcas' => $marcas];
    }
}
