<?php

/**
 * clamd de mentira, para las pruebas de ClamAvScanner: habla el protocolo INSTREAM de verdad
 * (comando, trozos con su tamaño en 4 bytes, cierre con tamaño cero) y responde según lo recibido.
 *
 *   php tests/Fixtures/fake-clamd.php <puerto> [marca-de-amenaza]
 *
 * Si el contenido recibido incluye la marca, responde FOUND; si no, OK. Atiende una sola conexión
 * y termina. Imprime "listo" en cuanto escucha, para que la prueba sepa cuándo conectarse.
 */
$port = (int) ($argv[1] ?? 0);
$marker = $argv[2] ?? null;

$server = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if (! is_resource($server)) {
    fwrite(STDERR, "no se pudo escuchar: {$errstr} ({$errno})\n");
    exit(1);
}
fwrite(STDOUT, "listo\n");

$connection = @stream_socket_accept($server, 10);
if (! is_resource($connection)) {
    fwrite(STDERR, "nadie se conectó\n");
    exit(1);
}

$command = trim(str_replace("\0", '', (string) fread($connection, 10)));
if ($command !== 'zINSTREAM') {
    fwrite($connection, "UNKNOWN COMMAND\0");
    exit(1);
}

$body = '';
while (true) {
    $header = fread($connection, 4);
    if (! is_string($header) || strlen($header) < 4) {
        break;
    }
    $length = unpack('N', $header)[1];
    if ($length === 0) {
        break;
    }
    $chunk = '';
    while (strlen($chunk) < $length) {
        $part = fread($connection, $length - strlen($chunk));
        if ($part === '' || $part === false) {
            break 2;
        }
        $chunk .= $part;
    }
    $body .= $chunk;
}

$infected = $marker !== null && $marker !== '' && str_contains($body, $marker);
fwrite($connection, $infected ? "stream: Win.Test.EICAR_HDB-1 FOUND\0" : "stream: OK\0");
// Los bytes recibidos, para que la prueba compruebe que llegó el archivo entero.
fwrite(STDOUT, strlen($body)."\n");
fclose($connection);
fclose($server);
