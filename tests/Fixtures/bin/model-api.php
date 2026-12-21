<?php

declare(strict_types=1);

/*
 * A small local HTTP server that plays the hosted or local model API, for the tests of the remote calls.
 * Usage: php model-api.php <log file> <behaviour>[,<behaviour>...]
 * The n-th request gets the n-th behaviour (the last one repeats). Prints its port, then runs until it is killed.
 * Each complete request appends a JSON line to the log: connection number, path, body length.
 *
 * Behaviours: answer | delay:<seconds> (then answer) | silent (never answers) | trickle (headers, then one byte of
 * the body every 0.2 s for 60 s) | cut (headers and a partial body, then hang up) | close (hang up without a byte) |
 * status:<status> (an error body) | redirect:<status>:<port> | large:<bytes> (an answer padded to that size, no Content-Length).
 */
[, $log, $script] = $argv;
$script           = explode(',', $script);

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(\STDERR, "cannot listen: {$error}\n");
    exit(2);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(\STDOUT, substr($name, (int) strrpos($name, ':') + 1) . "\n");
fflush(\STDOUT);

$body = static function (string $path): string {
    $receipt = ['merchant' => ['name' => null, 'tax_id' => null, 'iban' => null, 'email' => null, 'country' => null], 'number' => 'R-1', 'date' => null, 'currency' => null, 'lines' => [], 'taxes' => [], 'tax_total' => null, 'total' => '12.00', 'payment_method' => null];
    $text    = json_encode($receipt, \JSON_THROW_ON_ERROR);

    return json_encode(str_ends_with($path, '/chat/completions')
        ? ['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $text]]]]
        : ['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]], \JSON_THROW_ON_ERROR);
};
$ok = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n";

/** @var array<int, array{stream: resource, in: string, due: float|null, path: string, act: string}> $conns */
$conns    = [];
$accepted = 0;
$served   = 0;
while (true) {
    $read  = [$server, ...array_column($conns, 'stream')];
    $write = $except = null;
    stream_select($read, $write, $except, 0, 50000);
    if (in_array($server, $read, true) && ($stream = stream_socket_accept($server, 0)) !== false) {
        $conns[++$accepted] = ['stream' => $stream, 'in' => '', 'due' => null, 'path' => '', 'act' => ''];
    }
    foreach ($conns as $id => $conn) {
        $stream = $conn['stream'];
        $send   = static function (string $bytes) use ($stream): void {
            while ($bytes !== '' && ($n = @fwrite($stream, $bytes)) !== false && $n > 0) {
                $bytes = substr($bytes, $n);
            }
        };
        if (in_array($stream, $read, true)) {
            $data = fread($stream, 65536);
            if ($data === false || ($data === '' && feof($stream))) {
                fclose($stream);
                unset($conns[$id]);
                continue;
            }
            $conn['in'] .= $data;
        }
        if ($conn['act'] === '' && ($end = strpos($conn['in'], "\r\n\r\n")) !== false) {
            $head   = substr($conn['in'], 0, $end);
            $length = preg_match('/^content-length:\s*(\d+)/mi', $head, $m) === 1 ? (int) $m[1] : 0;
            if (strlen($conn['in']) < $end + 4 + $length) {
                if (stripos($head, "\nexpect: 100-continue") !== false && strlen($conn['in']) === $end + 4) {
                    $send("HTTP/1.1 100 Continue\r\n\r\n");
                }
                $conns[$id] = $conn;
                continue;
            }
            $conn['in']   = substr($conn['in'], $end + 4 + $length);
            $conn['path'] = explode(' ', $head)[1];
            file_put_contents($log, json_encode(['connection' => $id, 'path' => $conn['path'], 'body' => $length], \JSON_THROW_ON_ERROR) . "\n", \FILE_APPEND);
            [$act, $a, $b] = explode(':', $script[min($served++, count($script) - 1)]) + ['', '', ''];
            $answer        = $body($conn['path']);
            $close         = false;
            switch ($act) {
                case 'answer':
                    $send($ok . 'Content-Length: ' . strlen($answer) . "\r\n\r\n" . $answer);
                    break;
                case 'delay':
                    $conn['act'] = 'delay';
                    $conn['due'] = microtime(true) + (float) $a;
                    break;
                case 'trickle':
                    $send($ok . "Content-Length: 300\r\n\r\n");
                    $conn['act'] = 'trickle';
                    $conn['due'] = microtime(true) + 0.2;
                    break;
                case 'cut':
                    $send($ok . 'Content-Length: ' . strlen($answer) . "\r\n\r\n" . substr($answer, 0, 10));
                    $close = true;
                    break;
                case 'status':
                    $send("HTTP/1.1 {$a} Error\r\nContent-Type: application/json\r\nContent-Length: 2\r\n\r\n{}");
                    break;
                case 'redirect':
                    $send("HTTP/1.1 {$a} Moved\r\nLocation: http://127.0.0.1:{$b}/elsewhere\r\nContent-Length: 0\r\n\r\n");
                    break;
                case 'large':
                    $send($ok . "Connection: close\r\n\r\n" . str_repeat(' ', max(0, (int) $a - strlen($answer))) . $answer);
                    $close = true;
                    break;
                case 'close':
                    $close = true;
                    break;
                default:
                    $conn['act'] = 'silent';
            }
            if ($close) {
                fclose($stream);
                unset($conns[$id]);
                continue;
            }
        }
        if ($conn['due'] !== null && $conn['due'] <= microtime(true)) {
            if ($conn['act'] === 'trickle') {
                $send(' ');
                $conn['due'] = microtime(true) + 0.2;
            } else {
                $answer = $body($conn['path']);
                $send($ok . 'Content-Length: ' . strlen($answer) . "\r\n\r\n" . $answer);
                $conn['due'] = null;
                $conn['act'] = '';
            }
        }
        $conns[$id] = $conn;
    }
}
