<?php
/*
 * A small ingest for the tests, run with `php -S`. It writes what it received
 * to INGEST_DIR, waits as long as the file `delay` says, and accepts every
 * trace whose header it can read. A header over 1 KB fails the request, as at
 * the real ingest. The file `answer` changes what it says: a status code, or a JSON
 * object with `status` and `statuses` (per position in the request).
 */

$directory = (string) getenv('INGEST_DIR');
$body = (string) file_get_contents('php://input');
$answer = json_decode((string) @file_get_contents($directory . '/answer'), true);

// Like the real ingest: the limit is on the whole body.
if (strlen($body) > 16 * 1024 * 1024) {
    http_response_code(413);
    exit('Payload too large');
}

$offset = 4;
$next = function () use ($body, &$offset): string {
    $length = unpack('N', substr($body, $offset, 4))[1];
    $part = substr($body, $offset + 4, $length);
    if (strlen($part) !== $length) {
        http_response_code(400);
        exit('short part');
    }
    $offset += 4 + $length;

    return $part;
};

$traces = [];
while ($offset < strlen($body)) {
    $json = $next();
    $payload = $next();
    $traces[] = [
        'header' => json_decode($json, true),
        'header_json' => $json,
        'sha1' => sha1($payload),
        'bytes' => strlen($payload),
        'payload' => strlen($payload) < 20000 ? base64_encode($payload) : null,
    ];
}

$name = $directory . '/' . sprintf('request-%.6F-%d', microtime(true), getmypid());
if (file_exists($directory . '/keep-body')) {
    file_put_contents($name . '.bin', $body);
}
file_put_contents($name . '.tmp', json_encode([
    'magic' => substr($body, 0, 4),
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'length' => strlen($body),
    'traces' => $traces,
]));
rename($name . '.tmp', $name . '.json');

usleep(1000 * (int) @file_get_contents($directory . '/delay'));

foreach ($traces as $trace) {
    if (strlen($trace['header_json']) > 1024) {
        http_response_code(400);
        exit('Invalid batch');
    }
}

$status = (int) (is_array($answer) ? ($answer['status'] ?? 200) : ($answer ?? 200));
http_response_code($status);
if ($status !== 200) {
    // What a careless server might echo: it must reach no log.
    exit('jane.doe@example.com');
}

header('Content-Type: application/json');
$results = [];
foreach ($traces as $i => $trace) {
    $given = is_array($answer) ? ($answer['statuses'][$i] ?? 202) : 202;
    if ($trace['header'] === null) {
        $given = 400;
    }
    if ($given !== 0) {
        $results[] = ['id' => $trace['header']['id'] ?? '', 'status' => $given, 'error' => $given === 202 ? null : 'jane.doe@example.com'];
    }
}
echo json_encode(['results' => $results]);
