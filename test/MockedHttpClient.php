<?php

namespace PostHog\Test;

use Closure;
use PostHog\HttpResponse;
use PostHog\Test\Assets\MockedResponses;

class MockedHttpClient extends \PostHog\HttpClient
{
    public $calls;

    private $flagEndpointResponse;
    private $flagsEndpointResponse;
    private $flagEndpointEtag;
    private $flagEndpointResponseCode;

    /** @var array|null Queue of responses for sequential calls */
    private $flagEndpointResponseQueue;

    /** @var int Response code for /flags/ endpoint (for error simulation) */
    private $flagsEndpointResponseCode;

    /** @var int Curl error number for /flags/ endpoint (for error simulation) */
    private $flagsEndpointCurlErrno;

    /** @var array|null Queue of responses for sequential /flags/ calls */
    private $flagsEndpointResponseQueue;

    private $batchEndpointResponse;
    private $batchEndpointResponseCode;
    private $batchEndpointCurlErrno;
    private $remoteConfigEndpointResponse;
    private $remoteConfigEndpointResponseCode;
    private $remoteConfigEndpointCurlErrno;

    public function __construct(
        string $host,
        bool $useSsl = true,
        int $maximumBackoffDuration = 10000,
        bool $compressRequests = false,
        bool $debug = false,
        ?Closure $errorHandler = null,
        int $curlTimeoutMilliseconds = 750,
        array $flagEndpointResponse = [],
        array|string $flagsEndpointResponse = [],
        ?string $flagEndpointEtag = null,
        int $flagEndpointResponseCode = 200,
        int $flagsEndpointResponseCode = 200,
        int $flagsEndpointCurlErrno = 0,
        $batchEndpointResponse = '{"status":1}',
        int $batchEndpointResponseCode = 200,
        int $batchEndpointCurlErrno = 0,
        $remoteConfigEndpointResponse = '{}',
        int $remoteConfigEndpointResponseCode = 200,
        int $remoteConfigEndpointCurlErrno = 0
    ) {
        parent::__construct(
            $host,
            $useSsl,
            $maximumBackoffDuration,
            $compressRequests,
            $debug,
            $errorHandler,
            $curlTimeoutMilliseconds
        );
        $this->flagEndpointResponse = $flagEndpointResponse;
        $this->flagsEndpointResponse = !empty($flagsEndpointResponse)
            ? $flagsEndpointResponse
            : MockedResponses::FLAGS_REQUEST;
        $this->flagEndpointEtag = $flagEndpointEtag;
        $this->flagEndpointResponseCode = $flagEndpointResponseCode;
        $this->flagEndpointResponseQueue = null;
        $this->flagsEndpointResponseCode = $flagsEndpointResponseCode;
        $this->flagsEndpointCurlErrno = $flagsEndpointCurlErrno;
        $this->flagsEndpointResponseQueue = null;
        $this->batchEndpointResponse = $batchEndpointResponse;
        $this->batchEndpointResponseCode = $batchEndpointResponseCode;
        $this->batchEndpointCurlErrno = $batchEndpointCurlErrno;
        $this->remoteConfigEndpointResponse = $remoteConfigEndpointResponse;
        $this->remoteConfigEndpointResponseCode = $remoteConfigEndpointResponseCode;
        $this->remoteConfigEndpointCurlErrno = $remoteConfigEndpointCurlErrno;
    }

    /**
     * Set a queue of responses for the local_evaluation endpoint
     * Each call will consume the next response in the queue
     *
     * @param array $responses Array of ['response' => array, 'etag' => string|null, 'responseCode' => int]
     */
    public function setFlagEndpointResponseQueue(array $responses): void
    {
        $this->flagEndpointResponseQueue = $responses;
    }

    /**
     * Set a queue of responses for the /flags/ endpoint.
     * Each call will consume the next response in the queue.
     *
     * @param array $responses Array of ['response' => array, 'responseCode' => int, 'curlErrno' => int]
     */
    public function setFlagsEndpointResponseQueue(array $responses): void
    {
        $this->flagsEndpointResponseQueue = $responses;
    }

    // phpcs:ignore Generic.Files.LineLength.TooLong
    public function sendRequest(string $path, ?string $payload, array $extraHeaders = [], array $requestOptions = []): HttpResponse
    {
        if (!isset($this->calls)) {
            $this->calls = [];
        }
        array_push($this->calls, array(
            "path" => $path,
            "payload" => $payload,
            "extraHeaders" => $extraHeaders,
            "requestOptions" => $requestOptions,
        ));

        // Local evaluation endpoint: /flags/definitions?...
        if (str_starts_with($path, "/flags/definitions")) {
            // Check if we have a response queue
            if ($this->flagEndpointResponseQueue !== null && !empty($this->flagEndpointResponseQueue)) {
                $nextResponse = array_shift($this->flagEndpointResponseQueue);
                $response = $nextResponse['response'] ?? [];
                $etag = $nextResponse['etag'] ?? null;
                $responseCode = $nextResponse['responseCode'] ?? 200;

                // Handle 304 Not Modified - return empty body
                if ($responseCode === 304) {
                    return new HttpResponse('', $responseCode, $etag);
                }

                return new HttpResponse(json_encode($response), $responseCode, $etag);
            }

            // Handle 304 Not Modified - return empty body
            if ($this->flagEndpointResponseCode === 304) {
                return new HttpResponse('', 304, $this->flagEndpointEtag);
            }

            return new HttpResponse(
                json_encode($this->flagEndpointResponse),
                $this->flagEndpointResponseCode,
                $this->flagEndpointEtag
            );
        }

        // Decide endpoint: /flags/?v=4
        if (str_starts_with($path, "/flags/?")) {
            if ($this->flagsEndpointResponseQueue !== null && !empty($this->flagsEndpointResponseQueue)) {
                $nextResponse = array_shift($this->flagsEndpointResponseQueue);
                $response = $nextResponse['response'] ?? [];
                $responseCode = $nextResponse['responseCode'] ?? 200;
                $curlErrno = $nextResponse['curlErrno'] ?? 0;

                return new HttpResponse(json_encode($response), $responseCode, null, $curlErrno);
            }

            return new HttpResponse(
                // A string is sent as is, for JSON that a PHP array cannot express.
                is_string($this->flagsEndpointResponse)
                    ? $this->flagsEndpointResponse
                    : json_encode($this->flagsEndpointResponse),
                $this->flagsEndpointResponseCode,
                null,
                $this->flagsEndpointCurlErrno
            );
        }

        if ($path === "/batch/") {
            return new HttpResponse(
                $this->batchEndpointResponse,
                $this->batchEndpointResponseCode,
                null,
                $this->batchEndpointCurlErrno
            );
        }

        if (str_starts_with($path, "/api/projects/@current/feature_flags/")) {
            return new HttpResponse(
                $this->remoteConfigEndpointResponse,
                $this->remoteConfigEndpointResponseCode,
                null,
                $this->remoteConfigEndpointCurlErrno
            );
        }

        throw new \LogicException('Unexpected HTTP request in test: ' . $path);
    }
}
