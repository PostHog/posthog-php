<?php

require __DIR__ . '/../../vendor/autoload.php';

use PostHog\Client;
use PostHog\HttpClient;
use PostHog\HttpResponse;

$mode = $argv[1];

$httpClient = new class ($mode) extends HttpClient {
    private int $attempts = 0;

    public function __construct(private string $mode)
    {
    }

    public function sendRequest(
        string $path,
        ?string $payload,
        array $extraHeaders = [],
        array $requestOptions = []
    ): HttpResponse {
        $events = array_column(json_decode($payload, true)['batch'], 'event');
        echo implode(',', $events), "\n";

        if (1 === ++$this->attempts) {
            if ('exit' === $this->mode) {
                exit(0);
            }
            if (str_starts_with($this->mode, 'suspend')) {
                Fiber::suspend();
            }
            if ('fatal-in-place' === $this->mode) {
                // Unlike running out of memory, this does not free the variables of flush().
                eval('interface Contract { function run(); } class Broken implements Contract {}');
            }
            if ('user-error' === $this->mode) {
                @trigger_error('fatal user error', E_USER_ERROR);
            }
            ini_set('memory_limit', '16M');
            str_repeat('x', 64 * 1024 * 1024);
        }

        return new HttpResponse('{"status":1}', 200);
    }
};

if ('suspend-user-error' === $mode) {
    // Replaces the error that error_get_last() reports to the shutdown handler of the client.
    register_shutdown_function(static fn () => @file_get_contents(__DIR__ . '/missing'));
}
$client = new Client('test-key', [
    'batch_size' => 100,
    'flush_interval_seconds' => 3600,
    'error_tracking' => ['enabled' => true],
], $httpClient, null, false);
$client->capture(['event' => 'first', 'distinctId' => 'user']);
if ('user-error' === $mode) {
    register_shutdown_function(static fn () => $client->flush());
}
if (str_starts_with($mode, 'suspend')) {
    // In an array, so that PHP destroys the client before the Fiber.
    $fibers = [new Fiber(static fn () => $client->flush())];
    $fibers[0]->start();
    if ('suspend-user-error' === $mode) {
        @trigger_error('fatal user error', E_USER_ERROR);
    }
    exit(0);
}
$client->flush();
