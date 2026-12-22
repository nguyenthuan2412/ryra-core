<?php

namespace Ryra\Core\HttpClient;

use Ryra\Core\HttpClient\Exception\InvalidUrlException;
use Ryra\Core\Contracts\HttpClient\Response;
use Ryra\Core\Contracts\Pool\PoolOption;
use Ryra\Core\Macro\Macroable;
use Ryra\Core\Pool\Pool;
use Ryra\Core\Pool\PoolOption as PoolOptionValue;
use Ryra\Core\Url\Url;
use Ryra\Core\Collection\Collection;
use Ryra\Core\HttpClient\Response as HttpClientResponse;
use Ryra\Core\Support\Arrayable;
use Swoole\Coroutine\Http\Client;
use Swoole\Coroutine\Http2\Client as Http2Client;

class Http implements \Ryra\Core\Contracts\HttpClient\Http
{
    use Macroable;

    /** errno Swoole reports when a socket read times out (Linux ETIMEDOUT). */
    private const ETIMEDOUT = 110;

    protected array $headers = [
        'Content-Type' => 'application/json'
    ];

    protected array $query = [];

    protected ?string $username = null;

    protected ?string $password = null;

    protected array $configs = [
        'timeout' => 30,
        'connect_timeout' => 5,
        // Swoole does not verify certificates unless asked. The system CA store is used.
        'ssl_verify_peer' => true,
    ];

    /** @var (callable(Response, int): bool)|null */
    protected $retryWhen = null;

    protected float $version = 1.1;

    protected int $maxRetries = 1;

    protected int $retryDelay = 0;

    protected array $files = [];

    protected string $baseUrl = '';

    protected ?RedirectOption $redirectOption = null;

    /**
     * Pools defined with pool(name, configure): shared by every instance of the worker.
     *
     * @var array<string, array{configure: callable, options: PoolOption|array, pool: ?Pool}>
     */
    protected static array $pools = [];

    /** @var array{0: Pool, 1: array}|null The pool of this client and the origin it connects to */
    protected ?array $connectionPool = null;

    /**
     * Handler receives each body piece as soon as the socket reads it (SSE, chunked download).
     *
     * @var (callable(string):void)|null
     */
    protected $chunkHandler = null;

    /**
     * Whether the user has specified the timeout himself or not - used to know if it is allowed
     * remove timeout when streaming or not.
     */
    protected bool $timeoutOverridden = false;

    /**
     * Define a pool:  Http::pool('github', fn (Http $http) => $http->baseUrl('https://api.github.com'), ['max_connections' => 20]);
     * Use it:         Http::pool('github')->get('/users/abc');
     *
     * Each use gives a new client set up by $configure, whose requests to the origin of its
     * baseUrl reuse kept-alive connections. The connections are opened on first use.
     */
    public function pool(string $name, ?callable $configure = null, PoolOption|array $options = []): static
    {
        if ($configure !== null) {
            $previous            = static::$pools[$name]['pool'] ?? null;
            static::$pools[$name] = ['configure' => $configure, 'options' => $options, 'pool' => null];
            $previous?->close();

            return $this;
        }

        $definition = static::$pools[$name] ?? throw new \InvalidArgumentException("HTTP pool [{$name}] is not defined.");

        $http = new static();
        ($definition['configure'])($http);

        if ($http->baseUrl === '') {
            throw new \LogicException("HTTP pool [{$name}] needs a baseUrl.");
        }

        $parsed = Url::parse($http->baseUrl);
        $pool   = static::$pools[$name]['pool'] ??= new Pool(
            new ConnectionFactory($parsed->host(), $parsed->effectivePort(), $parsed->isSecure()),
            $definition['options'] instanceof PoolOption ? $definition['options'] : PoolOptionValue::fromArray($definition['options']),
        );

        $http->connectionPool = [$pool, self::origin($http->baseUrl)];

        return $http;
    }

    public function get(string $url, iterable $params = []): Response
    {
        return $this->sendRequest($url, 'GET', $params);
    }

    /**
     * Register a handler to receive the body piece by piece instead of waiting for a full response.
     * When enabled, the Response returned only status and headers - the body has been pushed
     * qua handler.
     */
    public function onChunk(callable $handler): static
    {
        $this->chunkHandler = $handler;
        return $this;
    }

    /**
     * Send request and read body according to stream. Used for SSE (LLM streaming) or
     * Download large files without keeping the entire content in memory.
     *
     * Note: stream requests do not automatically retry because the fragments have already been pushed.
     */
    public function stream(string $url, callable $handler, iterable $params = [], string $method = 'POST'): Response
    {
        return $this->onChunk($handler)->sendRequest($url, strtoupper($method), $params);
    }

    public function post(string $url, iterable $params = []): Response
    {
        return $this->sendRequest($url, 'POST', $params);
    }

    public function put(string $url, iterable $params = []): Response
    {
        return $this->sendRequest($url, 'PUT', $params);
    }

    public function delete(string $url, iterable $params = []): Response
    {
        return $this->sendRequest($url, 'DELETE', $params);
    }

    public function head(string $url, iterable $params = []): Response
    {
        return $this->sendRequest($url, 'HEAD', $params);
    }

    public function patch(string $url, iterable $params = []): Response
    {
        return $this->sendRequest($url, 'PATCH', $params);
    }

    public function timeout(float $timeout): static
    {
        if ($timeout <= 0) {
            throw new \InvalidArgumentException("Timeout must be greater than 0, {$timeout} given.");
        }
        $this->configs['timeout'] = $timeout;
        $this->timeoutOverridden = true;
        return $this;
    }

    public function baseUrl(?string $url = null): static|string
    {
        if (is_null($url)) {
            return $this->baseUrl;
        }
        $trimmed = rtrim(trim($url), '/');
        if (!Url::parse($trimmed)->isAbsolute()) {
            throw InvalidUrlException::for($url);
        }
        $this->baseUrl = $trimmed;
        return $this;
    }

    public function connectTimeout(float $timeout): static
    {
        if ($timeout <= 0) {
            throw new \InvalidArgumentException("Connect timeout must be greater than 0, {$timeout} given.");
        }
        $this->configs['connect_timeout'] = $timeout;
        return $this;
    }

    public function withBasicAuth(string $username, string $password): static
    {
        if ($username === '') {
            throw new \InvalidArgumentException('Basic auth username cannot be empty.');
        }
        $this->username = $username;
        $this->password = $password;
        return $this;
    }

    public function withHeaders(iterable $headers): static
    {
        foreach ($headers as $key => $value) {
            $this->withHeader($key, $value);
        }
        return $this;
    }

    public function withHeader(string $key, string $value): static
    {
        $this->headers[$key] = $value;
        return $this;
    }

    public function withToken(string $token): static
    {
        return $this->withHeader('Authorization', "Bearer $token");
    }

    public function withApiKey(string $key): static
    {
        return $this->withHeader('X-Api-Key', $key);
    }

    public function asJson(): static
    {
        return $this->withHeader('Content-Type', 'application/json');
    }

    public function asForm(): static
    {
        return $this->withHeader('Content-Type', 'application/x-www-form-urlencoded');
    }

    public function asMultipart(): static
    {
        return $this->withHeader('Content-Type', 'multipart/form-data');
    }

    public function accept(string $type): static
    {
        return $this->withHeader('Accept', $type);
    }

    public function acceptJson(): static
    {
        return $this->accept('application/json');
    }

    public function attach(string $name, string $path, ?string $mimeType = null, ?string $fileName = null, int $offset = 0, int $length = 0): static
    {
        if (isset($this->files[$name])) {
            throw new \LogicException("A file with name \"{$name}\" is already attached.");
        }
        if (!file_exists($path)) {
            throw new \RuntimeException("Attached file not found: \"{$path}\".");
        }
        $this->files[$name] = [
            $path,
            (string) $mimeType,
            (string) $fileName,
            $offset,
            $length
        ];
        return $this->asMultipart();
    }

    public function replaceHeaders(iterable $headers): static
    {
        $this->headers = [];
        return $this->withHeaders($headers);
    }

    public function allowRedirect(
        int $max = 5,
        bool $strict = false,
        bool $referer = false,
        array $protocols = ['http', 'https'],
        bool $trackRedirects = false
    ): static {
        $this->redirectOption = new RedirectOption(
            $max,
            $strict,
            $referer,
            $protocols,
            $trackRedirects
        );
        return $this;
    }

    public function onRedirect(callable $handle): static
    {
        if (is_null($this->redirectOption)) {
            $this->allowRedirect();
        }

        $this->redirectOption->onRedirect = $handle;
        return $this;
    }

    /**
     * Try a failed request again, up to $times attempts in all.
     *
     * By default only what is safe to repeat is retried, so a POST is never sent twice:
     * - connection failed (status -1): nothing was sent, every method is retried;
     * - timeout, reset, 5xx, 408, 429: only GET, HEAD, PUT and DELETE (idempotent, RFC 9110).
     * $when(Response $response, int $attempt): bool replaces this rule; it is asked about failed responses only.
     */
    public function retry(int $times, int $sleepMs = 0, ?callable $when = null): static
    {
        if ($times < 1) {
            throw new \InvalidArgumentException("retry() requires at least 1 attempt, {$times} given.");
        }
        if ($sleepMs < 0) {
            throw new \InvalidArgumentException("Retry delay cannot be negative, {$sleepMs}ms given.");
        }
        $this->maxRetries = $times;
        $this->retryDelay = $sleepMs;
        $this->retryWhen  = $when;
        return $this;
    }

    /**
     * Accept any certificate. Only for development: anyone between you and the server can read
     * and change the traffic.
     */
    public function withoutVerifying(): static
    {
        $this->configs['ssl_verify_peer'] = false;
        return $this;
    }

    /**
     * Trust the certificates signed by this CA (PEM file), instead of the system CA store.
     */
    public function withCaFile(string $path): static
    {
        $this->configs['ssl_cafile'] = $path;
        return $this;
    }

    public function withVersion(float $version): static
    {
        if (!in_array($version, [1.0, 1.1, 2.0], true)) {
            throw new \InvalidArgumentException("Unsupported HTTP version {$version}. Allowed: 1.0, 1.1, 2.");
        }
        $this->version = $version;
        return $this;
    }

    public function withParams(array $params): static
    {
        $this->query = array_merge($this->query, $params);
        return $this;
    }

    protected function buildSwooleClient(string $host, int $port, bool $ssl): Client
    {
        return new Client($host, $port, $ssl);
    }

    /**
     * Attach Swoole's write_func when there is a chunk handler so that the body is pushed out
     * piece by piece instead of storing it all in memory.
     */
    protected function buildClientConfigs(): array
    {
        if (is_null($this->chunkHandler)) {
            return $this->configs;
        }

        $configs = $this->configs;
        $handler = $this->chunkHandler;

        // Handler returns false = caller wants to stop: close connection now so server stops sending
        // (with LLM: stop generating tokens, stop charging) instead of reading until the end.
        // Swoole ignores the callback's return value: only close() stops the transfer.
        $configs['write_func'] = static function ($client, string $data) use ($handler): void {
            if ($handler($data) === false) {
                $client->close();
            }
        };

        // Stream can last for minutes (LLM thinks and generates tokens).
        // If the caller does not specify himself, remove the time limit.
        if (!$this->timeoutOverridden) {
            $configs['timeout'] = -1;
        }

        return $configs;
    }

    protected function sendRequest(string $url, string $method, iterable $params = []): Response
    {
        $params = $params instanceof Arrayable ? $params->toArray() : (new Collection($params))->toArray();

        // Stream request cannot be retried: body fragments have been pushed to the handler,
        // Calling it again will cause the consumer to receive duplicate data.
        if (!is_null($this->chunkHandler)) {
            return $this->followRedirects($url, $method, $params);
        }

        $attempt = 0;
        do {
            $attempt++;

            $response = $this->followRedirects($url, $method, $params);

            if ($attempt >= $this->maxRetries || !$this->shouldRetry($response, $method, $attempt)) {
                return $response;
            }

            if ($this->retryDelay > 0) {
                \Swoole\Coroutine::sleep($this->retryDelay / 1000);
            }
        } while (true);
    }

    private function shouldRetry(Response $response, string $method, int $attempt): bool
    {
        if (!$response->failed()) {
            return false;
        }

        if ($this->retryWhen !== null) {
            return (bool) ($this->retryWhen)($response, $attempt);
        }

        $status = $response->status();

        // The connection could not be opened: the server got nothing.
        if ($status === -1) {
            return true;
        }

        // The server may have done the work already: only repeat what is safe to repeat.
        if (!in_array($method, ['GET', 'HEAD', 'PUT', 'DELETE'], true)) {
            return false;
        }

        return $status < 0 || $status >= 500 || $status === 408 || $status === 429;
    }

    /**
     * Every request works on local copies of the url, query, headers, auth and files, so a
     * redirect or a previous request never leaks into the next one.
     */
    private function followRedirects(string $url, string $method, array $params): Response
    {
        $request = [
            'url'     => $this->resolveUrl($url),
            'method'  => $method,
            'params'  => $params,
            'query'   => $this->query,
            'headers' => $this->headers,
            'auth'    => $this->username !== null ? [$this->username, (string) $this->password] : null,
            'files'   => $this->files,
        ];

        $maxRedirects  = $this->redirectOption?->max ?? 0;
        $redirectCount = 0;

        while (true) {
            $response = $this->doRequest($request);

            if (!$response->redirect() || $redirectCount >= $maxRedirects) {
                return $response;
            }

            $location = $response->header('location');
            if (empty($location)) {
                return $response;
            }

            $location = self::resolveReference($request['url'], $location);
            $scheme   = strtolower((string) parse_url($location, PHP_URL_SCHEME));

            if (!in_array($scheme, $this->redirectOption->protocols, true)) {
                return $response;
            }

            if ($this->redirectOption->onRedirect) {
                ($this->redirectOption->onRedirect)($response, $location);
            }

            // 303 always → GET; 301/302 non-strict → GET; 307/308 always keep method
            $statusCode = $response->status();
            if ($statusCode === 303 || (in_array($statusCode, [301, 302], true) && !$this->redirectOption->strict)) {
                $request['method'] = 'GET';
            }

            // GET/HEAD params already sit in the query of the URL we were sent to.
            if (in_array($request['method'], ['GET', 'HEAD'], true)) {
                $request['params'] = [];
            }

            // Credentials belong to the origin they were given for: never send them to another one.
            if (!self::sameOrigin($request['url'], $location)) {
                $request['auth']    = null;
                $request['headers'] = array_filter(
                    $request['headers'],
                    static fn ($key) => !in_array(strtolower($key), ['authorization', 'proxy-authorization', 'cookie'], true),
                    ARRAY_FILTER_USE_KEY
                );
            }

            if ($this->redirectOption->referer && !(self::isHttps($request['url']) && !self::isHttps($location))) {
                $request['headers']['Referer'] = $request['url'];
            }

            $request['url']   = $location;
            $request['query'] = [];
            $redirectCount++;
        }
    }

    private function resolveUrl(string $url): string
    {
        $url = trim($url);

        if ($this->baseUrl === '' || Url::parse($url)->isAbsolute()) {
            return $url;
        }

        if (str_starts_with($url, '?')) {
            return $this->baseUrl . $url;
        }

        // baseUrl() already strips the trailing slash.
        return $this->baseUrl . '/' . ltrim($url, '/');
    }

    /**
     * Resolve a Location header against the URL that returned it (RFC 3986 section 5.2).
     */
    private static function resolveReference(string $base, string $reference): string
    {
        $reference = trim($reference);
        $reference = explode('#', $reference)[0];

        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $reference)) {
            return $reference;
        }

        $parts  = parse_url($base);
        $scheme = $parts['scheme'];

        if (str_starts_with($reference, '//')) {
            return $scheme . ':' . $reference;
        }

        $authority = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $basePath  = $parts['path'] ?? '';
        $baseQuery = $parts['query'] ?? null;

        [$path, $query] = array_pad(explode('?', $reference, 2), 2, null);

        if ($path === '') {
            $path  = $basePath === '' ? '/' : $basePath;
            $query ??= $baseQuery;
        } elseif (str_starts_with($path, '/')) {
            $path = self::removeDotSegments($path);
        } else {
            $directory = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
            $path      = self::removeDotSegments(($directory === '' ? '/' : $directory) . $path);
        }

        return $authority . $path . ($query !== null ? '?' . $query : '');
    }

    private static function removeDotSegments(string $path): string
    {
        $output = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (count($output) > 1) {
                    array_pop($output);
                }
                continue;
            }
            $output[] = $segment;
        }

        $last = basename($path);
        if ($last === '.' || $last === '..') {
            $output[] = '';
        }

        return implode('/', $output);
    }

    private static function sameOrigin(string $a, string $b): bool
    {
        return self::origin($a) === self::origin($b);
    }

    private static function origin(string $url): array
    {
        $parsed = Url::parse($url);

        return [strtolower((string) $parsed->scheme()), strtolower((string) $parsed->host()), $parsed->effectivePort()];
    }

    private static function isHttps(string $url): bool
    {
        return Url::parse($url)->isSecure();
    }

    /**
     * @param array{url: string, method: string, params: array, query: array, headers: array, auth: ?array, files: array} $request
     */
    private function doRequest(array $request): Response
    {
        ['url' => $fullUrl, 'method' => $method, 'params' => $params, 'headers' => $headers, 'files' => $files] = $request;

        $parsed = Url::parse($fullUrl);

        if (!$parsed->isAbsolute()) {
            throw InvalidUrlException::for($fullUrl);
        }

        $scheme = $parsed->scheme();
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw InvalidUrlException::unsupportedScheme($scheme, $fullUrl);
        }

        $host = $parsed->host();
        $path = $parsed->path() !== '' ? $parsed->path() : '/';

        // The query written in the URL must be kept with all methods.
        $query = array_merge($request['query'], $parsed->query()->toArray());

        if (in_array($method, ['GET', 'HEAD'], true)) {
            $query = array_merge($query, $params);
        }

        $port        = $parsed->effectivePort();
        $ssl         = $parsed->isSecure();
        $queryString = !empty($query) ? '?' . http_build_query($query) : '';
        $hasBody     = in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true);

        // Without ssl_host_name Swoole checks the chain but not that the certificate is for this host.
        $tls = $ssl ? ['ssl_host_name' => $host] : [];

        if ($this->version == 2) {
            if (!is_null($this->chunkHandler)) {
                throw new \RuntimeException('Streaming body is not supported on the HTTP/2 client.');
            }

            return $this->doRequestHttp2($host, $port, $ssl, $method, $path . $queryString, $hasBody, $params, $headers, $request['auth'], $files, $tls);
        }

        // A pool keeps connections to the origin of its baseUrl. Streams are not pooled: Swoole
        // keeps write_func on the client for good.
        $pool = $this->connectionPool !== null
            && is_null($this->chunkHandler)
            && $this->connectionPool[1] === self::origin($fullUrl)
            ? $this->connectionPool[0]
            : null;

        $swooleClient = $pool?->get() ?? $this->buildSwooleClient($host, $port, $ssl);

        try {
            $this->execute($swooleClient, $method, $path . $queryString, $hasBody, $params, $headers, $request['auth'], $files, $tls);
        } finally {
            if ($pool === null || $swooleClient->statusCode < 0) {
                // A pooled client reconnects by itself on its next request.
                $swooleClient->close();
            }

            if ($pool !== null) {
                // The pool gives the client to another coroutine: the response must not read it.
                $response = self::snapshot($swooleClient);
                $pool->release($swooleClient);
            }
        }

        return new HttpClientResponse($response ?? $swooleClient);
    }

    private function execute(
        Client $swooleClient,
        string $method,
        string $path,
        bool $hasBody,
        array $params,
        array $headers,
        ?array $auth,
        array $files,
        array $tls,
    ): void {
        if (!empty($files) && $hasBody) {
            foreach ($files as $name => $file) {
                $swooleClient->addFile($file[0], $name, $file[1], $file[2], $file[3], $file[4]);
            }
            unset($headers['Content-Type']);
        }

        $contentType = $headers['Content-Type'] ?? '';
        if ($hasBody) {
            if (str_contains($contentType, 'application/json')) {
                $swooleClient->setData(json_encode($params));
            } elseif (str_contains($contentType, 'multipart/form-data')) {
                [$body, $boundary] = $this->buildMultipartBody($params, []);
                $headers['Content-Type'] = "multipart/form-data; boundary={$boundary}";
                $swooleClient->setData($body);
            } else {
                $swooleClient->setData($params);
            }
        }

        // A header, not setBasicAuth(): Swoole keeps that one on the client and it cannot be removed.
        if ($auth !== null) {
            $headers['Authorization'] = 'Basic ' . base64_encode("{$auth[0]}:{$auth[1]}");
        }

        $swooleClient->setHeaders($headers);
        $swooleClient->set($this->buildClientConfigs() + $tls);
        $swooleClient->setMethod($method);
        $swooleClient->execute($path);
    }

    private static function snapshot(Client $client): object
    {
        return (object) [
            'statusCode' => $client->statusCode,
            'headers'    => $client->headers ?? [],
            'body'       => $client->body,
            'cookies'            => $client->cookies ?? [],
            'set_cookie_headers' => $client->set_cookie_headers ?? [],
            'errCode'    => $client->errCode,
            'errMsg'     => $client->errMsg,
        ];
    }

    private function doRequestHttp2(
        string $host,
        int $port,
        bool $ssl,
        string $method,
        string $path,
        bool $hasBody,
        array $params,
        array $headers,
        ?array $auth,
        array $files,
        array $tls,
    ): Response {
        $client = new Http2Client($host, $port, $ssl);
        $client->set($this->configs + $tls);

        // Same status codes as the HTTP/1.1 client: -1 connect failed, -2 timed out, -3 reset by server.
        if (!$client->connect()) {
            return self::failedResponse(-1, $client);
        }

        $request         = new \Swoole\Http2\Request();
        $request->method = $method;
        $request->path   = $path;

        if ($auth !== null) {
            $headers['Authorization'] = 'Basic ' . base64_encode("{$auth[0]}:{$auth[1]}");
        }

        if ($hasBody) {
            $contentType = $headers['Content-Type'] ?? '';
            if (!empty($files) || str_contains($contentType, 'multipart/form-data')) {
                [$body, $boundary] = $this->buildMultipartBody($params, $files);
                $headers['Content-Type'] = "multipart/form-data; boundary={$boundary}";
                $request->data           = $body;
            } else {
                $request->data = str_contains($contentType, 'application/json')
                    ? json_encode($params)
                    : http_build_query($params);
            }
        }

        $request->headers = $headers;

        $response = $client->send($request) === false ? false : $client->recv();

        if ($response === false) {
            $failed = self::failedResponse($client->errCode === self::ETIMEDOUT ? -2 : -3, $client);
            $client->close();

            return $failed;
        }

        $client->close();

        return new HttpClientResponse($response);
    }

    private static function failedResponse(int $status, object $client): Response
    {
        return new HttpClientResponse((object) [
            'statusCode' => $status,
            'errCode'    => $client->errCode,
            'errMsg'     => $client->errMsg,
        ]);
    }

    /**
     * Build a multipart/form-data body by hand (Swoole Http2Client does not have addFile()).
     * Returns [body_string, boundary].
     */
    private function buildMultipartBody(array $params, array $files): array
    {
        $boundary = '----SwooleBoundary' . bin2hex(random_bytes(8));
        $body     = '';

        foreach ($params as $name => $value) {
            $body .= "--{$boundary}\r\n";
            $body .= "Content-Disposition: form-data; name=\"{$name}\"\r\n\r\n";
            $body .= "{$value}\r\n";
        }

        foreach ($files as $name => [$path, $mimeType, $fileName, $offset, $length]) {
            $fileName = $fileName !== '' ? $fileName : basename($path);
            $mimeType = $mimeType !== '' ? $mimeType : 'application/octet-stream';
            $content  = file_get_contents($path, false, null, $offset, $length > 0 ? $length : null);

            $body .= "--{$boundary}\r\n";
            $body .= "Content-Disposition: form-data; name=\"{$name}\"; filename=\"{$fileName}\"\r\n";
            $body .= "Content-Type: {$mimeType}\r\n\r\n";
            $body .= $content . "\r\n";
        }

        $body .= "--{$boundary}--\r\n";

        return [$body, $boundary];
    }
}
