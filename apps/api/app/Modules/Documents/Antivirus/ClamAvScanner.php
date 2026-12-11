<?php

namespace App\Modules\Documents\Antivirus;

use RuntimeException;

/**
 * Antivirus real: ClamAV corriendo como servicio (`clamd`) en el mismo servidor, la opción A de
 * `docs/propuesta-antivirus.md`. El archivo no sale del servidor: se le pasa a `clamd` por su
 * socket local con el comando INSTREAM.
 *
 * Se elige con `DOCUMENTS_ANTIVIRUS=clamav`. Si `clamd` no responde, devuelve FAILED y
 * `DocumentStore` rechaza el archivo: es mejor no guardarlo que guardarlo sin analizar.
 *
 * Protocolo INSTREAM (el que documenta clamd): se envía `zINSTREAM\0`, luego el archivo en trozos,
 * cada uno precedido por su tamaño en 4 bytes big-endian, y se cierra con 4 bytes en cero. La
 * respuesta es una línea: `stream: OK`, `stream: <amenaza> FOUND` o algo terminado en `ERROR`.
 */
class ClamAvScanner implements AntivirusScanner
{
    public const ENGINE = 'CLAMAV';

    /** Trozos de 64 KiB: por debajo del StreamMaxLength que trae clamd por defecto. */
    private const CHUNK = 65536;

    public function __construct(
        /** Socket de clamd: `/var/run/clamav/clamd.ctl` (unix) o `tcp://127.0.0.1:3310`. */
        private readonly string $socket,
        private readonly int $timeout = 30,
    ) {}

    public function scan(string $path): ScanResult
    {
        try {
            $response = $this->instream($path);
        } catch (RuntimeException $e) {
            // No se pudo analizar. Quien llama decide: hoy, no se acepta el archivo.
            report($e);

            return new ScanResult('FAILED', self::ENGINE, null);
        }

        // `stream: Eicar-Signature FOUND` → amenaza, con su nombre.
        if (preg_match('/^stream:\s*(.+?)\s+FOUND$/m', $response, $match)) {
            return new ScanResult('INFECTED', self::ENGINE, mb_substr(trim($match[1]), 0, 200));
        }
        if (preg_match('/^stream:\s*OK$/m', $response)) {
            return new ScanResult('CLEAN', self::ENGINE);
        }

        // Cualquier otra cosa (incluido `... ERROR`) es un análisis que no concluyó.
        report(new RuntimeException('ClamAV respondió algo que no se entiende: '.mb_substr($response, 0, 200)));

        return new ScanResult('FAILED', self::ENGINE, null);
    }

    /** Envía el archivo a clamd y devuelve su respuesta en crudo. Lanza si no logra comunicarse. */
    private function instream(string $path): string
    {
        $file = @fopen($path, 'rb');
        if (! is_resource($file)) {
            throw new RuntimeException("No se pudo abrir el archivo para analizarlo: {$path}");
        }

        $client = @stream_socket_client(
            $this->address(),
            $errno,
            $errstr,
            $this->timeout,
            STREAM_CLIENT_CONNECT
        );
        if (! is_resource($client)) {
            fclose($file);
            throw new RuntimeException("No se pudo conectar con clamd en {$this->socket}: {$errstr} ({$errno}).");
        }

        stream_set_timeout($client, $this->timeout);

        try {
            $this->write($client, "zINSTREAM\0");

            while (! feof($file)) {
                $chunk = fread($file, self::CHUNK);
                if ($chunk === false) {
                    throw new RuntimeException("Se cortó la lectura del archivo: {$path}");
                }
                if ($chunk === '') {
                    continue;
                }
                $this->write($client, pack('N', strlen($chunk)).$chunk);
            }

            // Tamaño cero: fin del envío.
            $this->write($client, pack('N', 0));

            $response = '';
            while (! feof($client)) {
                $part = fread($client, 4096);
                if ($part === false || $part === '') {
                    break;
                }
                $response .= $part;
            }
            if (stream_get_meta_data($client)['timed_out'] ?? false) {
                throw new RuntimeException('clamd no respondió dentro del tiempo de espera.');
            }

            return trim(str_replace("\0", '', $response));
        } finally {
            fclose($file);
            fclose($client);
        }
    }

    /** `tcp://host:puerto` tal cual; cualquier otra cosa es la ruta de un socket unix. */
    private function address(): string
    {
        return str_contains($this->socket, '://') ? $this->socket : 'unix://'.$this->socket;
    }

    private function write($client, string $bytes): void
    {
        $total = strlen($bytes);
        $written = 0;
        while ($written < $total) {
            $step = @fwrite($client, substr($bytes, $written));
            if ($step === false || $step === 0) {
                throw new RuntimeException('Se cortó el envío del archivo a clamd.');
            }
            $written += $step;
        }
    }
}
