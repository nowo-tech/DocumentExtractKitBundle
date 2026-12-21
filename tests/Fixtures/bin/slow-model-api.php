<?php

declare(strict_types=1);

/*
 * A one-connection hosted-model API that sends no byte while it "generates", for the idle timeout tests.
 * Usage: php slow-model-api.php <seconds of silence after the request>
 * Prints the port it listens on, reads one HTTP request, waits, then answers a complete message.
 */
$silence = (float) $argv[1];

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(\STDERR, "cannot listen: {$error}\n");
    exit(2);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(\STDOUT, substr($name, (int) strrpos($name, ':') + 1) . "\n");
fflush(\STDOUT);
$conn = stream_socket_accept($server, 15);
if ($conn === false) {
    exit(3);
}

$length = 0;
while (($line = fgets($conn)) !== false && trim($line) !== '') {
    if (stripos($line, 'content-length:') === 0) {
        $length = (int) trim(substr($line, 15));
    }
}
while ($length > 0 && !feof($conn)) {
    $length -= strlen((string) fread($conn, $length));
}

usleep((int) ($silence * 1_000_000));

$body = json_encode([
    'id'            => 'msg_test',
    'type'          => 'message',
    'role'          => 'assistant',
    'model'         => 'claude-haiku-5-5',
    'content'       => [['type' => 'text', 'text' => '{"total":"12.00"}']],
    'stop_reason'   => 'end_turn',
    'stop_sequence' => null,
    'usage'         => ['input_tokens' => 10, 'output_tokens' => 5],
], \JSON_THROW_ON_ERROR);
@fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
fclose($conn);
