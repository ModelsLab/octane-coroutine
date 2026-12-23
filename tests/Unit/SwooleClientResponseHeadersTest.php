<?php

namespace Tests\Unit;

use Laravel\Octane\OctaneResponse;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Swoole\SwooleClient;
use Mockery;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Swoole keeps one value per header name: a second header() call for the same
 * name replaces the first. Sending each value of a repeated header separately
 * therefore delivered only the last one — a response with ten Link values
 * reached the client with one. Repeated values must go out as one
 * comma-separated field line; cookies keep their own path.
 */
class SwooleClientResponseHeadersTest extends TestCase
{
    /**
     * @var list<array{0: string, 1: string}>
     */
    private array $sent = [];

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    private function swooleResponse(): SwooleResponse
    {
        $this->sent = [];

        $swoole = Mockery::mock(SwooleResponse::class);
        $swoole->shouldReceive('header')->andReturnUsing(function (string $name, string $value) {
            $this->sent[] = [$name, $value];

            return true;
        });
        $swoole->shouldReceive('status')->andReturnTrue();
        $swoole->shouldReceive('cookie')->andReturnTrue();
        $swoole->shouldReceive('rawcookie')->andReturnTrue();

        return $swoole;
    }

    /**
     * @return list<string>
     */
    private function sentValues(string $name): array
    {
        return array_values(array_map(
            fn (array $header) => $header[1],
            array_filter($this->sent, fn (array $header) => strcasecmp($header[0], $name) === 0),
        ));
    }

    public function test_repeated_header_values_go_out_as_one_comma_separated_line(): void
    {
        $response = new Response('ok');
        $response->headers->set('Link', '</build/app.css>; rel=preload; as=style');
        $response->headers->set('Link', '</llms.txt>; rel="llms-txt"', false);
        $response->headers->set('Link', '</privacy-policy>; rel="privacy-policy"', false);

        (new SwooleClient)->sendResponseHeaders($response, $this->swooleResponse());

        // One header() call, so Swoole has nothing to overwrite.
        $this->assertSame(
            ['</build/app.css>; rel=preload; as=style, </llms.txt>; rel="llms-txt", </privacy-policy>; rel="privacy-policy"'],
            $this->sentValues('Link'),
        );
    }

    public function test_single_value_headers_are_sent_unchanged(): void
    {
        $response = new Response('ok');
        $response->headers->set('X-Single', 'one');
        $response->headers->set('Cache-Control', 'no-cache, private');

        (new SwooleClient)->sendResponseHeaders($response, $this->swooleResponse());

        $this->assertSame(['one'], $this->sentValues('X-Single'));
        $this->assertSame(['no-cache, private'], $this->sentValues('Cache-Control'));
    }

    public function test_cookies_are_never_joined_into_a_header_line(): void
    {
        $response = new Response('ok');
        $response->headers->setCookie(Cookie::create('a', '1'));
        $response->headers->setCookie(Cookie::create('b', '2'));

        $swoole = $this->swooleResponse();
        (new SwooleClient)->sendResponseHeaders($response, $swoole);

        $this->assertSame([], $this->sentValues('Set-Cookie'));
        $swoole->shouldHaveReceived('cookie')->twice();
    }

    public function test_a_response_closes_its_connection_only_when_the_server_stops_before_the_headers(): void
    {
        $steps = [];

        foreach (['stopping' => true, 'running' => false, 'stops during the body' => null] as $case => $stopping) {
            $swoole = $this->swooleResponse();
            $swoole->shouldReceive('write')->andReturnTrue();
            $swoole->shouldReceive('end')->andReturnUsing(function () use (&$steps, $case) {
                return (bool) ($steps[$case][] = 'end');
            });
            $body = new StreamedResponse(function () use (&$stopping) {
                $stopping = true;
                echo 'data';
            });

            (new SwooleClient)->respond(new RequestContext([
                'swooleResponse' => $swoole,
                'connectionCloser' => function () use (&$stopping, &$steps, $case) {
                    return $stopping ? function () use (&$steps, $case) {
                        $steps[$case][] = 'close';
                    } : null;
                },
            ]), new OctaneResponse($body));

            $steps[$case][] = implode(',', $this->sentValues('Connection'));
        }

        $this->assertSame([
            'stopping' => ['end', 'close', 'close'],
            'running' => ['end', ''],
            'stops during the body' => ['end', ''],
        ], $steps);

        // Other servers do not have it.
        $swoole = $this->swooleResponse();
        $swoole->shouldReceive('end')->once()->andReturnTrue();
        (new SwooleClient)->respond(new RequestContext(['swooleResponse' => $swoole]), new OctaneResponse(new Response));
        $this->assertSame([], $this->sentValues('Connection'));
    }
}
