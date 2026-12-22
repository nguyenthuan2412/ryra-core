<?php

/**
 * Echo server for the HttpClient tests: answers with what it received.
 *
 * Usage: php server.php <port> <mode> [cert key]
 *   mode = http1 | http2 | https (needs cert and key)
 */

[, $port, $mode, $cert, $key] = $argv + [null, 8080, 'http1', null, null];

$server = $mode === 'https'
    ? new Swoole\Http\Server('127.0.0.1', (int) $port, SWOOLE_PROCESS, SWOOLE_SOCK_TCP | SWOOLE_SSL)
    : new Swoole\Http\Server('127.0.0.1', (int) $port);
$server->set([
    'worker_num'          => 1,
    // HTTPS answers HTTP/1.1 and HTTP/2 (ALPN).
    'open_http2_protocol' => $mode !== 'http1',
    'log_level'           => SWOOLE_LOG_ERROR,
    'http_compression'    => false,
] + ($mode === 'https' ? ['ssl_cert_file' => $cert, 'ssl_key_file' => $key] : []));

$hits = [];

$server->on('request', static function ($req, $res) use (&$hits) {
    $path = $req->server['request_uri'];

    // Seen by HEAD requests too, which get no body.
    $res->header('X-Query', json_encode($req->get ?? []));
    // Which connection carried the request.
    $res->header('X-Fd', (string) $req->fd);

    if ($path === '/setcookie') {
        $res->cookie('sid', 'secret');
    }

    if ($path === '/close') {
        $res->header('Connection', 'close');
    }

    // /hits?key=k counts the calls for k; with fail=N the first N calls answer 503 (or code=...).
    if ($path === '/hits') {
        $key        = $req->get['key'];
        $hits[$key] = ($hits[$key] ?? 0) + 1;
        $res->status($hits[$key] <= (int) ($req->get['fail'] ?? 0) ? (int) ($req->get['code'] ?? 503) : 200);
        $res->end((string) $hits[$key]);

        return;
    }

    if (preg_match('#^/status/(\d+)#', $path, $m)) {
        $res->status((int) $m[1]);
        $res->end("status {$m[1]}");

        return;
    }

    if (str_ends_with($path, '/redirect')) {
        $res->status((int) ($req->get['code'] ?? 302));
        if (isset($req->get['to'])) {
            $res->header('Location', $req->get['to']);
        }
        $res->end();

        return;
    }

    if ($path === '/slow') {
        Swoole\Coroutine::sleep((float) ($req->get['s'] ?? 2));
        $res->end('slow');

        return;
    }

    if ($path === '/stream') {
        foreach (range(1, 5) as $i) {
            $res->write("chunk{$i}\n");
            Swoole\Coroutine::sleep(0.02);
        }
        $res->end();

        return;
    }

    if ($path === '/header') {
        $res->header('X-Custom-Thing', 'v1');
        $res->end('{}');

        return;
    }

    $res->header('Content-Type', 'application/json');
    $res->end(json_encode([
        'method'  => $req->server['request_method'],
        'path'    => $path,
        'query'   => $req->get ?? [],
        'headers' => $req->header,
        'cookie'  => $req->cookie ?? [],
        'body'    => $req->rawContent(),
        'post'    => $req->post ?? [],
        'files'   => array_map(
            static fn ($f) => [$f['name'], $f['type'], $f['size'], file_get_contents($f['tmp_name'])],
            $req->files ?? []
        ),
    ]));
});

$server->start();
