<?php

namespace Tests\Unit;

use App\Modules\Documents\Antivirus\ClamAvScanner;
use Tests\TestCase;

/**
 * Antivirus real (ClamAV): comprueba que el sistema habla bien el protocolo INSTREAM de clamd,
 * sin necesidad de tener clamd instalado. `tests/Fixtures/fake-clamd.php` lo imita.
 *
 * Lo que se verifica: un archivo limpio sale CLEAN (y llega entero, en varios trozos), uno con
 * amenaza sale INFECTED con el nombre de la amenaza, y si clamd no está sale FAILED, que es lo
 * que hace a `DocumentStore` rechazar el archivo en lugar de guardarlo sin analizar.
 */
class ClamAvScannerTest extends TestCase
{
    /** Levanta el clamd de prueba en un puerto libre. Devuelve [proceso, tuberías, dirección]. */
    private function fakeClamd(?string $marker = null): array
    {
        $port = $this->freePort();
        $command = [PHP_BINARY, base_path('tests/Fixtures/fake-clamd.php'), (string) $port];
        if ($marker !== null) {
            $command[] = $marker;
        }

        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process, 'No se pudo lanzar el clamd de prueba.');

        // Espera el "listo": sin eso, el cliente se conectaría antes de que escuche.
        $ready = fgets($pipes[1]);
        // Su salida de errores se lee solo si falló: leerla antes bloquea hasta que el proceso
        // termina (a los 10 s, sin que nadie se conecte) y la prueba encuentra el puerto cerrado.
        if ($ready !== "listo\n") {
            $this->fail('El clamd de prueba no llegó a escuchar: '.stream_get_contents($pipes[2]));
        }

        return [$process, $pipes, "tcp://127.0.0.1:{$port}"];
    }

    private function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) explode(':', stream_socket_get_name($probe, false))[1];
        fclose($probe);

        return $port;
    }

    private function close($process, array $pipes): string
    {
        $received = (string) fgets($pipes[1]);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($process);

        return trim($received);
    }

    private function fileWith(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'clamav_test_');
        file_put_contents($path, $contents);

        return $path;
    }

    /** Un archivo limpio sale CLEAN, y llega completo aunque ocupe varios trozos. */
    public function test_archivo_limpio_sale_limpio_y_llega_entero(): void
    {
        [$process, $pipes, $address] = $this->fakeClamd();
        // 100 KB: obliga a más de un trozo de 64 KiB, que es donde se rompería el protocolo.
        $contents = str_repeat("contenido inofensivo\n", 5000);
        $path = $this->fileWith($contents);

        $result = (new ClamAvScanner($address, 5))->scan($path);
        $received = $this->close($process, $pipes);
        @unlink($path);

        $this->assertSame('CLEAN', $result->status);
        $this->assertSame('CLAMAV', $result->engine);
        $this->assertFalse($result->infected());
        $this->assertFalse($result->failed());
        $this->assertSame((string) strlen($contents), $received, 'A clamd no le llegó el archivo completo.');
    }

    /** Una amenaza sale INFECTED y guarda el nombre que dio clamd. */
    public function test_amenaza_sale_infectada_con_su_nombre(): void
    {
        [$process, $pipes, $address] = $this->fakeClamd('MARCA-DE-PRUEBA');
        $path = $this->fileWith('algo antes MARCA-DE-PRUEBA algo despues');

        $result = (new ClamAvScanner($address, 5))->scan($path);
        $this->close($process, $pipes);
        @unlink($path);

        $this->assertSame('INFECTED', $result->status);
        $this->assertTrue($result->infected());
        $this->assertSame('Win.Test.EICAR_HDB-1', $result->threat);
    }

    /** Sin clamd al otro lado el análisis falla, y entonces el archivo no se acepta. */
    public function test_sin_clamd_el_analisis_falla(): void
    {
        $path = $this->fileWith('cualquier cosa');

        // Puerto donde no escucha nadie.
        $result = (new ClamAvScanner('tcp://127.0.0.1:1', 1))->scan($path);
        @unlink($path);

        $this->assertSame('FAILED', $result->status);
        $this->assertTrue($result->failed());
        $this->assertFalse($result->infected());
        $this->assertNull($result->threat);
    }
}
