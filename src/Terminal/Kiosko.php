<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use OpenClockIn\Alternativo\EventoAlternativo;
use OpenClockIn\Instant;
use OpenClockIn\Uuid;

/**
 * El kiosko sin red: apunta primero en el terminal, entrega después.
 *
 * Orden de las operaciones, que es toda la gracia:
 *
 *   1. se toma la hora (la del último reloj de referencia, no la del aparato);
 *   2. la marca **se escribe en el disco del terminal** — antes de intentar nada;
 *   3. se intenta entregar; si la red está caída, la marca ya está a salvo con su estado
 *      `alternativo` y su identificador de evento;
 *   4. al volver la red, `sincronizar()` entrega lo pendiente y vacía la cola. Si el servidor
 *      contesta «ya la tenía», también se vacía: el libro ya la tiene y no se duplica.
 *
 * El estado `alternativo` es explícito y viaja con la marca: no es «una marca normal que
 * llegó tarde», es una marca tomada sin red, y en el libro queda como `origin = alternativo`.
 *
 * Si el terminal no tiene ninguna referencia de reloj, **no se inventa la hora**: se toma la
 * del aparato, se declara `sin_referencia = true` y el desvío queda como desconocido. Es peor
 * callarlo que decirlo.
 */
final class Kiosko
{
    public function __construct(
        private readonly RelojTerminal $reloj,
        private readonly ColaAlternativa $cola,
        private readonly TransporteTerminal $transporte,
        private readonly RelojSistema $sistema,
        private readonly string $siteCode,
        private readonly string $deviceCode,
    ) {
    }

    /**
     * Toma una marca y la deja apuntada; si hay red, además la entrega en el acto.
     *
     * @return array{estado: string, evento: array<string, mixed>, pendientes: int, sin_referencia: bool, desfase_segundos: int|null, entregada: bool}
     */
    public function capturar(string $workerCode, string $kind): array
    {
        $sinReferencia = false;
        try {
            $capturado = $this->reloj->ahora();
            $referencia = $this->reloj->referencia();
            $desfase = $this->reloj->desfaseSegundos();
        } catch (SinReferenciaDeReloj) {
            // Sin referencia: la hora del aparato, tal cual, y declarado como desconocido.
            $capturado = $this->sistema->ahora();
            $referencia = null;
            $desfase = null;
            $sinReferencia = true;
        }

        $evento = new EventoAlternativo(
            Uuid::v4(),
            $workerCode,
            $this->siteCode,
            $kind,
            $capturado,
            'kiosco',
            $this->deviceCode,
            $referencia,
            $desfase,
        );

        $this->cola->encolar($evento);

        $entregada = false;
        try {
            $acta = $this->transporte->enviar([$evento]);
            // El servidor la tiene (nueva o repetida): se puede vaciar la cola.
            if (count($acta['marcas']) > 0 || $acta['aceptadas'] > 0 || $acta['duplicadas'] > 0) {
                $this->cola->quitar($evento->eventId);
                $entregada = true;
            }
        } catch (RedCaida) {
            $entregada = false;
        }

        return [
            'estado' => $entregada ? 'incorporada' : 'alternativo',
            'evento' => $evento->toWire(),
            'pendientes' => $this->cola->contar(),
            'sin_referencia' => $sinReferencia,
            'desfase_segundos' => $desfase,
            'entregada' => $entregada,
        ];
    }

    /**
     * Entrega lo pendiente. Es lo que se ejecuta «al volver la red».
     *
     * Si la red sigue caída, devuelve `estado = sin_red` y lo que queda: no se pierde nada, se
     * vuelve a intentar la próxima vez. Si el servidor ya tenía una marca, se cuenta como
     * duplicada y se saca de la cola igual.
     *
     * @return array{estado: string, presentadas: int, incorporadas: int, duplicadas: int, pendientes: int}
     */
    public function sincronizar(): array
    {
        $pendientes = $this->cola->pendientes();
        $presentadas = count($pendientes);
        $incorporadas = 0;
        $duplicadas = 0;

        foreach (array_chunk($pendientes, 50) as $lote) {
            try {
                $acta = $this->transporte->enviar($lote);
            } catch (RedCaida) {
                return [
                    'estado' => 'sin_red',
                    'presentadas' => $presentadas,
                    'incorporadas' => $incorporadas,
                    'duplicadas' => $duplicadas,
                    'pendientes' => $this->cola->contar(),
                ];
            }

            $porEvento = [];
            foreach ($acta['marcas'] as $marca) {
                if (is_array($marca) && isset($marca['evento'])) {
                    $porEvento[(string) $marca['evento']] = (bool) ($marca['duplicado'] ?? false);
                }
            }

            foreach ($lote as $evento) {
                if (! array_key_exists($evento->eventId, $porEvento)) {
                    // El servidor no la mencionó: se queda en la cola hasta que la mencione.
                    continue;
                }
                $porEvento[$evento->eventId] ? $duplicadas++ : $incorporadas++;
                $this->cola->quitar($evento->eventId);
            }
        }

        return [
            'estado' => 'entregada',
            'presentadas' => $presentadas,
            'incorporadas' => $incorporadas,
            'duplicadas' => $duplicadas,
            'pendientes' => $this->cola->contar(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function pendientes(): array
    {
        return array_map(
            static fn (EventoAlternativo $e): array => $e->toWire() + [
                'capturado_en' => Instant::toCanonical($e->capturedAt),
            ],
            $this->cola->pendientes(),
        );
    }
}
