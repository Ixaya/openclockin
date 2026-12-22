<?php

declare(strict_types=1);

namespace OpenClockIn\Alternativo;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenClockIn\Instant;
use OpenClockIn\PunchRecord;

/**
 * Una marca tomada fuera de línea: lo que el terminal apunta cuando no puede hablar con el
 * servidor, o lo que llega en un fichero de contingencia desde un centro sin terminal.
 *
 * Es un valor, no una fila: sirve igual para el kiosko que para la importación, y por eso
 * no sabe nada de PDO. Tres datos son los que hacen que la norma se cumpla:
 *
 *  · `eventId`: el identificador del evento **en el terminal**. Es la clave de idempotencia:
 *    el mismo evento que llega dos veces (reintento, fichero importado dos veces) entra una
 *    sola vez y el duplicado se descarta, no se «arregla».
 *  · `capturedAt`: la hora original que declaró el terminal. Entra al libro tal cual, como
 *    `occurred_at`. No se recalcula con el reloj del servidor: sería inventar la hora.
 *  · `clockReferenceAt` / `offsetSeconds`: contra qué último reloj sincronizado se tomó y
 *    cuánto se desviaba el reloj del terminal. Los dos van juntos o no van: si el terminal no
 *    tenía referencia, se declara como desconocido (`offsetKnown() === false`) en lugar de
 *    fingir precisión.
 */
final class EventoAlternativo
{
    /** Los dos caminos por los que una marca alternativa puede llegar al libro. */
    public const CANALES = ['kiosco', 'fichero'];

    /** Misma forma que el `_idem` del formulario: comparable byte a byte y acotado. */
    public const EVENT_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/';

    /** Un desvío mayor que un día no es un reloj desviado: es un error de captura. */
    public const MAX_OFFSET_SECONDS = 86400;

    public function __construct(
        public readonly string $eventId,
        public readonly string $workerCode,
        public readonly string $siteCode,
        public readonly string $kind,
        public readonly DateTimeImmutable $capturedAt,
        public readonly string $canal,
        public readonly ?string $deviceCode = null,
        public readonly ?DateTimeImmutable $clockReferenceAt = null,
        public readonly ?int $offsetSeconds = null,
    ) {
        $eventId = trim($eventId);
        if (preg_match(self::EVENT_ID_PATTERN, $eventId) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'event_id inválido: "%s" (sólo [A-Za-z0-9._:-], empezando por alfanumérico, máx. 128)',
                $eventId,
            ));
        }
        PunchRecord::assertCode($workerCode, 'worker_code');
        PunchRecord::assertCode($siteCode, 'site_code');
        if (! in_array($kind, PunchRecord::KINDS, true)) {
            throw new InvalidArgumentException('kind inválido: ' . $kind);
        }
        if (! in_array($canal, self::CANALES, true)) {
            throw new InvalidArgumentException('canal inválido: ' . $canal);
        }
        if ($deviceCode !== null) {
            PunchRecord::assertCode($deviceCode, 'device_code');
        }
        if (($clockReferenceAt === null) !== ($offsetSeconds === null)) {
            throw new InvalidArgumentException(
                'La referencia de reloj y el desvío van juntos: o los dos, o ninguno (desconocido).'
            );
        }
        if ($offsetSeconds !== null && abs($offsetSeconds) > self::MAX_OFFSET_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                'desvío de reloj fuera de rango: %d s (máximo %d)',
                $offsetSeconds,
                self::MAX_OFFSET_SECONDS,
            ));
        }
    }

    /** ¿Se conoce cuánto se desviaba el reloj del terminal al tomar la marca? */
    public function offsetKnown(): bool
    {
        return $this->offsetSeconds !== null;
    }

    /**
     * El evento en la forma en que viaja: JSON del terminal al servidor y línea del fichero de
     * contingencia comparten estos nombres. Las horas van en formato canónico (UTC, microsegundos),
     * que es el mismo que se lee de vuelta con `Instant::fromCanonical()`.
     *
     * @return array<string, mixed>
     */
    public function toWire(): array
    {
        return [
            'evento' => $this->eventId,
            'persona' => $this->workerCode,
            'centro' => $this->siteCode,
            'tipo' => $this->kind,
            'hora' => Instant::toCanonical($this->capturedAt),
            'canal' => $this->canal,
            'dispositivo' => $this->deviceCode,
            'reloj_referencia' => $this->clockReferenceAt === null
                ? null
                : Instant::toCanonical($this->clockReferenceAt),
            'desfase_segundos' => $this->offsetSeconds,
        ];
    }

    /**
     * Reconstruye el evento desde la forma de `toWire()`.
     *
     * @param array<string, mixed> $wire
     */
    public static function fromWire(array $wire): self
    {
        $instant = static function (mixed $value, string $field): ?DateTimeImmutable {
            if ($value === null || $value === '') {
                return null;
            }
            if (! is_string($value)) {
                throw new InvalidArgumentException($field . ' tiene que ser una cadena ISO-8601');
            }
            $value = trim($value);
            // Formato canónico primero (es el que emite el kiosko) y, si no, los que aparecen
            // en una hoja llenada a mano. Todos se interpretan como UTC: la hora original no
            // se reescribe, y adivinar una zona sería inventarla.
            foreach ([Instant::CANON_FORMAT, 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $formato) {
                $parsed = DateTimeImmutable::createFromFormat($formato, $value, new DateTimeZone('UTC'));
                if ($parsed instanceof DateTimeImmutable) {
                    return Instant::utc($parsed);
                }
            }

            throw new InvalidArgumentException(sprintf('%s no es un instante reconocible: "%s"', $field, $value));
        };

        $offset = $wire['desfase_segundos'] ?? null;
        if ($offset !== null && ! is_int($offset)) {
            if (! is_string($offset) || preg_match('/^-?\d+$/', $offset) !== 1) {
                throw new InvalidArgumentException('desfase_segundos tiene que ser un entero de segundos');
            }
            $offset = (int) $offset;
        }

        $captured = $instant($wire['hora'] ?? null, 'hora');
        if (! $captured instanceof DateTimeImmutable) {
            throw new InvalidArgumentException('Falta la hora original del evento');
        }

        $device = $wire['dispositivo'] ?? null;

        return new self(
            (string) ($wire['evento'] ?? ''),
            (string) ($wire['persona'] ?? ''),
            (string) ($wire['centro'] ?? ''),
            (string) ($wire['tipo'] ?? ''),
            $captured,
            (string) ($wire['canal'] ?? 'kiosco'),
            is_string($device) && $device !== '' ? $device : null,
            $instant($wire['reloj_referencia'] ?? null, 'reloj_referencia'),
            $offset,
        );
    }
}
