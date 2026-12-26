<?php

namespace Rhymix\Modules\Hotopay\Tests\Lib;

/**
 * HotoPay - PG사 역할을 하는 로컬 HTTP 서버
 *
 * Copyright (c) Waterticket
 *
 * 별도 프로세스로 실행되는 HTTPS 프록시다. 테스트 프로세스와 워커의 모든 외부 요청을 받아 기록하고, 테스트가 등록한
 * 응답을 돌려준다. 등록하지 않은 요청에는 500으로 응답하고 unexpected로 표시하며, TestCase가 이를 실패로 처리한다.
 *
 * 규칙과 기록은 Runtime의 임시 디렉터리에 파일로 저장하므로 여러 프로세스에서 함께 쓸 수 있다.
 */
class MockPgServer
{
    /** @var ?resource */
    private static $_process = null;

    // ---- 테스트에서 사용하는 함수 ----

    public static function start(): void
    {
        self::reset();
        self::$_process = proc_open([PHP_BINARY, __FILE__], [['pipe', 'r'], ['pipe', 'w'], ['file', Runtime::path('mock.log'), 'a']], $pipes);
        $port = (int)fgets($pipes[1]);
        if (!$port)
        {
            throw new \RuntimeException('목 서버를 시작하지 못했습니다: ' . file_get_contents(Runtime::path('mock.log')));
        }

        // 서버는 표준 입력이 닫히면 끝난다. 이 프로세스가 강제로 종료되어도 서버가 남지 않는다.
        $GLOBALS['__hotopay_mock_pipes__'] = $pipes;
        foreach (['https_proxy', 'http_proxy', 'HTTPS_PROXY', 'HTTP_PROXY', 'ALL_PROXY', 'all_proxy'] as $name)
        {
            putenv($name . '=http://127.0.0.1:' . $port);
        }
        putenv('no_proxy=127.0.0.1,localhost');
        putenv('NO_PROXY=127.0.0.1,localhost');
    }

    /** 등록한 응답과 요청 기록을 지운다. */
    public static function reset(): void
    {
        file_put_contents(Runtime::path('mock_rules.json'), '[]', LOCK_EX);
        file_put_contents(Runtime::path('mock_requests.log'), '', LOCK_EX);
    }

    /**
     * 요청에 대한 응답을 등록한다. 먼저 등록한 규칙이 우선한다.
     *
     * @param string $url "호스트/경로". 쿼리스트링은 비교하지 않는다. #으로 시작하면 정규식이다.
     * @param mixed $body 문자열이 아니면 JSON으로 변환한다.
     * @param array $options times: 응답할 횟수, delay: 응답 전 대기(초), drop: 응답 없이 연결 종료, truncate: 본문을 보내다가 연결 종료
     */
    public static function on(string $method, string $url, int $status = 200, mixed $body = [], array $options = []): void
    {
        $rules = json_decode(file_get_contents(Runtime::path('mock_rules.json')), true);
        $rules[] = $options + [
            'id' => bin2hex(random_bytes(6)),
            'method' => $method,
            'url' => $url,
            'status' => $status,
            'body' => is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE),
        ];
        // 서버가 쓰는 도중의 파일을 읽지 않도록 한 번에 바꾼다.
        file_put_contents(Runtime::path('mock_rules.tmp'), json_encode($rules));
        rename(Runtime::path('mock_rules.tmp'), Runtime::path('mock_rules.json'));
    }

    /**
     * 서버가 받은 요청 목록
     *
     * @return object[] method, url(호스트/경로), query, headers(소문자 이름), body, json, form, unexpected
     */
    public static function requests(string $url = '', string $method = ''): array
    {
        $requests = [];
        foreach (file(Runtime::path('mock_requests.log'), FILE_IGNORE_NEW_LINES) as $line)
        {
            $request = json_decode($line);
            $request->body = base64_decode($request->body);
            $request->headers = (array)$request->headers;
            $request->json = json_decode($request->body);
            parse_str($request->body, $request->form);
            if (($url === '' || self::_isMatched($url, $request->url)) && ($method === '' || $method === $request->method))
            {
                $requests[] = $request;
            }
        }
        return $requests;
    }

    private static function _isMatched(string $pattern, string $url): bool
    {
        return $pattern[0] === '#' ? (bool)preg_match($pattern, $url) : $pattern === $url;
    }

    // ---- 서버 프로세스 ----

    public static function serve(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create([
            'socket' => ['backlog' => 128],
            'ssl' => ['local_cert' => Runtime::path('tls.crt'), 'local_pk' => Runtime::path('tls.key'), 'verify_peer' => false],
        ]));
        echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n";

        /** @var array<int, object{stream: resource, buffer: string, host: string, reply: ?string, sendAt: float}> $clients */
        $clients = [];
        $counts = [];
        while (true)
        {
            $read = [STDIN, $server, ...array_column(array_filter($clients, fn($client) => $client->reply === null), 'stream')];
            $write = $except = null;
            stream_select($read, $write, $except, 0, array_filter($clients, fn($client) => $client->reply !== null) ? 20000 : 500000);

            foreach ($read as $stream)
            {
                if ($stream === STDIN)
                {
                    // 테스트 프로세스가 끝났다.
                    return;
                }
                if ($stream === $server)
                {
                    $client = stream_socket_accept($server, 1);
                    if ($client)
                    {
                        stream_set_blocking($client, false);
                        $clients[(int)$client] = (object)['stream' => $client, 'buffer' => '', 'host' => '', 'reply' => null, 'sendAt' => 0.0];
                    }
                    continue;
                }

                $client = $clients[(int)$stream];
                $isClosed = self::_receive($client);
                if (self::_isComplete($client->buffer))
                {
                    self::_handle($client, $counts);
                }
                elseif ($isClosed)
                {
                    fclose($stream);
                    unset($clients[(int)$stream]);
                }
            }

            foreach ($clients as $id => $client)
            {
                if ($client->reply !== null && microtime(true) >= $client->sendAt)
                {
                    stream_set_blocking($client->stream, true);
                    @fwrite($client->stream, $client->reply);
                    fclose($client->stream);
                    unset($clients[$id]);
                }
            }
        }
    }

    /** 읽을 수 있는 만큼 읽고, CONNECT 요청이면 TLS로 전환한다. 상대가 연결을 끊었으면 true를 반환한다. */
    private static function _receive(object $client): bool
    {
        while (is_string($chunk = @fread($client->stream, 65536)) && $chunk !== '')
        {
            $client->buffer .= $chunk;
        }

        if ($client->host === '' && preg_match('#^CONNECT ([^: ]+):443 HTTP/1\.[01]\r\n.*?\r\n\r\n#s', $client->buffer, $matches))
        {
            $client->host = $matches[1];
            $client->buffer = '';
            stream_set_blocking($client->stream, true);
            stream_set_timeout($client->stream, 5);
            fwrite($client->stream, "HTTP/1.1 200 Connection established\r\n\r\n");
            $isSecure = @stream_socket_enable_crypto($client->stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            stream_set_blocking($client->stream, false);
            return !$isSecure || self::_receive($client);
        }
        return feof($client->stream);
    }

    private static function _isComplete(string $buffer): bool
    {
        $end = strpos($buffer, "\r\n\r\n");
        if ($end === false || str_starts_with($buffer, 'CONNECT '))
        {
            return false;
        }
        $length = preg_match('/^content-length:\s*(\d+)/mi', substr($buffer, 0, $end), $matches) ? (int)$matches[1] : 0;
        return strlen($buffer) >= $end + 4 + $length;
    }

    /** 요청을 기록하고 등록된 응답을 고른다. */
    private static function _handle(object $client, array &$counts): void
    {
        [$head, $body] = explode("\r\n\r\n", $client->buffer, 2);
        $lines = explode("\r\n", $head);
        [$method, $target] = explode(' ', array_shift($lines));
        $headers = [];
        foreach ($lines as $line)
        {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower($name)] = trim($value);
        }

        // 암호화하지 않은 프록시 요청은 전체 주소가 온다.
        if (preg_match('#^http://([^/]+)(/.*)?$#', $target, $matches))
        {
            $client->host = $matches[1];
            $target = $matches[2] ?? '/';
        }
        [$path, $query] = explode('?', $target, 2) + [1 => ''];
        $url = ($client->host ?: ($headers['host'] ?? '')) . $path;

        $rule = null;
        foreach (json_decode(file_get_contents(Runtime::path('mock_rules.json')), true) as $candidate)
        {
            if ($candidate['method'] === $method && self::_isMatched($candidate['url'], $url) && ($counts[$candidate['id']] ?? 0) < ($candidate['times'] ?? PHP_INT_MAX))
            {
                $rule = $candidate;
                $counts[$rule['id']] = ($counts[$rule['id']] ?? 0) + 1;
                break;
            }
        }

        file_put_contents(Runtime::path('mock_requests.log'), json_encode([
            'method' => $method, 'url' => $url, 'query' => $query, 'headers' => $headers, 'body' => base64_encode($body), 'unexpected' => $rule === null,
        ]) . "\n", FILE_APPEND | LOCK_EX);

        $rule ??= ['status' => 500, 'body' => '{"code":"UNEXPECTED_REQUEST","message":"unexpected request"}'];
        $client->sendAt = microtime(true) + ($rule['delay'] ?? 0);
        $client->reply = empty($rule['drop']) ? sprintf("HTTP/1.1 %d Mock\r\nContent-Type: application/json\r\nContent-Length: %d\r\nConnection: close\r\n\r\n%s",
            $rule['status'], strlen($rule['body']) + (empty($rule['truncate']) ? 0 : 100), $rule['body']) : '';
    }
}

// 별도 프로세스로 직접 실행했을 때만 서버를 띄운다.
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__)
{
    require_once __DIR__ . '/Runtime.php';
    MockPgServer::serve();
}
