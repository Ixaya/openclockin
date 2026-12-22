<?php

declare(strict_types=1);

namespace OpenClockIn\Alternativo;

use PDO;

/**
 * Importa un fichero de contingencia al libro.
 *
 * Se separa del lector porque son dos cosas distintas: leer y firmar es del fichero; decidir
 * qué entra y contar duplicados es de la incorporación. Aquí sólo hay el recuento y el orden.
 *
 * El resultado es un acta de la importación, y es lo que se pega en la pantalla o se guarda:
 *
 *  · `incorporadas`: marcas nuevas que entraron al libro;
 *  · `duplicadas`: eventos cuyo identificador ya estaba — el duplicado **se descarta** y no se
 *    toca la marca que ya existía;
 *  · `rechazadas`: eventos que no se pudieron incorporar, con su motivo (persona inexistente,
 *    centro de baja, hora imposible). Un rechazo no borra los demás: la importación es por
 *    marca, no todo o nada, porque perder las buenas por una mala es peor que decirlo.
 *
 * Importar dos veces el mismo fichero tiene que dar, la segunda vez, `incorporadas = 0` y
 * `duplicadas = <n>`. Eso es la prueba de la idempotencia.
 */
final class ImportadorContingencia
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly IngestaAlternativa $ingesta,
        private readonly FicheroContingencia $lector = new FicheroContingencia(),
    ) {
    }

    public static function withPdo(PDO $pdo): self
    {
        return new self($pdo, new IngestaAlternativa($pdo));
    }

    /**
     * @return array{incorporadas: int, duplicadas: int, rechazadas: list<array{evento: string, motivo: string, detalle: string}>, marcas: list<array<string, mixed>>, firmado: bool}
     *
     * @throws AlternativaRechazada si el fichero no se puede leer o su firma no cuadra (antes de tocar la base)
     */
    public function importar(string $contenido, ?string $secreto = null): array
    {
        $leido = $this->lector->leer($contenido, $secreto);

        $incorporadas = 0;
        $duplicadas = 0;
        $rechazadas = [];
        $marcas = [];

        foreach ($leido['eventos'] as $evento) {
            try {
                $resultado = $this->ingesta->incorporar($evento);
            } catch (AlternativaRechazada $e) {
                $rechazadas[] = [
                    'evento' => $evento->eventId,
                    'motivo' => $e->motivo,
                    'detalle' => $e->getMessage(),
                ];

                continue;
            }

            if ($resultado['duplicado']) {
                $duplicadas++;
            } else {
                $incorporadas++;
            }
            $marcas[] = $resultado;
        }

        return [
            'incorporadas' => $incorporadas,
            'duplicadas' => $duplicadas,
            'rechazadas' => $rechazadas,
            'marcas' => $marcas,
            'firmado' => $leido['firmado'],
        ];
    }

    /**
     * El acta en texto, para pegarla en una consola o en un correo de operación.
     *
     * @param array{incorporadas: int, duplicadas: int, rechazadas: list<array{evento: string, motivo: string, detalle: string}>, marcas: list<array<string, mixed>>, firmado: bool} $acta
     */
    public static function acta(array $acta): string
    {
        $lineas = [
            sprintf(
                'incorporadas: %d · duplicadas (descartadas): %d · rechazadas: %d · firma del fichero: %s',
                $acta['incorporadas'],
                $acta['duplicadas'],
                count($acta['rechazadas']),
                $acta['firmado'] ? 'verificada' : 'no verificada (sin secreto configurado)',
            ),
        ];

        foreach ($acta['marcas'] as $marca) {
            $lineas[] = sprintf(
                '  %-24s %s  marca %s%s',
                $marca['event_id'],
                $marca['occurred_at'],
                $marca['uid'],
                $marca['duplicado'] ? '  (duplicado descartado)' : '',
            );
        }

        foreach ($acta['rechazadas'] as $rechazo) {
            $lineas[] = sprintf('  rechazada %s: %s', $rechazo['evento'], $rechazo['detalle']);
        }

        return implode("\n", $lineas) . "\n";
    }
}
