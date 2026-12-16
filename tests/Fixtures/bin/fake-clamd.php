<?php

declare(strict_types=1);

/*
 * A one-connection fake clamd for the scanner tests.
 * Usage: php fake-clamd.php <socket address> <mode> <file receiving the sha1 of the streamed bytes>
 * Modes: ok | found | error | close (hang up at once) | silent (read everything, then hang up without answering).
 */
[, $address, $mode, $report] = $argv;

$server = stream_socket_server($address, $errno, $error);
if ($server === false) {
    fwrite(\STDERR, "cannot listen: {$error}\n");
    exit(2);
}
fwrite(\STDOUT, "ready\n");
fflush(\STDOUT);
$conn = stream_socket_accept($server, 15);
if ($conn === false) {
    exit(3);
}
if ($mode === 'close') {
    fclose($conn);
    exit(0);
}

$read = static function ($stream, int $length): string {
    $data = '';
    while (strlen($data) < $length && !feof($stream)) {
        $chunk = fread($stream, $length - strlen($data));
        if ($chunk === false || $chunk === '') {
            break;
        }
        $data .= $chunk;
    }

    return $data;
};

$command = $read($conn, 10);
$hash    = hash_init('sha1');
while (true) {
    $size = $read($conn, 4);
    if (strlen($size) < 4) {
        break;
    }
    $length = unpack('N', $size)[1];
    if ($length === 0) {
        break;
    }
    hash_update($hash, $read($conn, $length));
}
file_put_contents($report, $command . '|' . hash_final($hash));

$answer = match ($mode) {
    'ok'    => "stream: OK\0",
    'found' => "stream: Eicar-Test-Signature FOUND\0",
    'error' => "INSTREAM size limit exceeded. ERROR\0",
    default => '',
};
if ($answer !== '') {
    fwrite($conn, $answer);
}
fclose($conn);
