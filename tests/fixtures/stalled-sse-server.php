<?php
/** Loopback-only SSE fixture: send a chunk, then leave the connection open. */
$mode = $argv[1] ?? '';
if (!in_array($mode, ['thought', 'complete'], true)) { exit(2); }
$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) { exit(3); }
echo stream_socket_get_name($server, false), PHP_EOL;
flush();
$connection = stream_socket_accept($server, 10);
if ($connection === false) { fclose($server); exit(4); }
$contentLength = 0;
while (($line = fgets($connection)) !== false && trim($line) !== '') {
    if (stripos($line, 'Content-Length:') === 0) { $contentLength = (int) substr($line, strlen('Content-Length:')); }
}
if ($contentLength > 0) { stream_get_contents($connection, $contentLength); }
$candidate = ['content' => ['parts' => [$mode === 'thought' ? ['thought' => true, 'text' => 'Fixture thought'] : ['text' => 'Fixture completed answer']]]];
if ($mode === 'complete') { $candidate['finishReason'] = 'STOP'; }
fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n");
fwrite($connection, 'data: ' . json_encode(['candidates' => [$candidate]]) . "\n\n");
fflush($connection);
sleep(30);
fclose($connection);
fclose($server);
