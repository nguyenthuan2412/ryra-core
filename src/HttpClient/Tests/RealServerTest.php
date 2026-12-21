<?php

namespace Ryra\Core\HttpClient\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Collection\Collection;
use Ryra\Core\HttpClient\Exception\InvalidUrlException;
use Ryra\Core\HttpClient\Exception\RequestException;
use Ryra\Core\HttpClient\Http;
use Ryra\Core\HttpClient\Response;

/**
 * Runs the client against real Swoole servers (HTTP/1.1, HTTP/2 and HTTPS).
 */
class RealServerTest extends TestCase
{
    /** @var resource[] */
    private static array $servers = [];

    private static int $port;

    /** @var int[] */
    private static array $ports;

    private static string $base;

    private static string $h2;


    private static string $https;

    private static string $file;

    private static string $cert;

    private static string $key;

    public static function setUpBeforeClass(): void
    {
        self::$ports = self::freePorts(3);
        self::$port  = self::$ports[0];
        self::$base  = 'http://127.0.0.1:' . self::$ports[0];
        self::$h2    = 'http://127.0.0.1:' . self::$ports[1];
        self::$https = 'https://127.0.0.1:' . self::$ports[2];

        // Self-signed certificate for the HTTPS server.
        $privateKey = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr        = openssl_csr_new(['commonName' => '127.0.0.1'], $privateKey);
        self::$cert = tempnam(sys_get_temp_dir(), 'crt');
        self::$key  = tempnam(sys_get_temp_dir(), 'key');
        openssl_x509_export_to_file(openssl_csr_sign($csr, null, $privateKey, 1), self::$cert);
        openssl_pkey_export_to_file($privateKey, self::$key);

        foreach (['http1', 'http2', 'https'] as $i => $mode) {
            $port = self::$ports[$i];
            self::$servers[] = proc_open(
                [PHP_BINARY, __DIR__ . '/Fixtures/server.php', (string) $port, $mode, self::$cert, self::$key],
                [],
                $pipes
            );
            self::waitForPort($port);
        }

        self::$file = tempnam(sys_get_temp_dir(), 'http');
        file_put_contents(self::$file, 'hello world');
    }

    public static function tearDownAfterClass(): void
    {
        // SIGTERM lets the Swoole master stop its manager and workers; SIGKILL would orphan them.
        foreach (self::$servers as $server) {
            proc_terminate($server, SIGTERM);
            proc_close($server);
        }
        self::$servers = [];
        unlink(self::$file);
        unlink(self::$cert);
        unlink(self::$key);
    }

    /**
     * Ports the OS reports free. The sockets stay open until all are picked, so no port comes twice.
     */
    private static function freePorts(int $count): array
    {
        $sockets = array_map(static fn () => stream_socket_server('tcp://127.0.0.1:0'), range(1, $count));
        $ports   = array_map(static fn ($s) => (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1), $sockets);
        array_map(fclose(...), $sockets);

        return $ports;
    }

    private static function waitForPort(int $port): void
    {
        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }

        self::fail("Test server on port {$port} did not start.");
    }

    private function co(callable $fn): mixed
    {
        $result = $error = null;
        \Swoole\Coroutine\run(static function () use ($fn, &$result, &$error) {
            try {
                $result = $fn();
            } catch (\Throwable $e) {
                $error = $e;
            }
        });

        if ($error !== null) {
            throw $error;
        }

        return $result;
    }

    // =========================================================================
    // URL building and reuse
    // =========================================================================

    public function test_a_reused_client_does_not_leak_params_into_the_next_request(): void
    {
        $query = $this->co(function () {
            $http = (new Http())->baseUrl(self::$base);
            $http->get('/a', ['x' => 1]);

            return $http->get('/b')->json();
        });

        $this->assertSame('/b', $query['path']);
        $this->assertSame([], $query['query']);
    }

    public function test_a_base_url_without_path_requests_the_root(): void
    {
        $this->assertSame('/', $this->co(fn () => (new Http())->get(self::$base)->json('path')));
    }

    public function test_a_url_without_scheme_is_rejected(): void
    {
        $this->expectException(InvalidUrlException::class);
        $this->co(fn () => (new Http())->get('//127.0.0.1/x'));
    }

    public function test_head_params_go_into_the_query(): void
    {
        $response = $this->co(fn () => (new Http())->head(self::$base . '/x', ['a' => 1]));

        $this->assertSame('{"a":"1"}', $response->header('X-Query'));
    }

    public function test_an_absolute_url_wins_over_the_base_url(): void
    {
        $path = $this->co(fn () => (new Http())->baseUrl('http://127.0.0.1:1')->get(self::$base . '/abs')->json('path'));

        $this->assertSame('/abs', $path);
    }

    public function test_a_query_only_url_is_appended_to_the_base_url(): void
    {
        $json = $this->co(fn () => (new Http())->baseUrl(self::$base . '/list')->get('?page=2')->json());

        $this->assertSame('/list', $json['path']);
        $this->assertSame(['page' => '2'], $json['query']);
    }

    public function test_with_params_url_query_and_get_params_are_merged(): void
    {
        $query = $this->co(fn () => (new Http())->withParams(['p' => 'w'])->get(self::$base . '/q?a=1', ['b' => 2])->json('query'));

        $this->assertSame(['p' => 'w', 'a' => '1', 'b' => '2'], $query);
    }

    public function test_a_url_without_host_is_rejected(): void
    {
        $this->expectException(InvalidUrlException::class);
        $this->co(fn () => (new Http())->get('/no-host'));
    }

    public function test_an_unsupported_scheme_is_rejected(): void
    {
        $this->expectException(InvalidUrlException::class);
        $this->co(fn () => (new Http())->get('ftp://127.0.0.1/file'));
    }

    // =========================================================================
    // Bodies
    // =========================================================================

    public function test_post_sends_json_and_keeps_the_url_query(): void
    {
        $json = $this->co(fn () => (new Http())->post(self::$base . '/p?q=1', new Collection(['a' => 1]))->json());

        $this->assertSame('POST', $json['method']);
        $this->assertSame(['q' => '1'], $json['query']);
        $this->assertSame('{"a":1}', $json['body']);
    }

    public function test_form_body_with_nested_data(): void
    {
        $post = $this->co(fn () => (new Http())->asForm()->put(self::$base . '/p', ['a' => ['b' => 1], 'c' => 'x y'])->json('post'));

        $this->assertSame(['a' => ['b' => '1'], 'c' => 'x y'], $post);
    }

    public function test_multipart_without_files(): void
    {
        $post = $this->co(fn () => (new Http())->asMultipart()->patch(self::$base . '/p', ['k' => 'v'])->json('post'));

        $this->assertSame(['k' => 'v'], $post);
    }

    public function test_multipart_with_file_and_fields(): void
    {
        $json = $this->co(fn () => (new Http())->attach('f', self::$file, 'text/plain', 'u.txt')->post(self::$base . '/p', ['k' => 'v'])->json());

        $this->assertSame(['k' => 'v'], $json['post']);
        $this->assertSame(['u.txt', 'text/plain', 11, 'hello world'], $json['files']['f']);
    }

    public function test_multipart_file_with_offset_and_length(): void
    {
        $files = $this->co(fn () => (new Http())->attach('f', self::$file, 'text/plain', 'u.txt', 2, 3)->post(self::$base . '/p')->json('files'));

        $this->assertSame(['u.txt', 'text/plain', 3, 'llo'], $files['f']);
    }

    public function test_get_and_head_send_no_body(): void
    {
        [$get, $head] = $this->co(fn () => [
            (new Http())->get(self::$base . '/x')->json(),
            (new Http())->head(self::$base . '/x'),
        ]);

        $this->assertSame('GET', $get['method']);
        $this->assertSame('', $get['body']);
        $this->assertSame(200, $head->status());
        $this->assertSame('', $head->body());
    }

    public function test_delete_sends_json_body(): void
    {
        $json = $this->co(fn () => (new Http())->delete(self::$base . '/p', ['id' => 3])->json());

        $this->assertSame(['DELETE', '{"id":3}'], [$json['method'], $json['body']]);
    }

    public function test_no_headers_at_all(): void
    {
        $json = $this->co(fn () => (new Http())->replaceHeaders([])->get(self::$base . '/x')->json('headers'));

        $this->assertArrayNotHasKey('content-type', $json);
    }

    public function test_basic_auth(): void
    {
        $auth = $this->co(fn () => (new Http())->withBasicAuth('u', 'p')->get(self::$base . '/x')->json('headers.authorization'));

        $this->assertSame('Basic ' . base64_encode('u:p'), $auth);
    }

    // =========================================================================
    // Response
    // =========================================================================

    public function test_header_lookup_ignores_case(): void
    {
        $response = $this->co(fn () => (new Http())->get(self::$base . '/header'));

        $this->assertSame('v1', $response->header('X-Custom-Thing'));
        $this->assertSame('v1', $response->header('x-custom-thing'));
        $this->assertNull($response->header('X-Missing'));
    }

    public function test_json_of_a_non_json_body_returns_the_default(): void
    {
        $response = $this->co(fn () => (new Http())->get(self::$base . '/status/200'));

        $this->assertNull($response->json());
        $this->assertSame('def', $response->json('a', 'def'));
        $this->assertNull($response['a']);
        $this->assertFalse(isset($response['a']));
    }

    // =========================================================================
    // Network errors and retry
    // =========================================================================

    public function test_connection_refused_is_a_failure(): void
    {
        $response = $this->co(fn () => (new Http())->connectTimeout(0.5)->get('http://127.0.0.1:1/x'));

        $this->assertSame(-1, $response->status());
        $this->assertTrue($response->failed());
        $this->assertFalse($response->successful());
        $this->assertNotSame('', $response->error());

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('HTTP request failed with status code -1: ');
        $response->throw();
    }

    public function test_timeout_is_a_failure(): void
    {
        $response = $this->co(fn () => (new Http())->timeout(0.2)->get(self::$base . '/slow?s=1'));

        $this->assertSame(-2, $response->status());
        $this->assertTrue($response->failed());
    }

    public function test_an_http_error_has_no_socket_error(): void
    {
        $response = $this->co(fn () => (new Http())->get(self::$base . '/status/404'));

        $this->assertSame('', $response->error());
        $this->expectExceptionMessage('HTTP request returned status code 404.');
        $response->throw();
    }

    public function test_retry_retries_network_errors_with_the_delay(): void
    {
        $elapsed = $this->co(function () {
            $start = microtime(true);
            (new Http())->retry(3, 50)->connectTimeout(0.2)->get('http://127.0.0.1:1/x');

            return microtime(true) - $start;
        });

        $this->assertGreaterThanOrEqual(0.1, $elapsed);
    }

    public function test_retry_gives_up_after_the_last_attempt(): void
    {
        $key = uniqid();
        $response = $this->co(fn () => (new Http())->retry(2)->get(self::$base . "/hits?key={$key}&fail=5"));

        $this->assertSame([503, '2'], [$response->status(), $response->body()]);
    }

    public function test_no_retry_by_default(): void
    {
        $key = uniqid();
        $response = $this->co(fn () => (new Http())->get(self::$base . "/hits?key={$key}&fail=5"));

        $this->assertSame([503, '1'], [$response->status(), $response->body()]);
    }

    public function test_retry_stops_at_the_first_success(): void
    {
        $key = uniqid();
        $response = $this->co(fn () => (new Http())->retry(5)->get(self::$base . "/hits?key={$key}&fail=1"));

        $this->assertSame([200, '2'], [$response->status(), $response->body()]);
    }

    public function test_retry_once_means_a_single_attempt(): void
    {
        $key = uniqid();
        $response = $this->co(fn () => (new Http())->retry(1)->get(self::$base . "/hits?key={$key}&fail=1"));

        $this->assertSame([503, '1'], [$response->status(), $response->body()]);
    }

    // =========================================================================
    // Streaming
    // =========================================================================

    public function test_stream_pushes_every_chunk(): void
    {
        [$status, $body] = $this->co(function () {
            $chunks   = [];
            $response = (new Http())->stream(self::$base . '/stream', function ($data) use (&$chunks) {
                $chunks[] = $data;
            }, [], 'get');

            return [$response->status(), implode('', $chunks)];
        });

        $this->assertSame(200, $status);
        $this->assertSame("chunk1\nchunk2\nchunk3\nchunk4\nchunk5\n", $body);
    }

    public function test_stream_posts_by_default(): void
    {
        $body = $this->co(function () {
            $body = '';
            (new Http())->stream(self::$base . '/echo', function ($data) use (&$body) {
                $body .= $data;
            }, ['a' => 1]);

            return json_decode($body, true);
        });

        $this->assertSame(['POST', '{"a":1}'], [$body['method'], $body['body']]);
    }

    public function test_stream_has_no_timeout_unless_one_is_set(): void
    {
        $configs = new \ReflectionMethod(Http::class, 'buildClientConfigs');
        $handler = fn () => null;

        $this->assertSame(30, $configs->invoke(new Http())['timeout']);
        $this->assertSame(-1, $configs->invoke((new Http())->onChunk($handler))['timeout']);
        $this->assertSame(5.0, $configs->invoke((new Http())->timeout(5)->onChunk($handler))['timeout']);
    }

    public function test_stream_stops_when_the_handler_returns_false(): void
    {
        $calls = $this->co(function () {
            $calls = 0;
            (new Http())->timeout(5)->stream(self::$base . '/stream', function () use (&$calls) {
                $calls++;

                return false;
            }, [], 'GET');

            return $calls;
        });

        $this->assertSame(1, $calls);
    }

    // =========================================================================
    // Redirects
    // =========================================================================

    public function test_redirects_are_not_followed_by_default(): void
    {
        $this->assertSame(302, $this->co(fn () => (new Http())->get(self::$base . '/redirect?to=/x')->status()));
    }

    public function test_a_redirect_without_location_is_returned(): void
    {
        $this->assertSame(302, $this->co(fn () => (new Http())->allowRedirect()->get(self::$base . '/redirect')->status()));
    }

    public function test_a_redirect_to_a_refused_protocol_is_returned(): void
    {
        $status = $this->co(fn () => (new Http())->allowRedirect()->get(self::$base . '/redirect?to=' . urlencode('ftp://x/y'))->status());

        $this->assertSame(302, $status);
    }

    public function test_the_redirect_limit_is_respected(): void
    {
        $chain = '/redirect?to=' . urlencode('/redirect?to=/end');

        [$one, $two] = $this->co(fn () => [
            (new Http())->allowRedirect(1)->get(self::$base . $chain),
            (new Http())->allowRedirect(2)->get(self::$base . $chain),
        ]);

        $this->assertSame(302, $one->status());
        $this->assertSame('/end', $two->json('path'));
    }

    public function test_301_and_302_turn_post_into_get(): void
    {
        [$moved, $found] = $this->co(fn () => [
            (new Http())->allowRedirect()->post(self::$base . '/redirect?code=301&to=/after', ['a' => 1])->json('method'),
            (new Http())->allowRedirect()->post(self::$base . '/redirect?code=302&to=/after', ['a' => 1])->json('method'),
        ]);

        $this->assertSame(['GET', 'GET'], [$moved, $found]);
    }

    public function test_head_params_are_not_added_again_after_a_redirect(): void
    {
        $response = $this->co(fn () => (new Http())->allowRedirect()->head(self::$base . '/redirect', ['code' => 307, 'to' => '/landing']));

        $this->assertSame('[]', $response->header('X-Query'));
    }

    public function test_relative_location_is_resolved_against_the_current_url(): void
    {
        $json = $this->co(fn () => (new Http())->allowRedirect()->get(self::$base . '/dir/page/redirect?to=../other%3Fa%3D1')->json());

        $this->assertSame('/dir/other', $json['path']);
        $this->assertSame(['a' => '1'], $json['query']);
    }

    public function test_get_params_are_not_added_again_after_a_redirect(): void
    {
        $query = $this->co(fn () => (new Http())->allowRedirect()->withParams(['w' => 1])->get(self::$base . '/redirect', ['to' => '/landing'])->json('query'));

        $this->assertSame([], $query);
    }

    public function test_303_turns_post_into_get_without_body(): void
    {
        $json = $this->co(fn () => (new Http())->allowRedirect()->attach('f', self::$file)->post(self::$base . '/redirect?code=303&to=/after', ['a' => 1])->json());

        $this->assertSame(['GET', '', []], [$json['method'], $json['body'], $json['files']]);
    }

    public function test_302_keeps_post_in_strict_mode(): void
    {
        $json = $this->co(fn () => (new Http())->allowRedirect(strict: true)->post(self::$base . '/redirect?to=/after', ['a' => 1])->json());

        $this->assertSame(['POST', '{"a":1}'], [$json['method'], $json['body']]);
    }

    public function test_307_keeps_method_and_body(): void
    {
        $json = $this->co(fn () => (new Http())->allowRedirect()->post(self::$base . '/redirect?code=307&to=/after', ['a' => 1])->json());

        $this->assertSame(['POST', '/after', '{"a":1}'], [$json['method'], $json['path'], $json['body']]);
    }

    public function test_on_redirect_receives_the_response_and_absolute_location(): void
    {
        $seen = $this->co(function () {
            $seen = [];
            (new Http())->onRedirect(function (Response $r, string $location) use (&$seen) {
                $seen[] = [$r->status(), $location];
            })->get(self::$base . '/redirect?to=/x');

            return $seen;
        });

        $this->assertSame([[302, self::$base . '/x']], $seen);
    }

    public function test_credentials_are_kept_on_the_same_origin(): void
    {
        $json = $this->co(fn () => (new Http())->withToken('T')->withHeader('Cookie', 'sid=1')->allowRedirect()->get(self::$base . '/redirect?to=/landing')->json());

        $this->assertSame('Bearer T', $json['headers']['authorization']);
        $this->assertSame(['sid' => '1'], $json['cookie']);
    }

    public function test_credentials_are_dropped_on_a_redirect_to_another_host(): void
    {
        $to      = urlencode('http://localhost:' . self::$port . '/landing');
        $headers = $this->co(fn () => (new Http())
            ->withToken('SECRET')
            ->withHeaders(['Cookie' => 'sid=1', 'Proxy-Authorization' => 'x', 'X-Keep' => 'y'])
            ->allowRedirect()
            ->get(self::$base . "/redirect?to={$to}")
            ->json());

        $this->assertSame([], $headers['cookie']);
        $headers = $headers['headers'];
        $this->assertSame('localhost:' . self::$port, $headers['host']);
        $this->assertArrayNotHasKey('authorization', $headers);
        $this->assertArrayNotHasKey('proxy-authorization', $headers);
        $this->assertSame('y', $headers['x-keep']);
    }

    public function test_basic_auth_is_dropped_on_a_redirect_to_another_host(): void
    {
        $to      = urlencode('http://localhost:' . self::$port . '/landing');
        $headers = $this->co(fn () => (new Http())->withBasicAuth('u', 'p')->allowRedirect()->get(self::$base . "/redirect?to={$to}")->json('headers'));

        $this->assertArrayNotHasKey('authorization', $headers);
    }

    public function test_referer_is_sent_only_for_the_redirect(): void
    {
        [$referer, $next, $baseUrl] = $this->co(function () {
            $http    = (new Http())->baseUrl(self::$base)->allowRedirect(referer: true);
            $referer = $http->get('/redirect?to=/landing')->json('headers.referer');

            return [$referer, $http->get('/next')->json('headers.referer'), $http->baseUrl()];
        });

        $this->assertSame(self::$base . '/redirect?to=/landing', $referer);
        $this->assertNull($next);
        $this->assertSame(self::$base, $baseUrl);
    }

    public function test_no_referer_unless_asked(): void
    {
        $this->assertNull($this->co(fn () => (new Http())->allowRedirect()->get(self::$base . '/redirect?to=/landing')->json('headers.referer')));
    }

    public function test_https_request(): void
    {
        $this->assertSame('/secure', $this->co(fn () => (new Http())->get(self::$https . '/secure')->json('path')));
    }

    public function test_no_referer_when_https_redirects_to_http(): void
    {
        $to = urlencode(self::$base . '/landing');

        [$downgrade, $secure] = $this->co(fn () => [
            (new Http())->allowRedirect(referer: true)->get(self::$https . "/redirect?to={$to}")->json('headers'),
            (new Http())->allowRedirect(referer: true)->get(self::$https . '/redirect?to=/landing')->json('headers'),
        ]);

        $this->assertArrayNotHasKey('referer', $downgrade);
        $this->assertSame(self::$https . '/redirect?to=/landing', $secure['referer']);
    }

    // =========================================================================
    // HTTP/2
    // =========================================================================

    public function test_http2_get(): void
    {
        $response = $this->co(fn () => (new Http())->withVersion(2.0)->get(self::$h2 . '/x?a=1', ['b' => 2]));

        $this->assertSame(200, $response->status());
        $this->assertSame(['a' => '1', 'b' => '2'], $response->json('query'));
        $this->assertSame('application/json', $response->header('Content-Type'));
    }

    public function test_http2_post_json_form_and_multipart(): void
    {
        [$json, $form, $multipart, $file] = $this->co(fn () => [
            (new Http())->withVersion(2.0)->put(self::$h2 . '/p', ['a' => 1])->json('body'),
            (new Http())->withVersion(2.0)->asForm()->patch(self::$h2 . '/p', ['a' => 1])->json('post'),
            (new Http())->withVersion(2.0)->asMultipart()->delete(self::$h2 . '/p', ['k' => 'v'])->json('post'),
            (new Http())->withVersion(2.0)->attach('f', self::$file)->post(self::$h2 . '/p', ['k' => 'v'])->json(),
        ]);

        $this->assertSame('{"a":1}', $json);
        $this->assertSame(['a' => '1'], $form);
        $this->assertSame(['k' => 'v'], $multipart);
        $this->assertSame(['k' => 'v'], $file['post']);
        $this->assertSame([basename(self::$file), 'application/octet-stream', 11, 'hello world'], $file['files']['f']);
    }

    public function test_http2_basic_auth(): void
    {
        $auth = $this->co(fn () => (new Http())->withVersion(2.0)->withBasicAuth('u', 'p')->get(self::$h2 . '/x')->json('headers.authorization'));

        $this->assertSame('Basic ' . base64_encode('u:p'), $auth);
    }

    public function test_http2_network_errors_return_a_failed_response(): void
    {
        // An HTTP/1.1 server does not speak HTTP/2: the connection is reset.
        [$refused, $timeout, $notH2] = $this->co(fn () => [
            (new Http())->withVersion(2.0)->connectTimeout(0.3)->get('http://127.0.0.1:1/x'),
            (new Http())->withVersion(2.0)->timeout(0.2)->get(self::$h2 . '/slow?s=1'),
            (new Http())->withVersion(2.0)->timeout(1)->get(self::$base . '/x'),
        ]);

        $this->assertSame(-1, $refused->status());
        $this->assertSame(-2, $timeout->status());
        $this->assertSame(-3, $notH2->status());
        $this->assertTrue($refused->failed());
        $this->assertSame(['', [], 111], [$refused->body(), $refused->headers(), $refused->getSwooleClient()->errCode]);
        $this->assertNotSame('', $notH2->error());
    }

    public function test_http2_does_not_support_streaming(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Streaming body is not supported on the HTTP/2 client.');
        $this->co(fn () => (new Http())->withVersion(2.0)->stream(self::$h2 . '/stream', fn () => null));
    }

    public function test_service_and_facade(): void
    {
        $instance = new \ReflectionProperty(\Ryra\Core\App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        try {
            $app = \Ryra\Core\App::getInstance();
            (new \Ryra\Core\HttpClient\HttpClientServiceProvider($app))->register();
            $this->assertInstanceOf(Http::class, $app->get('http.client'));
            $this->assertNotSame($app->get('http.client'), $app->get('http.client'));
            $this->assertInstanceOf(Http::class, $app->get(\Ryra\Core\Contracts\HttpClient\Http::class));

            $path = $this->co(fn () => \Ryra\Core\HttpClient\Facade\Http::get(self::$base . '/facade')->json('path'));
            $this->assertSame('/facade', $path);
        } finally {
            $instance->setValue(null, $previous);
        }
    }

    #[DataProvider('invalidOptions')]
    public function test_invalid_options_are_rejected(callable $call): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $call(new Http());
    }

    public static function invalidOptions(): array
    {
        return [
            'timeout'         => [fn (Http $h) => $h->timeout(0)],
            'connect timeout' => [fn (Http $h) => $h->connectTimeout(0)],
            'basic auth'      => [fn (Http $h) => $h->withBasicAuth('', 'p')],
            'version'         => [fn (Http $h) => $h->withVersion(3.0)],
            'base url'        => [fn (Http $h) => $h->baseUrl('/relative')],
        ];
    }

    // =========================================================================
    // Location resolution (RFC 3986 section 5.4)
    // =========================================================================

    #[DataProvider('references')]
    public function test_location_resolution(string $reference, string $expected): void
    {
        $resolve = new \ReflectionMethod(Http::class, 'resolveReference');

        $this->assertSame($expected, $resolve->invoke(null, 'http://a:81/b/c/d;p?q', $reference));
    }

    public static function references(): array
    {
        return [
            ['https://g/x', 'https://g/x'],
            ['//g/x', 'http://g/x'],
            ['g', 'http://a:81/b/c/g'],
            ['./g', 'http://a:81/b/c/g'],
            ['g/', 'http://a:81/b/c/g/'],
            ['/g', 'http://a:81/g'],
            ['?y', 'http://a:81/b/c/d;p?y'],
            ['g?y', 'http://a:81/b/c/g?y'],
            ['g?y?z#s', 'http://a:81/b/c/g?y?z'],
            ['#s', 'http://a:81/b/c/d;p?q'],
            ['', 'http://a:81/b/c/d;p?q'],
            ['.', 'http://a:81/b/c/'],
            ['..', 'http://a:81/b/'],
            ['../g', 'http://a:81/b/g'],
            ['../..', 'http://a:81/'],
            ['../../../g', 'http://a:81/g'],
            ['/./g', 'http://a:81/g'],
            ['/../g', 'http://a:81/g'],
            ['g.', 'http://a:81/b/c/g.'],
            ['g/../h', 'http://a:81/b/c/h'],
        ];
    }

    public function test_location_resolution_against_a_url_without_path(): void
    {
        $resolve = new \ReflectionMethod(Http::class, 'resolveReference');

        $this->assertSame('http://a/g', $resolve->invoke(null, 'http://a', 'g'));
        $this->assertSame('http://a/', $resolve->invoke(null, 'http://a', ''));
    }
}
