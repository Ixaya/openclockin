<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use OpenClockIn\Alternativo\EventoAlternativo;
use RuntimeException;

/**
 * El almacenamiento local del kiosko: las marcas tomadas sin red, en el disco del aparato.
 *
 * Es un fichero JSONL (una línea, un evento) y se escribe **antes** de intentar nada por la
 * red. Ese orden es la garantía frente a un corte de energía o un apagón: la marca ya está en
 * el terminal cuando se intenta enviar, así que un fallo a mitad no la pierde.
 *
 * Detalles que no son casualidad:
 *  · la escritura es un `append` con bloqueo exclusivo (`flock`), así que dos procesos del
 *    kiosko no se pisan la línea;
 *  · el mismo identificador de evento no se encola dos veces;
 *  · quitar un evento de la cola reescribe el fichero con los que quedan (bajo el mismo
 *    bloqueo) y deja el resto intacto: lo que se va a incorporar no se pierde por un borrado
 *    a medias.
 */
final class ColaAlternativa
{
    public const FILE = 'pendientes.jsonl';

    public function __construct(private readonly string $path)
    {
    }

    /** ¿Está este evento ya en la cola del terminal? */
    public function tiene(string $eventId): bool
    {
        foreach ($this->pendientes() as $evento) {
            if ($evento->eventId === $eventId) {
                return true;
            }
        }

        return false;
    }

    /** Encola el evento. Devuelve false si ya estaba: encolar dos veces no duplica. */
    public function encolar(EventoAlternativo $evento): bool
    {
        $this->aseguraDirectorio();
        $manejador = $this->abrir('c+');
        try {
            if (! flock($manejador, LOCK_EX)) {
                throw new RuntimeException('no se pudo bloquear la cola del terminal');
            }
            $contenido = (string) stream_get_contents($manejador);
            if ($this->contieneEvento($contenido, $evento->eventId)) {
                return false;
            }
            fseek($manejador, 0, SEEK_END);
            fwrite(
                $manejador,
                json_encode($evento->toWire(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n",
            );
            fflush($manejador);

            return true;
        } finally {
            flock($manejador, LOCK_UN);
            fclose($manejador);
        }
    }

    /** @return list<EventoAlternativo> */
    public function pendientes(): array
    {
        if (! is_file($this->path)) {
            return [];
        }
        $contenido = (string) file_get_contents($this->path);

        return $this->eventosDe($contenido);
    }

    public function contar(): int
    {
        return count($this->pendientes());
    }

    /** Saca el evento de la cola: ya está incorporado (o es un duplicado que el libro ya tiene). */
    public function quitar(string $eventId): void
    {
        if (! is_file($this->path)) {
            return;
        }
        $manejador = $this->abrir('c+');
        try {
            if (! flock($manejador, LOCK_EX)) {
                throw new RuntimeException('no se pudo bloquear la cola del terminal');
            }
            $contenido = (string) stream_get_contents($manejador);
            $quedan = [];
            foreach (preg_split('/\r\n|\n|\r/', $contenido) ?: [] as $linea) {
                if (trim($linea) === '') {
                    continue;
                }
                $datos = json_decode($linea, true);
                if (! is_array($datos) || (string) ($datos['evento'] ?? '') === $eventId) {
                    continue;
                }
                $quedan[] = $linea;
            }

            ftruncate($manejador, 0);
            rewind($manejador);
            if ($quedan !== []) {
                fwrite($manejador, implode("\n", $quedan) . "\n");
            }
            fflush($manejador);
        } finally {
            flock($manejador, LOCK_UN);
            fclose($manejador);
        }
    }

    /** @return list<EventoAlternativo> */
    private function eventosDe(string $contenido): array
    {
        $eventos = [];
        foreach (preg_split('/\r\n|\n|\r/', $contenido) ?: [] as $linea) {
            if (trim($linea) === '') {
                continue;
            }
            $datos = json_decode($linea, true);
            if (! is_array($datos)) {
                continue;
            }
            $datos['canal'] = $datos['canal'] ?? 'kiosco';
            try {
                $eventos[] = EventoAlternativo::fromWire($datos);
            } catch (\Throwable) {
                // Una línea ilegible no puede tumbar la cola entera: se salta y las demás siguen
                // siendo incorporables. La pantalla de pendientes es la que lo enseñará.
                continue;
            }
        }

        return $eventos;
    }

    private function contieneEvento(string $contenido, string $eventId): bool
    {
        foreach ($this->eventosDe($contenido) as $evento) {
            if ($evento->eventId === $eventId) {
                return true;
            }
        }

        return false;
    }

    /** @return resource */
    private function abrir(string $modo)
    {
        $manejador = fopen($this->path, $modo);
        if ($manejador === false) {
            throw new RuntimeException('no se pudo abrir la cola del terminal: ' . $this->path);
        }

        return $manejador;
    }

    private function aseguraDirectorio(): void
    {
        $directorio = dirname($this->path);
        if (! is_dir($directorio) && ! mkdir($directorio, 0o770, true) && ! is_dir($directorio)) {
            throw new RuntimeException('no se pudo crear el directorio del terminal: ' . $directorio);
        }
    }
}
