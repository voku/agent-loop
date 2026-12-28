<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\ExternalIssue;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\ExternalIssue\CurlTrackerHttp;
use voku\AgentLoop\ExternalIssue\TrackerRequestFailed;

/** Runs against PHP's built-in web server, which answers with the request it received. */
#[RequiresPhpExtension('curl')]
final class CurlTrackerHttpTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    private static string $router = '';

    private static string $address = '';

    public static function setUpBeforeClass(): void
    {
        self::$router = (string) tempnam(sys_get_temp_dir(), 'agent_loop_http_');
        file_put_contents(self::$router, <<<'PHP'
            <?php
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            match ($path) {
                '/files/redirect' => header('Location: /files/echo', true, 302),
                '/files/escape' => header('Location: /private/echo?jwt=SECRET', true, 302),
                '/files/loop' => header('Location: /files/loop', true, 302),
                '/files/other-origin' => header('Location: http://localhost:' . $_SERVER['SERVER_PORT'] . '/files/echo', true, 302),
                '/files/denied' => http_response_code(403),
                '/files/large' => print(str_repeat('x', 100000)),
                default => print(json_encode([$path, $_SERVER['HTTP_AUTHORIZATION'] ?? null, file_get_contents('php://input')])),
            };
            PHP);
        // Between choosing a free port and binding it, a parallel test process can take it: then use another one.
        for ($start = 0; $start < 5; ++$start) {
            if (self::startServer()) {
                return;
            }
        }
        self::fail('The test web server did not start.');
    }

    private static function startServer(): bool
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        self::$address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $pipes = [];
        $server = proc_open([PHP_BINARY, '-n', '-S', self::$address, self::$router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        self::$server = $server;
        $context = stream_context_create(['http' => ['timeout' => 1.0]]);
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            // A real answer, because a bare connection to a free local port can connect to itself.
            $answer = @file_get_contents('http://' . self::$address . '/ready', false, $context);
            if (!proc_get_status($server)['running']) {
                break;
            }
            if ($answer !== false) {
                return true;
            }
            usleep(50_000);
        }
        proc_terminate($server);
        proc_close($server);
        self::$server = null;

        return false;
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        unlink(self::$router);
    }

    public function testItSendsTheCredentialAndFollowsAnApprovedRedirect(): void
    {
        self::assertSame('["\/files\/echo","Bearer T",""]', $this->read('/files/echo'));
        self::assertSame('["\/files\/echo","Bearer T",""]', $this->read('/files/redirect'));
        self::assertSame('["\/files\/echo","Bearer T","{}"]', $this->read('/files/echo', jsonBody: '{}'));
    }

    public function testACredentialIsNotSentToAnotherOrigin(): void
    {
        self::assertSame('["\/files\/echo",null,""]', $this->read('/files/other-origin'));
    }

    #[DataProvider('refusals')]
    public function testARefusalIsClearAndNamesNoQueryString(string $path, ?int $status, string $message): void
    {
        try {
            $this->read($path);
            self::fail('The request must be refused.');
        } catch (TrackerRequestFailed $exception) {
            self::assertSame($status, $exception->httpStatus);
            self::assertStringContainsString($message, $exception->getMessage());
            self::assertStringNotContainsString('SECRET', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string, int|null, string}> */
    public static function refusals(): iterable
    {
        yield 'address outside the approved prefix' => ['/private/echo?jwt=SECRET', null, 'not an approved tracker address'];
        yield 'dot segments' => ['/files/../private/echo', null, 'not an approved tracker address'];
        yield 'encoded dot segments' => ['/files/%2E%2e/private/echo', null, 'not an approved tracker address'];
        yield 'redirect outside the approved prefix' => ['/files/escape', null, 'not an approved tracker address'];
        yield 'endless redirect' => ['/files/loop', null, 'Too many redirects'];
        yield 'forbidden' => ['/files/denied?jwt=SECRET', 403, 'HTTP 403'];
        yield 'too large' => ['/files/large', null, 'larger than the limit'];
    }

    private function read(string $path, ?string $jsonBody = null): string
    {
        $port = substr((string) strrchr(self::$address, ':'), 1);

        return (new CurlTrackerHttp())->read(
            'http://' . self::$address . $path,
            ['http://' . self::$address . '/files/', 'http://localhost:' . $port . '/files/'],
            50_000,
            'Bearer T',
            $jsonBody,
        );
    }
}
