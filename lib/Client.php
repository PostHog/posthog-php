<?php

namespace PostHog;

use Exception;
use InvalidArgumentException;
use PostHog\Consumer\File;
use PostHog\Consumer\ForkCurl;
use PostHog\Consumer\LibCurl;
use PostHog\Consumer\NoOp;
use PostHog\Consumer\Socket;
use PostHog\Internal\KnownAbsentKeys;
use Symfony\Component\Clock\Clock;
use Throwable;

/**
 * PostHog PHP SDK client for event capture, user identification, feature flags, and error tracking.
 */
class Client implements FeatureFlagEvaluationsHost
{
    private const SIZE_LIMIT = 50_000;

    private const ENV_RELEASE_ID = "POSTHOG_RELEASE_ID";

    /**
     * Delay before the first retry of a flag evaluation request, doubling for each later retry
     * and capped by `maximum_backoff_duration`. The flag evaluation retry policy fixes this
     * schedule at 300ms, then 600ms, so a transient failure does not retry into the same outage.
     */
    private const FLAGS_RETRY_INITIAL_BACKOFF_MS = 300;

    /**
     * Allowlist of event properties kept when a $feature_flag_called event is minimized. When the
     * server-controlled minimal_flag_called_events gate is on and the flag reports
     * has_experiment=false, every property outside this list is stripped — including request
     * context properties and SDK consumer metadata.
     *
     * Keep in sync with the $feature_flag_* properties built in doGetFeatureFlagResult() and
     * FeatureFlagEvaluations::recordAccess(). A new flag-eval property added there but omitted
     * here is silently stripped from minimized events.
     *
     * The session-attribution entries are kept because web analytics reads a session's initial
     * attribution from the first event in that session, and a minimized event can be that first
     * event — stripping them would null out attribution for the whole session. Full $referrer
     * stays out; only $referring_domain and the bare campaign/click-id keys survive. The
     * campaign/click-id keys mirror posthog-js MINIMAL_FLAG_CALLED_EVENT_CAMPAIGN_PROPERTIES.
     */
    private const MINIMAL_FLAG_CALLED_EVENT_PROPERTIES = [
        '$feature_flag' => true,
        '$feature_flag_response' => true,
        '$feature_flag_has_experiment' => true,
        '$feature_flag_id' => true,
        '$feature_flag_version' => true,
        '$feature_flag_reason' => true,
        '$feature_flag_request_id' => true,
        '$feature_flag_evaluated_at' => true,
        '$feature_flag_error' => true,
        'locally_evaluated' => true,
        '$groups' => true,
        '$process_person_profile' => true,
        '$session_id' => true,
        '$lib' => true,
        '$lib_version' => true,
        '$is_server' => true,
        '$geoip_disable' => true,
        '$release_id' => true,
        '$referring_domain' => true,
        'utm_source' => true,
        'utm_medium' => true,
        'utm_campaign' => true,
        'utm_content' => true,
        'utm_term' => true,
        'gad_source' => true,
        'mc_cid' => true,
        'gclid' => true,
        'gclsrc' => true,
        'dclid' => true,
        'gbraid' => true,
        'wbraid' => true,
        'fbclid' => true,
        'msclkid' => true,
        'twclid' => true,
        'li_fat_id' => true,
        'igshid' => true,
        'ttclid' => true,
        'rdt_cid' => true,
        'epik' => true,
        'qclid' => true,
        'sccid' => true,
        'oppref' => true,
        'irclid' => true,
        '_kx' => true,
    ];

    private const CONSUMERS = [
        "socket" => Socket::class,
        "file" => File::class,
        "fork_curl" => ForkCurl::class,
        "lib_curl" => LibCurl::class,
        "noop" => NoOp::class,
    ];


    /**
     * @var string
     */
    private $apiKey;

    /**
     * Credential for local feature flag evaluation and remote config.
     *
     * Holds the resolved credential from the $secretKey constructor argument, falling back to the
     * deprecated $personalAPIKey argument. Accepts a Personal API Key (`phx_...`) or a Project
     * Secret API Key (`phs_...`). Null when neither is provided.
     *
     * @var string|null
     */
    private $secretKey;

    /**
     * @deprecated Use {@see $secretKey} instead. Kept as a mirror of the resolved credential so
     * existing reads keep working.
     *
     * @var string|null
     */
    private $personalAPIKey;

    /**
     * Feature flag request timeout in milliseconds. Defaults to 3000ms.
     *
     * @var integer
     */
    private $featureFlagsRequestTimeout;

    /**
     * Maximum number of retries for /flags/?v=2 transient network errors.
     * Defaults to 1. Set to 0 to disable feature flag request retries.
     *
     * @var integer
     */
    private $featureFlagRequestMaxRetries;

    /**
     * Maximum retry backoff duration in milliseconds. Defaults to 10000ms.
     * Retry backoff starts at 100ms for ingestion requests and at
     * FLAGS_RETRY_INITIAL_BACKOFF_MS for flag evaluation requests, doubling
     * until capped by this value.
     *
     * @var integer
     */
    private $maximumBackoffDurationMs;

    /**
     * Consumer object handles queueing and bundling requests to PostHog.
     *
     * @var Consumer
     */
    protected $consumer;

    /**
     * @var HttpClient
     */
    public $httpClient;

    /**
     * @var array
     */
    public $featureFlags;

    /**
     * @var array
     */
    public $groupTypeMapping;

    /**
     * @var array
     */
    public $cohorts;

    /**
     * @var array
     */
    public $featureFlagsByKey;

    /** @var mixed Matching selector from the current definition set; missing defaults to legacy. */
    private $propertyMatchingVersion = 1;

    /**
     * @var SizeLimitedHash
     */
    public $distinctIdsFeatureFlagsReported;

    /**
     * @var string|null Cached ETag for feature flag definitions
     */
    private $flagsEtag;

    /**
     * @var bool Whether flag definitions have been loaded successfully at least once.
     */
    private $flagDefinitionsLoaded;

    /**
     * Server-controlled gate for minimal $feature_flag_called events, read from the top-level
     * minimalFlagCalledEvents field of /flags responses and the minimal_flag_called_events field
     * of the flag definitions payload. Absence of the field means off.
     *
     * @var bool
     */
    private $minimalFlagCalledEvents;

    /**
     * @var FlagDefinitionCacheProvider|null External shared cache provider for flag definitions.
     */
    private $flagDefinitionCacheProvider;

    /**
     * @var bool Whether the external flag definition cache provider has been shut down.
     */
    private $flagDefinitionCacheProviderShutdown;

    /**
     * @var bool Whether client shutdown has already run.
     */
    private $shutdownComplete;

    /**
     * Release id from POSTHOG_RELEASE_ID, sent as $release_id on every event. A PHP app has no
     * bundle to inject a release into, so a deploy step creates the release with
     * `posthog-cli release resolve` and starts the app with the printed id in the environment.
     *
     * @var string|null
     */
    private ?string $releaseId;

    /**
     * @var bool
     */
    private $debug;

    /**
     * @var array<string, mixed>
     */
    private $options;

    /**
     * @var bool
     */
    private $enabled;

    private bool $disabled;

    private bool $initialFlagLoadPending = false;

    /**
     * @var array<string, bool>
     */
    private array $missingDistinctIdWarnings = [];

    /**
     * Definition fingerprint per flag key already warned about as never locally resolvable.
     *
     * @var array<string, string>
     */
    private array $warnedUnresolvableFlags = [];

    /**
     * Create a new PostHog client with your project's API key.
     *
     * @param string|null $apiKey Your project token. When omitted or empty, the client is disabled
     *     and uses the noop consumer.
     * Set `disabled` to true to build a client that sends nothing, for example in tests. See
     * setDisabled() to change this while the process runs.
     * When POSTHOG_RELEASE_ID is set at construction, its value is sent as $release_id on every
     * event unless the event already carries one.
     * Time-based options use milliseconds unless the option name says otherwise:
     * `timeout` defaults to 10000ms, `feature_flag_request_timeout_ms` defaults to 3000ms,
     * and `maximum_backoff_duration` defaults to 10000ms for retry backoff. Retry backoff starts
     * at 100ms for ingestion requests and at 300ms for flag evaluation requests, doubling until
     * capped by `maximum_backoff_duration`. `max_queue_size` defaults
     * to 10000 events, `batch_size` defaults to 100 events, and `flush_interval_seconds` defaults
     * to 5 seconds. The interval is checked when another event is enqueued because PHP has no
     * portable in-process background timer. For the socket consumer, `timeout` is passed to
     * pfsockopen() and is in seconds. `http_timeout_ms` independently controls SDK HTTP requests,
     * including local flag-definition fetches. It defaults to 10000ms with the socket consumer,
     * or inherits `timeout` for other consumers. Direct flag evaluation requests instead use
     * `feature_flag_request_timeout_ms`.
     *
     * Feature flag requests to `/flags/?v=2` retry transient curl/network errors and HTTP 502/504.
     * `feature_flag_request_max_retries` defaults to 1; set it to 0 to disable these retries.
     * `disableGeoip` defaults to false for compatibility with existing releases. It applies to events
     * and remote flag evaluation. Per-call options override this setting; false allows GeoIP enrichment.
     *
     * Transactional email ({@see emails()}) uses `app_host`, `email_request_timeout_ms` (default 15000),
     * `email_request_max_retries` (default 2) and `migrated_from`.
     *
     * @param array{
     *     host?: string,
     *     app_host?: string,
     *     email_request_timeout_ms?: int,
     *     email_request_max_retries?: int,
     *     migrated_from?: string,
     *     ssl?: bool,
     *     timeout?: int|float,
     *     http_timeout_ms?: int|float,
     *     verify_batch_events_request?: bool,
     *     feature_flag_request_timeout_ms?: int,
     *     feature_flag_request_max_retries?: int,
     *     maximum_backoff_duration?: int,
     *     consumer?: 'socket'|'file'|'fork_curl'|'lib_curl'|'noop',
     *     debug?: bool,
     *     disabled?: bool,
     *     disableGeoip?: bool,
     *     max_queue_size?: int,
     *     batch_size?: int,
     *     flush_interval_seconds?: int|float,
     *     compress_request?: bool|string,
     *     error_handler?: callable,
     *     before_send?: callable(array<string, mixed>): (array<string, mixed>|null),
     *     filename?: string,
     *     is_server?: bool,
     *     flag_definition_cache_provider?: FlagDefinitionCacheProvider,
     *     error_tracking?: array{
     *         enabled?: bool,
     *         capture_errors?: bool,
     *         excluded_exceptions?: list<class-string>,
     *         max_frames?: int,
     *         context_provider?: callable
     *     }
     * } $options Client and consumer configuration options.
     * @param HttpClient|null $httpClient Custom HTTP client, primarily for tests and advanced integrations.
     * @param string|null $personalAPIKey Deprecated: use $secretKey instead. Kept as a
     *     backwards-compatible alias for $secretKey.
     * @param bool $loadFeatureFlags Whether to load local feature flag definitions during construction
     *     from a configured cache provider or the PostHog API.
     * @param string|null $secretKey Credential for fetching local feature flag definitions and remote config.
     *     Accepts either a Personal API Key (`phx_...`) or a Project Secret API Key (`phs_...`).
     *     Defaults to null. When both $secretKey and $personalAPIKey are provided, $secretKey wins.
     *     Transactional email needs a Project Secret API Key.
     */
    public function __construct(
        ?string $apiKey = null,
        array $options = [],
        ?HttpClient $httpClient = null,
        ?string $personalAPIKey = null,
        bool $loadFeatureFlags = true,
        ?string $secretKey = null,
    ) {
        $this->apiKey = StringNormalizer::normalizeOptional($apiKey) ?? '';
        $this->enabled = $this->apiKey !== '';
        $this->disabled = (bool) ($options['disabled'] ?? false);
        $this->secretKey = StringNormalizer::normalizeOptional($secretKey ?? $personalAPIKey);
        $this->personalAPIKey = $this->secretKey;
        $this->options = $options;
        // Keep the current default for compatibility; ideally flip to true in the next major release.
        $this->options['disableGeoip'] = $options['disableGeoip'] ?? false;
        $this->debug = $options["debug"] ?? false;
        $this->flagDefinitionCacheProvider = self::normalizeFlagDefinitionCacheProvider(
            $options['flag_definition_cache_provider'] ?? null
        );
        $this->flagDefinitionCacheProviderShutdown = false;
        $this->shutdownComplete = false;
        $this->releaseId = StringNormalizer::normalizeOptional($this->releaseId());
        // Consumers read these keys for the User-Agent; always overwrite caller-supplied values.
        $this->options['library_name'] = $this->libraryName();
        $this->options['library_version'] = $this->libraryVersion();
        $this->options['host'] = StringNormalizer::normalizeHost($options['host'] ?? null);
        if (!$this->enabled) {
            if (($this->options['consumer'] ?? null) !== 'noop') {
                error_log('[PostHog][Client] apiKey is empty after trimming whitespace; check your project API key');
            }
            $this->options['consumer'] = 'noop';
        }
        $Consumer = self::CONSUMERS[$this->options["consumer"] ?? "lib_curl"];
        $this->consumer = new $Consumer($this->apiKey, $this->options, $httpClient);
        $this->maximumBackoffDurationMs = (int) ($options['maximum_backoff_duration'] ?? 10000);
        $httpTimeoutMilliseconds = $options['http_timeout_ms']
            ?? (($this->options['consumer'] ?? null) === 'socket' ? 10000 : ($options['timeout'] ?? 10000));
        $this->httpClient = $httpClient !== null ? $httpClient : new HttpClient(
            $this->options['host'],
            $options['ssl'] ?? true,
            $this->maximumBackoffDurationMs,
            false,
            $options["debug"] ?? false,
            null,
            (int) ceil($httpTimeoutMilliseconds)
        );
        $this->featureFlagsRequestTimeout = (int) ($options['feature_flag_request_timeout_ms'] ?? 3000);
        $this->featureFlagRequestMaxRetries = max(0, (int) ($options['feature_flag_request_max_retries'] ?? 1));
        $this->featureFlags = [];
        $this->groupTypeMapping = [];
        $this->cohorts = [];
        $this->featureFlagsByKey = [];
        $this->distinctIdsFeatureFlagsReported = new SizeLimitedHash(self::SIZE_LIMIT);
        $this->flagsEtag = null;
        $this->flagDefinitionsLoaded = false;
        $this->minimalFlagCalledEvents = false;
        $this->refuseBadEmailOptions();

        if ($this->enabled) {
            ExceptionCapture::configure($this, $options['error_tracking'] ?? []);
        }

        // Populate featureflags and grouptypemapping if possible
        if (
            $this->enabled
            && count($this->featureFlags) == 0
            && ($this->secretKey !== null || $this->flagDefinitionCacheProvider !== null)
            && $loadFeatureFlags
        ) {
            if ($this->disabled) {
                $this->initialFlagLoadPending = true;
            } else {
                $this->loadFlags();
            }
        }
    }

    /**
     * Validate and normalize an optional external flag definition cache provider.
     *
     * @param mixed $provider
     * @return FlagDefinitionCacheProvider|null
     */
    private static function normalizeFlagDefinitionCacheProvider(mixed $provider): ?FlagDefinitionCacheProvider
    {
        if ($provider === null) {
            return null;
        }

        if (!$provider instanceof FlagDefinitionCacheProvider) {
            throw new InvalidArgumentException(
                'flag_definition_cache_provider must implement PostHog\\FlagDefinitionCacheProvider'
            );
        }

        return $provider;
    }

    /**
     * Library name reported as $lib and in the User-Agent. Read once during construction.
     *
     * @internal Overridden by PostHog framework integrations; not part of the customer API.
     */
    protected function libraryName(): string
    {
        return PostHog::LIBRARY;
    }

    /**
     * Library version reported as $lib_version and in the User-Agent. Read once during construction.
     *
     * @internal Overridden by PostHog framework integrations; not part of the customer API.
     */
    protected function libraryVersion(): string
    {
        return PostHog::VERSION;
    }

    /**
     * Release id reported as $release_id. Read once during construction.
     *
     * @internal Overridden by PostHog framework integrations whose configuration is cached
     *     and cannot rely on the process environment; not part of the customer API.
     */
    protected function releaseId(): ?string
    {
        $releaseId = getenv(self::ENV_RELEASE_ID);
        return $releaseId === false ? null : $releaseId;
    }

    /**
     * Flush and clean up the underlying consumer when the client is destroyed.
     */
    public function __destruct()
    {
        try {
            $this->shutdown();
        } catch (Throwable $throwable) {
            error_log('[PostHog][Client] Shutdown failed during destruction: ' . $throwable->getMessage());
        }
    }

    /**
     * Flush queued events and release resources held by the client.
     *
     * @return bool True if flushing succeeded or the consumer has no flush operation.
     */
    public function shutdown(): bool
    {
        if ($this->shutdownComplete) {
            return true;
        }

        try {
            try {
                $flushed = $this->flush();
            } finally {
                $this->shutdownFlagDefinitionCacheProvider();
            }
            if ($this->consumer instanceof QueueConsumer) {
                // Explicit shutdown retries must bypass the destructor's exception suppression.
                $this->consumer->flush();
            }
        } finally {
            if (!($this->consumer instanceof QueueConsumer)) {
                $this->consumer->__destruct();
            }
            // Release the per-client feature-flag-called dedupe cache once the client is shut down.
            $this->distinctIdsFeatureFlagsReported = new SizeLimitedHash(self::SIZE_LIMIT);
            $this->shutdownComplete = true;
        }

        return $flushed;
    }

    /**
     * Transactional email: send one email from a template made in PostHog or from content your code
     * rendered, and read the status of an email it sent. Needs a Project Secret API Key (`phs_...`) as
     * $secretKey. A client on PostHog Cloud sends to its region's app host. For any other host, such as a
     * reverse proxy, set the `app_host` option. A disabled client (built with the `disabled` option,
     * turned off with setDisabled(true), or without a project API key) sends no email and throws
     * EmailError with the code `client_disabled`.
     *
     * The client captures no event for a send. The send and its engagement events come from PostHog.
     */
    public function emails(): Emails
    {
        return new Emails(
            $this->secretKey,
            $this->options['host'],
            appHost: $this->options['app_host'] ?? null,
            requestTimeoutMs: $this->integerOption('email_request_timeout_ms', Emails::DEFAULT_REQUEST_TIMEOUT_MS),
            maxRetries: $this->integerOption('email_request_max_retries', Emails::DEFAULT_MAX_RETRIES),
            migratedFrom: $this->options['migrated_from'] ?? null,
            userAgent: $this->options['library_name'] . '/' . $this->options['library_version'],
            isDisabled: fn(): bool => $this->isDisabled(),
            isClosed: fn(): bool => $this->shutdownComplete,
        );
    }

    private function refuseBadEmailOptions(): void
    {
        $this->emails();
    }

    private function integerOption(string $name, int $default): int
    {
        $value = $this->options[$name] ?? $default;
        $integer = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : $value;
        if (!is_int($integer)) {
            throw new InvalidArgumentException("$name must be a whole number, such as $default.");
        }

        return $integer;
    }

    /**
     * Turn the client off or back on while the process runs.
     *
     * While disabled, capture(), captureException(), identify(), groupIdentify(), alias() and raw()
     * drop the call and return false, flag evaluation returns defaults without a request, and no
     * flag definitions, remote config or email are fetched or sent. A client built with the
     * `disabled` option loads its flag definitions the first time it is enabled. Events accepted before
     * disabling stay queued and are still delivered by flush() and shutdown(). A client with no
     * project API key stays disabled whatever this is set to.
     */
    public function setDisabled(bool $disabled): void
    {
        $this->disabled = $disabled;
        if (!$this->isDisabled() && $this->initialFlagLoadPending) {
            $this->initialFlagLoadPending = false;
            $this->loadFlags();
        }
    }

    /**
     * Whether the client is disabled, either through the `disabled` option or setDisabled(), or
     * because it has no project API key.
     */
    public function isDisabled(): bool
    {
        return $this->disabled || !$this->enabled;
    }

    /**
     * Captures a user action.
     *
     * @param array{
     *     event: string,
     *     distinctId?: string,
     *     distinct_id?: string,
     *     properties?: array<string, mixed>,
     *     groups?: array<string, mixed>,
     *     timestamp?: int|float|string|null,
     *     uuid?: string,
     *     flags?: FeatureFlagEvaluations,
     *     send_feature_flags?: bool,
     *     sendFeatureFlags?: bool,
     *     disableGeoip?: bool
     * } $message Event payload. If a top-level `uuid` is supplied it must be a valid UUID;
     *     invalid values are replaced with a generated UUID v4. `send_feature_flags` and
     *     `sendFeatureFlags` are deprecated; pass
     *     a `flags` snapshot from evaluateFlags() instead. Deprecated top-level batch metadata is
     *     stripped before sending: use `event` instead of `type`, `properties['$lib']` instead of
     *     `library`, `properties['$lib_version']` instead of `library_version`, and
     *     `properties['$lib_consumer']` instead of `library_consumer`. Legacy top-level SDK metadata
     *     values are still used as fallbacks when the canonical property is absent; `type` is ignored.
     *     Integer and float timestamps are Unix epoch seconds; strings must be parseable. Null or
     *     invalid values use the current SDK time. Timestamps are converted to the equivalent UTC
     *     instant before serialization. `disableGeoip` overrides the client setting (false by default).
     * @return bool Whether the capture call succeeded.
     */
    public function capture(array $message)
    {
        if ($this->isDisabled()) {
            return false;
        }

        $flagsSnapshot = $message["flags"] ?? null;
        $disableGeoip = $message['disableGeoip'] ?? null;
        unset($message["flags"]);
        $hasGroups = array_key_exists("groups", $message);

        $usedGeneratedPersonlessDistinctId = false;
        if ($this->shouldApplyCaptureContext($message)) {
            $message = $this->applyCaptureContext($message, $usedGeneratedPersonlessDistinctId);
        }
        $message = $this->message($message);
        $message = $this->normalizeMessageUuid($message);

        if (!array_key_exists('$groups', $message) && $hasGroups) {
            $message['$groups'] = $message['groups'];
        }

        if (array_key_exists('$groups', $message)) {
            $message["properties"]['$groups'] = $message['$groups'];
        }

        if ($flagsSnapshot instanceof FeatureFlagEvaluations) {
            // Precedence: an explicit `flags` snapshot always wins over `send_feature_flags`. The
            // snapshot guarantees the event carries the same values the developer branched on, with
            // no additional /flags request.
            if (!empty($message["send_feature_flags"])) {
                error_log(
                    "[PostHog][Client] Both `flags` and `send_feature_flags` were passed to "
                    . "capture(); using `flags` and ignoring `send_feature_flags`."
                );
            }
            $message["properties"] = array_merge(
                $flagsSnapshot->getEventProperties(),
                $message["properties"]
            );
        } elseif (array_key_exists("send_feature_flags", $message) && $message["send_feature_flags"]) {
            trigger_error(
                'capture()\'s `send_feature_flags` option is deprecated and will be removed in a '
                . 'future major version. Pass a `flags` snapshot from Client::evaluateFlags(...) '
                . 'instead — it avoids a second /flags request per capture and guarantees the '
                . 'event carries the exact flag values your code branched on.',
                E_USER_DEPRECATED
            );

            if (!$usedGeneratedPersonlessDistinctId) {
                $extraProperties = [];
                $flags = [];

                if (count($this->featureFlags) != 0) {
                    // Local evaluation is enabled, flags are loaded, so try and get all flags
                    // we can without going to the server.
                    $flags = $this->getAllFlags($message["distinct_id"], $message["groups"], [], [], true);
                } else {
                    $response = $this->flags(
                        $message["distinct_id"],
                        $message["groups"],
                        disableGeoip: $disableGeoip
                    );
                    $flags = $response['featureFlags'] ?? [];
                }

                // Add all feature variants to event
                foreach ($flags as $flagKey => $flagValue) {
                    $extraProperties[sprintf('$feature/%s', $flagKey)] = $flagValue;
                }
                // Add all feature flag keys that aren't false to $active_feature_flags
                // decide v2 does this automatically, but we need it for when we upgrade to v3
                $extraProperties['$active_feature_flags'] = array_keys(array_filter($flags, function ($flagValue) {
                    return $flagValue !== false;
                }));

                $message["properties"] = array_merge($extraProperties, $message["properties"]);
            }
        }

        unset($message["send_feature_flags"]);

        if ($this->shouldSendMinimalFlagCalledEvent($message)) {
            // Runs after message() enrichment (above) so consumer metadata added there, e.g.
            // $lib_consumer, is also stripped. This also means before_send (below) sees the
            // already-minimized properties for gated events, not the full envelope.
            $message["properties"] = array_intersect_key(
                $message["properties"],
                self::MINIMAL_FLAG_CALLED_EVENT_PROPERTIES
            );
        }

        $message = $this->applyBeforeSend($message);
        if ($message === null) {
            return false;
        }

        return $this->consumer->capture($message);
    }

    /**
     * Run the configured before_send callback for a fully enriched capture event.
     *
     * For a gated, non-experiment $feature_flag_called event, properties have already been
     * reduced to the minimal allowlist (see capture()) by the time the callback runs, so
     * before_send sees the minimized shape rather than the full envelope for those events.
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    private function applyBeforeSend(array $message): ?array
    {
        $beforeSend = $this->options['before_send'] ?? null;
        if ($beforeSend === null) {
            return $message;
        }

        if (!is_callable($beforeSend)) {
            error_log('[PostHog][Client] before_send is not callable; sending original event');
            return $message;
        }

        try {
            $result = $beforeSend($message);
        } catch (Throwable $e) {
            error_log('[PostHog][Client] before_send callback threw; dropping event: ' . $e->getMessage());
            return null;
        }

        if ($result === null) {
            return null;
        }

        if (!is_array($result)) {
            error_log('[PostHog][Client] before_send must return an array or null; sending original event');
            return $message;
        }

        return $result;
    }

    /**
     * Whether a $feature_flag_called event should be reduced to the minimal property allowlist.
     * Requires the server-controlled gate plus an explicit has_experiment=false signal for the
     * flag. Any missing signal keeps the full legacy shape; experiment-linked flags always send
     * the full envelope because experiment exposure analysis reads it.
     *
     * @param array<string, mixed> $message
     * @return bool
     */
    private function shouldSendMinimalFlagCalledEvent(array $message): bool
    {
        return $this->minimalFlagCalledEvents
            && ($message['event'] ?? null) === '$feature_flag_called'
            && ($message['properties']['$feature_flag_has_experiment'] ?? null) === false;
    }

    /**
     * Captures an exception as a PostHog error tracking event.
     *
     * @param \Throwable|string $exception The exception to capture or a plain string message
     * @param string|null $distinctId User ID; a random UUID is used when omitted (no person profile created)
     * @param array $additionalProperties Extra properties merged into the event
     * @param array{handled?: bool, mechanism?: string, source?: string} $options Framework boundary metadata.
     *     Manual capture defaults to handled; integrations may explicitly mark a failed boundary.
     *     Mechanism names the semantic category (e.g. middleware); source names the concrete hook
     *     (e.g. laravel.middleware). They are independent. A non-empty string source is emitted as
     *     $exception_source; otherwise it is omitted. Property bags cannot supply this reserved field.
     * @return bool whether the capture call succeeded
     */
    public function captureException(
        \Throwable|string $exception,
        ?string $distinctId = null,
        array $additionalProperties = [],
        array $options = []
    ): bool {
        if ($this->isDisabled()) {
            return false;
        }

        $errorTrackingConfig = $this->options['error_tracking'] ?? [];
        $maxFrames = max(0, (int) ($errorTrackingConfig['max_frames'] ?? 20));

        $exceptionList = ExceptionPayloadBuilder::buildExceptionList($exception, $maxFrames);
        if (empty($exceptionList)) {
            return false;
        }

        $mechanism = $options['mechanism'] ?? null;
        $handled = $options['handled'] ?? null;
        $source = $options['source'] ?? null;
        $source = is_string($source) && trim($source) !== '' ? $source : null;
        $exceptionList = ExceptionPayloadBuilder::overridePrimaryMechanism($exceptionList, [
            'type' => is_string($mechanism) && trim($mechanism) !== '' ? $mechanism : 'generic',
            'handled' => is_bool($handled) ? $handled : true,
        ]);

        $traceProperties = array_diff_key(
            ExceptionPayloadBuilder::getTraceProperties(),
            $this->getContext()['properties'] ?? []
        );
        $properties = array_merge(
            $traceProperties,
            $additionalProperties,
            [
                '$exception_list' => $exceptionList,
                '$exception_handled' => ExceptionPayloadBuilder::getPrimaryHandled($exceptionList),
            ]
        );
        unset($properties['$exception_source']);
        if ($source !== null) {
            $properties['$exception_source'] = $source;
        }

        $message = [
            'event'       => '$exception',
            'properties'  => $properties,
        ];

        if ($distinctId !== null) {
            $message['distinctId'] = $distinctId;
        }

        $context = $this->getContext();
        if ($source === null && array_key_exists('$exception_source', $context['properties'] ?? [])) {
            unset($context['properties']['$exception_source']);
            // Filter ambient provenance without re-enriching the caller's active span.
            return RequestContext::withContext(
                $context,
                fn () => $this->capture($message),
                ['fresh' => true],
                $this->contextKey()
            );
        }

        return $this->capture($message);
    }

    /**
     * Update a group using explicit group identity, without inheriting request context.
     *
     * @param array{groupType: string, groupKey: string, properties?: array<string, mixed>,
     *     distinctId?: string, distinct_id?: string, disableGeoip?: bool} $message
     */
    public function groupIdentify(array $message): bool
    {
        if ($this->isDisabled()) {
            return false;
        }

        if (empty($message['groupType'])) {
            $this->logWarning('groupIdentify() expects a groupType');
            return false;
        }
        if (empty($message['groupKey'])) {
            $this->logWarning('groupIdentify() expects a groupKey');
            return false;
        }

        $distinctId = "\${$message['groupType']}_{$message['groupKey']}";
        foreach (['distinctId', 'distinct_id'] as $key) {
            if (isset($message[$key]) && is_scalar($message[$key]) && (string) $message[$key] !== '') {
                $distinctId = (string) $message[$key];
                break;
            }
        }

        return $this->capture([
            'event' => '$groupidentify',
            'distinctId' => $distinctId,
            'disableGeoip' => $message['disableGeoip'] ?? null,
            'properties' => [
                '$group_type' => $message['groupType'],
                '$group_key' => $message['groupKey'],
                '$group_set' => $message['properties'] ?? [],
            ],
        ]);
    }

    /**
     * Tags properties about the user.
     *
     * @param array{
     *     distinctId?: string,
     *     distinct_id?: string,
     *     properties?: array<string, mixed>,
     *     timestamp?: int|float|string|null,
     *     disableGeoip?: bool
     * } $message Integer and float timestamps are Unix epoch seconds; strings must be parseable.
     *     Null or invalid values use the current SDK time. Timestamps are converted to the equivalent
     *     UTC instant before serialization. `disableGeoip` overrides the client setting.
     * @return bool Whether the identify call succeeded.
     */
    public function identify(array $message)
    {
        if ($this->isDisabled()) {
            return false;
        }

        if (isset($message['properties'])) {
            $message['$set'] = $message['properties'];
        }

        $message = $this->message($message);
        $message["event"] = '$identify';
        unset($message["send_feature_flags"]);

        $message = $this->applyBeforeSend($message);
        if ($message === null) {
            return false;
        }

        return $this->consumer->identify($message);
    }

    /**
     * @deprecated Use `evaluateFlags($distinctId, ...)` and call
     * `$flags->isEnabled($key)` instead. This consolidates flag evaluation into a single
     * `/flags` request per incoming request.
     *
     * @param string $key Feature flag key.
     * @param string|null $distinctId Defaults to the current request context distinctId, when set.
     * @param array<string, mixed> $groups Group identifiers for group-based flags.
     * @param array<string, mixed> $personProperties Person properties to use for flag evaluation.
     * @param array<string, array<string, mixed>> $groupProperties Group properties to use for flag evaluation.
     * @param bool $onlyEvaluateLocally Whether to avoid a remote /flags fallback.
     * @param bool $sendFeatureFlagEvents Whether to send $feature_flag_called events.
     * @param list<string>|null $personPropertyKeysKnownAbsent Person property keys known to be absent for
     *     this evaluation. See evaluateFlags().
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent Group property keys known to be
     *     absent, by group type name. See evaluateFlags().
     * @param string|null $deviceId Device ID for flags bucketed by device. See evaluateFlags().
     * @return bool|null
     * @throws Exception
     */
    public function isFeatureEnabled(
        string $key,
        ?string $distinctId = null,
        array $groups = array(),
        array $personProperties = array(),
        array $groupProperties = array(),
        bool $onlyEvaluateLocally = false,
        bool $sendFeatureFlagEvents = true,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null
    ): null | bool {
        trigger_error(
            'Client::isFeatureEnabled() is deprecated and will be removed in a future major '
            . 'version. Use Client::evaluateFlags($distinctId, ...) and call '
            . '$flags->isEnabled($key) instead — this consolidates flag evaluation into a '
            . 'single /flags request per incoming request.',
            E_USER_DEPRECATED
        );

        // Route through the private helper so the user sees exactly one deprecation warning
        // per call, not two (or three).
        $result = $this->doGetFeatureFlagResult(
            $key,
            $distinctId,
            $groups,
            $personProperties,
            $groupProperties,
            $onlyEvaluateLocally,
            $sendFeatureFlagEvents,
            $personPropertyKeysKnownAbsent,
            $groupPropertyKeysKnownAbsent,
            $deviceId
        );

        if ($result === null) {
            return null;
        }

        return boolval($result->getValue());
    }

    /**
     * @deprecated Use `evaluateFlags($distinctId, ...)` and call
     * `$flags->getFlag($key)` instead. This consolidates flag evaluation into a single
     * `/flags` request per incoming request.
     *
     * @param string $key Feature flag key.
     * @param string|null $distinctId Defaults to the current request context distinctId, when set.
     * @param array<string, mixed> $groups Group identifiers for group-based flags.
     * @param array<string, mixed> $personProperties Person properties to use for flag evaluation.
     * @param array<string, array<string, mixed>> $groupProperties Group properties to use for flag evaluation.
     * @param bool $onlyEvaluateLocally Whether to avoid a remote /flags fallback.
     * @param bool $sendFeatureFlagEvents Whether to send $feature_flag_called events.
     * @param list<string>|null $personPropertyKeysKnownAbsent Person property keys known to be absent for
     *     this evaluation. See evaluateFlags().
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent Group property keys known to be
     *     absent, by group type name. See evaluateFlags().
     * @param string|null $deviceId Device ID for flags bucketed by device. See evaluateFlags().
     * @return bool|string|null
     * @throws Exception
     */
    public function getFeatureFlag(
        string $key,
        ?string $distinctId = null,
        array $groups = array(),
        array $personProperties = array(),
        array $groupProperties = array(),
        bool $onlyEvaluateLocally = false,
        bool $sendFeatureFlagEvents = true,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null
    ): null | bool | string {
        trigger_error(
            'Client::getFeatureFlag() is deprecated and will be removed in a future major '
            . 'version. Use Client::evaluateFlags($distinctId, ...) and call '
            . '$flags->getFlag($key) instead — this consolidates flag evaluation into a '
            . 'single /flags request per incoming request.',
            E_USER_DEPRECATED
        );

        // Route through the private helper so the user sees exactly one deprecation warning.
        $result = $this->doGetFeatureFlagResult(
            $key,
            $distinctId,
            $groups,
            $personProperties,
            $groupProperties,
            $onlyEvaluateLocally,
            $sendFeatureFlagEvents,
            $personPropertyKeysKnownAbsent,
            $groupPropertyKeysKnownAbsent,
            $deviceId
        );

        return $result?->getValue();
    }

    /**
     * @deprecated Use `evaluateFlags($distinctId, ...)` and call `$flags->getFlag($key)` and
     * `$flags->getFlagPayload($key)` instead. This consolidates flag evaluation into a single
     * `/flags` request per incoming request.
     *
     * @param string $key Feature flag key.
     * @param string|null $distinctId Defaults to the current request context distinctId, when set.
     * @param array<string, mixed> $groups Group identifiers for group-based flags.
     * @param array<string, mixed> $personProperties Person properties to use for flag evaluation.
     * @param array<string, array<string, mixed>> $groupProperties Group properties to use for flag evaluation.
     * @param bool $onlyEvaluateLocally Whether to avoid a remote /flags fallback.
     * @param bool $sendFeatureFlagEvents Whether to send $feature_flag_called events.
     * @param list<string>|null $personPropertyKeysKnownAbsent Person property keys known to be absent for
     *     this evaluation. See evaluateFlags().
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent Group property keys known to be
     *     absent, by group type name. See evaluateFlags().
     * @param string|null $deviceId Device ID for flags bucketed by device. See evaluateFlags().
     * @return FeatureFlagResult|null
     * @throws Exception
     */
    public function getFeatureFlagResult(
        string $key,
        ?string $distinctId = null,
        array $groups = array(),
        array $personProperties = array(),
        array $groupProperties = array(),
        bool $onlyEvaluateLocally = false,
        bool $sendFeatureFlagEvents = true,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null
    ): ?FeatureFlagResult {
        trigger_error(
            'Client::getFeatureFlagResult() is deprecated and will be removed in a future major '
            . 'version. Use Client::evaluateFlags($distinctId, ...) and call $flags->getFlag($key) '
            . '(and $flags->getFlagPayload($key) if you need the payload) instead — this '
            . 'consolidates flag evaluation into a single /flags request per incoming request.',
            E_USER_DEPRECATED
        );

        return $this->doGetFeatureFlagResult(
            $key,
            $distinctId,
            $groups,
            $personProperties,
            $groupProperties,
            $onlyEvaluateLocally,
            $sendFeatureFlagEvents,
            $personPropertyKeysKnownAbsent,
            $groupPropertyKeysKnownAbsent,
            $deviceId
        );
    }

    /**
     * Internal entry point for the rich single-flag fetch. Public callers should go through
     * the deprecated `getFeatureFlagResult()`; the deprecated `isFeatureEnabled()` /
     * `getFeatureFlag()` paths route directly here so a single user-level call surfaces exactly
     * one deprecation warning, not two.
     *
     * @param array<string, mixed> $groups
     * @param array<string, mixed> $personProperties
     * @param array<string, array<string, mixed>> $groupProperties
     * @param list<string>|null $personPropertyKeysKnownAbsent
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent
     * @throws Exception
     */
    private function doGetFeatureFlagResult(
        string $key,
        ?string $distinctId = null,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        bool $onlyEvaluateLocally = false,
        bool $sendFeatureFlagEvents = true,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null
    ): ?FeatureFlagResult {
        KnownAbsentKeys::assertValid($personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent);
        if ($this->isDisabled()) {
            return null;
        }
        $distinctId = $this->resolveDistinctId($distinctId);
        if ($distinctId === '') {
            $this->warnMissingDistinctId('Feature flag evaluation');
            return null;
        }

        $groups = self::groupsAsSent($groups);
        [$personProperties, $groupProperties] = $this->addLocalPersonAndGroupProperties(
            $groups,
            $personProperties,
            $groupProperties
        );
        $result = null;
        $payload = null;
        $featureFlagError = null;
        $localFlagDefinition = null;

        $definitionSnapshot = $this->flagDefinitionSnapshot();
        [$personKnownAbsentKeys, $groupKnownAbsentKeys] = self::knownAbsentKeyLookups(
            $personPropertyKeysKnownAbsent,
            $groupPropertyKeysKnownAbsent
        );
        foreach ($definitionSnapshot['flags'] as $flag) {
            if ($flag["key"] == $key) {
                $localFlagDefinition = $flag;
                try {
                    $result = $this->computeFlagLocally(
                        $flag,
                        $definitionSnapshot,
                        $distinctId,
                        $groups,
                        $personProperties,
                        $groupProperties,
                        $personKnownAbsentKeys,
                        $groupKnownAbsentKeys,
                        $deviceId
                    );
                } catch (RequiresServerEvaluationException $e) {
                    $result = null;
                } catch (InconclusiveMatchException $e) {
                    $result = null;
                } catch (Exception $e) {
                    $result = null;
                    error_log("[PostHog][Client] Error while computing variant:" . $e->getMessage());
                }
            }
        }

        $flagWasEvaluatedLocally = !is_null($result);
        if ($flagWasEvaluatedLocally) {
            $payload = $this->localFlagPayload($localFlagDefinition, $result);
        }
        $requestId = null;
        $evaluatedAt = null;
        $flagDetail = null;

        if (!$flagWasEvaluatedLocally && !$onlyEvaluateLocally) {
            try {
                $response = $this->requestFlags(
                    $distinctId,
                    $groups,
                    $personProperties,
                    $groupProperties,
                    null,
                    [$key],
                    $personPropertyKeysKnownAbsent,
                    $groupPropertyKeysKnownAbsent,
                    $deviceId
                );
                $errors = [];

                if (isset($response['errorsWhileComputingFlags']) && $response['errorsWhileComputingFlags']) {
                    $errors[] = FeatureFlagError::ERRORS_WHILE_COMPUTING_FLAGS;
                }

                $requestId = isset($response['requestId']) ? $response['requestId'] : null;
                $evaluatedAt = isset($response['evaluatedAt']) ? $response['evaluatedAt'] : null;
                $rawFlag = $response['flags'][$key] ?? null;
                $flagDetail = ($rawFlag !== null && !($rawFlag['failed'] ?? false))
                    ? $rawFlag
                    : null;
                $featureFlags = $response['featureFlags'] ?? [];
                if (array_key_exists($key, $featureFlags)) {
                    $result = $featureFlags[$key];
                } else {
                    $errors[] = ($rawFlag['failed'] ?? false)
                        ? 'evaluation_failed'
                        : FeatureFlagError::FLAG_MISSING;
                    $result = null;
                }

                // Extract payload from response
                $rawPayload = $response['featureFlagPayloads'][$key] ?? null;
                if ($rawPayload !== null) {
                    $payload = json_decode($rawPayload, true);
                }

                if (!empty($errors)) {
                    $featureFlagError = implode(',', $errors);
                }
            } catch (HttpException $e) {
                error_log("[PostHog][Client] Unable to get feature variants: " . $e->getMessage());
                switch ($e->getErrorType()) {
                    case HttpException::QUOTA_LIMITED:
                        $featureFlagError = FeatureFlagError::QUOTA_LIMITED;
                        break;
                    case HttpException::TIMEOUT:
                        $featureFlagError = FeatureFlagError::TIMEOUT;
                        break;
                    case HttpException::CONNECTION_ERROR:
                        $featureFlagError = FeatureFlagError::CONNECTION_ERROR;
                        break;
                    case HttpException::API_ERROR:
                        $featureFlagError = FeatureFlagError::apiError($e->getStatusCode());
                        break;
                    default:
                        $featureFlagError = FeatureFlagError::UNKNOWN_ERROR;
                }
                $result = null;
            } catch (Exception $e) {
                error_log("[PostHog][Client] Unable to get feature variants: " . $e->getMessage());
                $featureFlagError = FeatureFlagError::UNKNOWN_ERROR;
                $result = null;
            }
        }

        if ($sendFeatureFlagEvents) {
            // Locally-evaluated flags carry has_experiment in the stored definition;
            // remotely-evaluated flags carry it in the response metadata. Null when the
            // server (older deployment) does not report it, in which case the property
            // is omitted from the event.
            if ($flagWasEvaluatedLocally) {
                $hasExperiment = $localFlagDefinition['has_experiment'] ?? null;
            } else {
                $hasExperiment = $flagDetail['metadata']['has_experiment'] ?? null;
            }

            $properties = [
                '$feature_flag' => $key,
                '$feature_flag_response' => $result,
            ];

            if (!is_null($hasExperiment)) {
                $properties['$feature_flag_has_experiment'] = (bool) $hasExperiment;
            }

            if (!is_null($requestId)) {
                $properties['$feature_flag_request_id'] = $requestId;
            }

            if (!is_null($evaluatedAt)) {
                $properties['$feature_flag_evaluated_at'] = $evaluatedAt;
            }

            if (!is_null($flagDetail)) {
                $properties['$feature_flag_id'] = $flagDetail['metadata']['id'];
                $properties['$feature_flag_version'] = $flagDetail['metadata']['version'];
                $properties['$feature_flag_reason'] = $flagDetail['reason']['description'];
            }

            if (!is_null($featureFlagError)) {
                $properties['$feature_flag_error'] = $featureFlagError;
            }

            $this->captureFlagCalledIfNeeded($distinctId, $key, $result, $properties, $groups);
        }

        if (is_null($result)) {
            return null;
        }

        // Determine enabled and variant from result
        if (is_bool($result)) {
            return new FeatureFlagResult($key, $result, null, $payload);
        } else {
            return new FeatureFlagResult($key, true, $result, $payload);
        }
    }

    /**
     * @deprecated Use `evaluateFlags($distinctId, ...)` and call
     * `$flags->getFlagPayload($key)` instead. This consolidates flag evaluation into a single
     * `/flags` request per incoming request.
     *
     * A remote config flag with an encrypted payload is not available here; use
     * `getRemoteConfigPayload()` for it.
     *
     * @param string $key Feature flag key.
     * @param string|null $distinctId Defaults to the current request context distinctId, when set.
     * @param array<string, mixed> $groups Group identifiers for group-based flags.
     * @param array<string, mixed> $personProperties Person properties to use for flag evaluation.
     * @param array<string, array<string, mixed>> $groupProperties Group properties to use for flag evaluation.
     * @param list<string>|null $personPropertyKeysKnownAbsent Person property keys known to be absent for
     *     this evaluation. See evaluateFlags().
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent Group property keys known to be
     *     absent, by group type name. See evaluateFlags().
     * @param string|null $deviceId Device ID for flags bucketed by device. See evaluateFlags().
     * @return mixed
     */
    public function getFeatureFlagPayload(
        string $key,
        ?string $distinctId = null,
        array $groups = array(),
        array $personProperties = array(),
        array $groupProperties = array(),
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null,
    ): mixed {
        trigger_error(
            'Client::getFeatureFlagPayload() is deprecated and will be removed in a future major '
            . 'version. Use Client::evaluateFlags($distinctId, ...) and call '
            . '$flags->getFlagPayload($key) instead — this consolidates flag evaluation into a '
            . 'single /flags request per incoming request.',
            E_USER_DEPRECATED
        );

        // Route through the private helper so the user sees exactly one deprecation warning.
        $result = $this->doGetFeatureFlagResult(
            $key,
            $distinctId,
            $groups,
            $personProperties,
            $groupProperties,
            false,
            false,
            $personPropertyKeysKnownAbsent,
            $groupPropertyKeysKnownAbsent,
            $deviceId
        );

        return $result?->getPayload();
    }

    /**
     * Fetch the payload of a remote config feature flag by key, with no distinct ID. Use this
     * instead of `evaluateFlags()->getFlagPayload()` (or the deprecated `getFeatureFlagPayload()`)
     * for a remote config flag, and always when its payload is encrypted: flag evaluation leaves a
     * remote config flag with an encrypted payload out of its response. Needs the `secretKey` the
     * client was created with. A Personal API Key returns an encrypted payload decrypted, and a
     * Project Secret API Key returns it redacted.
     *
     * The call sends one request, with no retry, and captures no
     * `$feature_flag_called` event. It logs a warning and returns null when the client is disabled,
     * when no secret key is set, when the key is empty, `.` or `..`, when the request fails, or when
     * PostHog answers with a non-2xx status. An empty response means the flag has no payload: the
     * call returns null without a warning.
     *
     * @param string $key Feature flag key.
     * @return mixed The decoded payload, or null when no payload could be read.
     */
    public function getRemoteConfigPayload(string $key): mixed
    {
        if ($this->isDisabled()) {
            $this->logWarning('The client is disabled');
            return null;
        }

        if ($this->secretKey === null) {
            $this->logWarning('A secret key is required to fetch a remote config payload from PostHog');
            return null;
        }

        if (in_array($key, ['', '.', '..'], true)) {
            $this->logWarning('A feature flag key is required to fetch a remote config payload from PostHog');
            return null;
        }

        $response = $this->httpClient->sendRequest(
            '/api/projects/@current/feature_flags/' . rawurlencode($key)
                . '/remote_config?token=' . rawurlencode($this->apiKey),
            null,
            [
                "User-Agent: " . $this->options['library_name'] . "/" . $this->options['library_version'],
                "Authorization: Bearer " . $this->secretKey
            ],
            [
                'shouldRetry' => false,
                'timeout' => $this->featureFlagsRequestTimeout
            ]
        );

        $code = $response->getResponseCode();
        // cURL keeps the 2xx status when the transfer fails after the headers arrive.
        $curlErrno = $response->getCurlErrno();
        if ($curlErrno !== 0 || $code < 200 || $code >= 300) {
            error_log(
                '[PostHog][Client] Unable to fetch remote config payload: '
                . ($curlErrno !== 0 || $code === 0
                    ? 'connection error (curl errno ' . $curlErrno . ')'
                    : 'HTTP ' . $code)
            );
            return null;
        }

        // PostHog answers a flag that has no payload with an empty 2xx body.
        $body = (string) $response->getResponse();
        if (trim($body) === '') {
            return null;
        }

        try {
            $result = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            error_log('[PostHog][Client] Unable to read remote config payload: invalid JSON response');
            return null;
        }

        if (is_string($result)) {
            try {
                return json_decode($result, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $result;
            }
        }

        return $result;
    }

    /**
     * get the feature flag value for this distinct id.
     *
     * @param string|null $distinctId Defaults to the current request context distinctId, when set.
     * @param array<string, mixed> $groups Group identifiers for group-based flags.
     * @param array<string, mixed> $personProperties Person properties to use for flag evaluation.
     * @param array<string, array<string, mixed>> $groupProperties Group properties to use for flag evaluation.
     * @param bool $onlyEvaluateLocally Whether to avoid a remote /flags fallback.
     * @param list<string>|null $personPropertyKeysKnownAbsent Person property keys known to be absent for
     *     this evaluation. See evaluateFlags().
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent Group property keys known to be
     *     absent, by group type name. See evaluateFlags().
     * @param string|null $deviceId Device ID for flags bucketed by device. See evaluateFlags().
     * @return array<string, bool|string>
     * @throws Exception
     */
    public function getAllFlags(
        ?string $distinctId = null,
        array $groups = array(),
        array $personProperties = array(),
        array $groupProperties = array(),
        bool $onlyEvaluateLocally = false,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null
    ): array {
        KnownAbsentKeys::assertValid($personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent);
        if ($this->isDisabled()) {
            return [];
        }
        $distinctId = $this->resolveDistinctId($distinctId);
        if ($distinctId === '') {
            $this->warnMissingDistinctId('getAllFlags()');
            return [];
        }

        $groups = self::groupsAsSent($groups);
        [$personProperties, $groupProperties] = $this->addLocalPersonAndGroupProperties(
            $groups,
            $personProperties,
            $groupProperties
        );
        $response = [];
        $fallbackToFlags = false;

        $definitionSnapshot = $this->flagDefinitionSnapshot();
        [$personKnownAbsentKeys, $groupKnownAbsentKeys] = self::knownAbsentKeyLookups(
            $personPropertyKeysKnownAbsent,
            $groupPropertyKeysKnownAbsent
        );
        if (count($definitionSnapshot['flags']) > 0) {
            foreach ($definitionSnapshot['flags'] as $flag) {
                try {
                    $response[$flag['key']] = $this->computeFlagLocally(
                        $flag,
                        $definitionSnapshot,
                        $distinctId,
                        $groups,
                        $personProperties,
                        $groupProperties,
                        $personKnownAbsentKeys,
                        $groupKnownAbsentKeys,
                        $deviceId
                    );
                } catch (RequiresServerEvaluationException $e) {
                    $fallbackToFlags = true;
                } catch (InconclusiveMatchException $e) {
                    $fallbackToFlags = true;
                } catch (Exception $e) {
                    $fallbackToFlags = true;
                    error_log("[PostHog][Client] Error while computing variant:" . $e->getMessage());
                }
            }
        } else {
            $fallbackToFlags = true;
        }

        if ($fallbackToFlags && !$onlyEvaluateLocally) {
            try {
                $featureFlags = $this->fetchFlagsResponse(
                    $distinctId,
                    $groups,
                    $personProperties,
                    $groupProperties,
                    $personPropertyKeysKnownAbsent,
                    $groupPropertyKeysKnownAbsent,
                    $deviceId
                )['featureFlags'] ?? [];
                $response = array_merge($response, $featureFlags);
            } catch (Exception $e) {
                error_log("[PostHog][Client] Unable to get feature variants:" . $e->getMessage());
            }
        }

        return $response;
    }

    /**
     * Evaluate every feature flag for a distinct id in a single round trip and return a
     * FeatureFlagEvaluations snapshot. When distinctId is omitted, the current request context
     * distinctId is used if available. Reads on the snapshot do not trigger additional /flags
     * requests; access via isEnabled() or getFlag() fires a deduped $feature_flag_called event the
     * first time each key is touched. Flags with a local definition that neither local evaluation nor
     * the remote fallback resolved are absent from the snapshot; getUnresolvedFlags() lists them with
     * a reason.
     *
     * @param string|null $distinctId Defaults to the current request context distinctId, when set.
     * @param array<string, mixed> $groups Group identifiers for group-based flags.
     * @param array<string, mixed> $personProperties Person properties to use for flag evaluation.
     * @param array<string, array<string, mixed>> $groupProperties Group properties to use for flag evaluation.
     * @param bool $onlyEvaluateLocally Whether to avoid a remote /flags fallback.
     * @param bool|null $disableGeoip Override GeoIP enrichment; null inherits the client setting.
     * @param list<string>|null $flagKeys Optional list of flag keys. When provided, only these
     *     flags are evaluated — the underlying /flags request asks the server for just this
     *     subset, which makes the response smaller and the request cheaper. An empty list returns
     *     an empty snapshot without local or remote evaluation. Use this when you only need a
     *     handful of flags out of many. Distinct from FeatureFlagEvaluations::only(), which scopes
     *     which already-evaluated flags get attached to a captured event.
     * @param list<string>|null $personPropertyKeysKnownAbsent Person property keys the caller knows the
     *     person doesn't have. A listed key is absent even when $personProperties holds a value for it,
     *     so local evaluation resolves it instead of falling back to /flags: `is_not_set`, `is_not` and
     *     the `not_*` string operators match, and every other operator doesn't. An operator the SDK
     *     can't evaluate locally still falls back. Keys apply only to `person` filters, never to
     *     `person_metadata` or group filters, and keys starting with `__posthog_person_metadata__` are
     *     ignored. The keys are also sent with any /flags request. At most 1000 keys.
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent Group property keys known to
     *     be absent, by group type name. Keys apply only to `group` filters on their own group type. At
     *     most 1000 keys per group type.
     * @param string|null $deviceId Device ID for flags that bucket by device (`bucketing_identifier`
     *     "device_id"). Their person conditions hash it instead of the distinct id for rollout and variant,
     *     and so does the holdout of a person-level flag. When null or empty, the `$device_id` person
     *     property is used if it is a non-empty string. Without either, a device-bucketed person condition
     *     whose filters match can't be evaluated locally (reason `missing_context`), whatever its rollout or
     *     variants, and neither can a person-level holdout above 0%. A non-empty value is also sent with any
     *     /flags request.
     * @return FeatureFlagEvaluations
     * @throws InvalidArgumentException When a known-absent list holds more than 1000 keys or a non-string key.
     */
    public function evaluateFlags(
        ?string $distinctId = null,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        bool $onlyEvaluateLocally = false,
        ?bool $disableGeoip = null,
        ?array $flagKeys = null,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null
    ): FeatureFlagEvaluations {
        KnownAbsentKeys::assertValid($personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent);
        $distinctId = $this->resolveDistinctId($distinctId);
        $host = new Internal\ContextualFeatureFlagEvaluationsHost(
            $this,
            $this->getContext() ?? [],
            $this->contextKey(),
        );
        if ($distinctId === '') {
            $this->warnMissingDistinctId('evaluateFlags()');
            return new FeatureFlagEvaluations(
                $distinctId,
                [],
                $groups,
                $host,
                disableGeoip: $disableGeoip,
            );
        }

        if ($this->isDisabled()) {
            // Bound to '' so reads never report $feature_flag_called, even after re-enabling.
            return new FeatureFlagEvaluations('', [], $groups, $host, disableGeoip: $disableGeoip);
        }

        if ($flagKeys === []) {
            return new FeatureFlagEvaluations(
                $distinctId,
                [],
                $groups,
                $host,
                disableGeoip: $disableGeoip,
            );
        }

        $groups = self::groupsAsSent($groups);
        [$personProperties, $groupProperties] = $this->addLocalPersonAndGroupProperties(
            $groups,
            $personProperties,
            $groupProperties
        );

        $records = [];
        $unresolvedFlags = [];
        $requestId = null;
        $evaluatedAt = null;
        $errorsWhileComputing = false;
        $quotaLimited = false;
        $fallbackToRemote = false;

        // Local pass: try to resolve any flag we can without going to the server. Track whether
        // any flag was inconclusive (which forces a remote round trip) so we can skip /flags
        // entirely when local evaluation covered everything we know about.
        $definitionSnapshot = $this->flagDefinitionSnapshot();
        [$personKnownAbsentKeys, $groupKnownAbsentKeys] = self::knownAbsentKeyLookups(
            $personPropertyKeysKnownAbsent,
            $groupPropertyKeysKnownAbsent
        );
        $hasLocalDefinitions = count($definitionSnapshot['flags']) > 0;
        if ($hasLocalDefinitions) {
            $localKeys = [];
            foreach ($definitionSnapshot['flags'] as $flag) {
                $key = $flag['key'] ?? null;
                if (!is_string($key) || $key === '') {
                    continue;
                }
                $localKeys[$key] = true;

                if ($flagKeys !== null && !in_array($key, $flagKeys, true)) {
                    continue;
                }

                try {
                    $value = $this->computeFlagLocally(
                        $flag,
                        $definitionSnapshot,
                        $distinctId,
                        $groups,
                        $personProperties,
                        $groupProperties,
                        $personKnownAbsentKeys,
                        $groupKnownAbsentKeys,
                        $deviceId
                    );
                } catch (RequiresServerEvaluationException | InconclusiveMatchException $e) {
                    $fallbackToRemote = true;
                    $unresolvedFlags[$key] = $e->getReason();
                    continue;
                } catch (Exception $e) {
                    $fallbackToRemote = true;
                    error_log("[PostHog][Client] Error while computing variant: " . $e->getMessage());
                    continue;
                }

                $variant = is_string($value) ? $value : null;
                $enabled = is_string($value) ? true : (bool) $value;
                $id = isset($flag['id']) ? (int) $flag['id'] : null;

                $records[$key] = new EvaluatedFlagRecord(
                    key: $key,
                    enabled: $enabled,
                    variant: $variant,
                    payload: $this->localFlagPayload($flag, $value),
                    id: $id,
                    version: null,
                    reason: 'Evaluated locally',
                    locallyEvaluated: true,
                    hasExperiment: isset($flag['has_experiment'])
                        ? (bool) $flag['has_experiment']
                        : null,
                );
            }

            // If the caller asked for keys we don't have local definitions for, hit /flags so
            // we can resolve them.
            if ($flagKeys !== null) {
                foreach ($flagKeys as $requestedKey) {
                    if (!isset($localKeys[$requestedKey])) {
                        $fallbackToRemote = true;
                        break;
                    }
                }
            }
        } else {
            // No local definitions loaded — every flag has to come from the server.
            $fallbackToRemote = true;
        }

        $shouldHitRemote = !$onlyEvaluateLocally && $fallbackToRemote;

        if ($shouldHitRemote) {
            try {
                $response = $this->requestFlags(
                    $distinctId,
                    $groups,
                    $personProperties,
                    $groupProperties,
                    $disableGeoip,
                    $flagKeys,
                    $personPropertyKeysKnownAbsent,
                    $groupPropertyKeysKnownAbsent,
                    $deviceId
                );

                $requestId = $response['requestId'] ?? null;
                $evaluatedAt = isset($response['evaluatedAt']) && is_int($response['evaluatedAt'])
                    ? $response['evaluatedAt']
                    : null;
                $errorsWhileComputing = (bool) ($response['errorsWhileComputingFlags'] ?? false);
                $remoteFlags = $response['flags'] ?? [];

                foreach ($remoteFlags as $key => $flagDetail) {
                    if (!is_string($key) || $key === '' || isset($records[$key])) {
                        continue;
                    }
                    if (!is_array($flagDetail) || ($flagDetail['failed'] ?? false)) {
                        continue;
                    }

                    $variant = $flagDetail['variant'] ?? null;
                    $enabled = (bool) ($flagDetail['enabled'] ?? false);
                    // Payloads come down as JSON strings, but defensively handle pre-decoded
                    // values too (some clients/middleware may deserialize transparently).
                    $rawPayload = $flagDetail['metadata']['payload'] ?? null;
                    if ($rawPayload === null) {
                        $payload = null;
                    } elseif (is_string($rawPayload)) {
                        $payload = json_decode($rawPayload, true);
                    } else {
                        $payload = $rawPayload;
                    }

                    $records[$key] = new EvaluatedFlagRecord(
                        key: $key,
                        enabled: $enabled,
                        variant: is_string($variant) ? $variant : null,
                        payload: $payload,
                        id: isset($flagDetail['metadata']['id'])
                            ? (int) $flagDetail['metadata']['id']
                            : null,
                        version: isset($flagDetail['metadata']['version'])
                            ? (int) $flagDetail['metadata']['version']
                            : null,
                        reason: $flagDetail['reason']['description'] ?? null,
                        locallyEvaluated: false,
                        hasExperiment: isset($flagDetail['metadata']['has_experiment'])
                            ? (bool) $flagDetail['metadata']['has_experiment']
                            : null,
                    );
                }
            } catch (HttpException $e) {
                if ($e->getErrorType() === HttpException::QUOTA_LIMITED) {
                    $quotaLimited = true;
                }
                error_log("[PostHog][Client] Unable to evaluate flags: " . $e->getMessage());
            } catch (Exception $e) {
                error_log("[PostHog][Client] Unable to evaluate flags: " . $e->getMessage());
            }
        }

        // A flag the remote fallback resolved has a value, so it is not unresolved.
        $unresolvedFlags = array_diff_key($unresolvedFlags, $records);

        return new FeatureFlagEvaluations(
            $distinctId,
            $records,
            $groups,
            $host,
            $requestId,
            $evaluatedAt,
            null,
            $errorsWhileComputing,
            $quotaLimited,
            $disableGeoip,
            $unresolvedFlags,
        );
    }

    /**
     * Fire a $feature_flag_called event the first time a (flag key, distinct id, response, groups)
     * tuple is seen by this Client, deduped via the per-distinct_id cache shared with every other
     * flag-reading code path. Group context is included so that group-scoped flags fire a separate
     * event for each group a user is evaluated under. Properties are built by the caller so each
     * call site can shape the payload to match its available metadata.
     *
     * @param string $distinctId The distinct ID that accessed the flag.
     * @param string $key Feature flag key.
     * @param mixed $response Evaluated feature flag response for deduping.
     * @param array<string, mixed> $properties Event properties for the $feature_flag_called event.
     * @param array<string, mixed> $groups Group identifiers for group-based flags.
     * @param bool|null $disableGeoip Override GeoIP enrichment; null inherits the client setting.
     * @return void
     */
    public function captureFlagCalledIfNeeded(
        string $distinctId,
        string $key,
        $response,
        array $properties,
        array $groups = [],
        ?bool $disableGeoip = null
    ): void {
        // Leave the dedupe entry unwritten so the first read after re-enabling still reports.
        if ($this->isDisabled()) {
            return;
        }

        $dedupElement = $distinctId . self::featureFlagResponseCacheKey($response) . self::canonicalGroupsRepr($groups);
        if ($this->distinctIdsFeatureFlagsReported->contains($key, $dedupElement)) {
            return;
        }

        $this->capture([
            'properties' => $properties,
            'distinct_id' => $distinctId,
            'event' => '$feature_flag_called',
            '$groups' => $groups,
            'disableGeoip' => $disableGeoip,
        ]);
        $this->distinctIdsFeatureFlagsReported->add($key, $dedupElement);
    }

    /**
     * Build a stable cache fragment for the evaluated response so true, false, null, and variants
     * dedupe independently for the same distinct id and flag key.
     *
     * @param mixed $response
     * @return string
     */
    private static function featureFlagResponseCacheKey($response): string
    {
        return '|' . json_encode($response, JSON_THROW_ON_ERROR);
    }

    /**
     * Canonicalize the groups map so two equal arrays with keys in a different order produce the
     * same dedup suffix. Empty / missing groups produce an empty string so the legacy "no groups"
     * dedupe shape is preserved.
     *
     * @param array<string, mixed> $groups
     * @return string
     */
    private static function canonicalGroupsRepr(array $groups): string
    {
        if (empty($groups)) {
            return '';
        }
        ksort($groups);
        return '_' . json_encode($groups, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Payload for a locally computed flag value, read from the definition's `filters.payloads`
     * map: keyed by the variant for a multivariate flag, or by "true" / "false" for a boolean
     * flag. Null when the flag carries no payload.
     *
     * @param array<string, mixed> $flag Local flag definition.
     * @param bool|string $value Result of computeFlagLocally() for this flag.
     * @return mixed
     */
    private function localFlagPayload(array $flag, bool|string $value): mixed
    {
        $payloadKey = is_string($value) ? $value : ($value ? 'true' : 'false');
        $rawPayload = $flag['filters']['payloads'][$payloadKey] ?? null;
        if ($rawPayload === null) {
            return null;
        }

        // Payloads come down as JSON strings, but defensively handle pre-decoded values too.
        return is_string($rawPayload) ? json_decode($rawPayload, true) : $rawPayload;
    }

    /**
     * Emit a non-fatal SDK warning.
     *
     * @param string $message Warning message without the SDK prefix.
     * @return void
     */
    public function logWarning(string $message): void
    {
        error_log("[PostHog][Client] " . $message);
    }

    /**
     * Capture one definition context for an entire local evaluation, including dependencies.
     * PHP arrays are copy-on-write, so a reentrant reload cannot change this snapshot.
     *
     * @return array<string, mixed>
     */
    private function flagDefinitionSnapshot(): array
    {
        return [
            'flags' => $this->featureFlags,
            'flags_by_key' => $this->featureFlagsByKey,
            'group_type_mapping' => $this->groupTypeMapping,
            'cohorts' => $this->cohorts,
            'property_matching_version' => $this->propertyMatchingVersion,
        ];
    }

    /**
     * Build the known-absent lookup maps once per evaluation call, not once per flag.
     *
     * @param list<string>|null $personPropertyKeysKnownAbsent
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent
     * @return array{0: array<string, true>, 1: array<string, array<string, true>>} Person keys, then group keys
     *     by group type name, as array keys.
     */
    private static function knownAbsentKeyLookups(
        ?array $personPropertyKeysKnownAbsent,
        ?array $groupPropertyKeysKnownAbsent
    ): array {
        $personKnownAbsentKeys = array_fill_keys($personPropertyKeysKnownAbsent ?? [], true);
        $groupKnownAbsentKeys = [];
        foreach ($groupPropertyKeysKnownAbsent ?? [] as $groupType => $absentKeys) {
            $groupKnownAbsentKeys[$groupType] = array_fill_keys($absentKeys, true);
        }
        return [$personKnownAbsentKeys, $groupKnownAbsentKeys];
    }

    /**
     * @param array<string, true> $personKnownAbsentKeys From knownAbsentKeyLookups().
     * @param array<string, array<string, true>> $groupKnownAbsentKeys From knownAbsentKeyLookups().
     */
    private function computeFlagLocally(
        array $featureFlag,
        array $definitionSnapshot,
        string $distinctId,
        array $groups = array(),
        array $personProperties = array(),
        array $groupProperties = array(),
        array $personKnownAbsentKeys = array(),
        array $groupKnownAbsentKeys = array(),
        ?string $deviceId = null
    ): bool | string {
        return FeatureFlag::computeFlagLocally(
            $featureFlag,
            $distinctId,
            $groups,
            $personProperties,
            $groupProperties,
            $definitionSnapshot['cohorts'],
            $definitionSnapshot['flags_by_key'],
            $definitionSnapshot['group_type_mapping'],
            $definitionSnapshot['property_matching_version'],
            $personKnownAbsentKeys,
            $groupKnownAbsentKeys,
            $deviceId
        );
    }


    /**
     * Fetch all feature flag variants for a distinct id from the remote /flags endpoint.
     *
     * @param string $distinctId The user's distinct ID.
     * @param array<string, mixed> $groups Group identifiers for group-based flags.
     * @param array<string, mixed> $personProperties Person properties to use for flag evaluation.
     * @param array<string, array<string, mixed>> $groupProperties Group properties to use for flag evaluation.
     * @param list<string>|null $personPropertyKeysKnownAbsent Person property keys known to be absent for
     *     this evaluation. See evaluateFlags().
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent Group property keys known to be
     *     absent, by group type name. See evaluateFlags().
     * @return array<string, bool|string> Feature flag values by key.
     */
    public function fetchFeatureVariants(
        string $distinctId,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null
    ): array {
        $response = $this->fetchFlagsResponse(
            $distinctId,
            $groups,
            $personProperties,
            $groupProperties,
            $personPropertyKeysKnownAbsent,
            $groupPropertyKeysKnownAbsent
        );
        return $response['featureFlags'] ?? [];
    }

    /**
     * @param string $distinctId
     * @param array<string, mixed> $groups
     * @param array<string, mixed> $personProperties
     * @param array<string, array<string, mixed>> $groupProperties
     * @param list<string>|null $personPropertyKeysKnownAbsent
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent
     * @param string|null $deviceId Sent as the top-level device_id when non-empty.
     * @return array<string, mixed> Feature flags response.
     */
    private function fetchFlagsResponse(
        string $distinctId,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null
    ): array {
        try {
            return $this->requestFlags(
                $distinctId,
                $groups,
                $personProperties,
                $groupProperties,
                null,
                null,
                $personPropertyKeysKnownAbsent,
                $groupPropertyKeysKnownAbsent,
                $deviceId
            );
        } catch (HttpException $e) {
            error_log('[PostHog][Client] Unable to fetch feature flags: ' . $e->getMessage());
            return $this->emptyFlagsResponse();
        }
    }

    /**
     * Load local feature flag definitions from the configured cache provider or PostHog API.
     * Without a secret key, provider-backed clients only read the shared cache.
     * Direct API requests require a secret key.
     *
     * @return void
     * @throws Exception
     */
    public function loadFlags()
    {
        if ($this->isDisabled()) {
            return;
        }

        $shouldFetch = $this->shouldFetchFlagDefinitionsFromApi();

        if (!$shouldFetch && $this->flagDefinitionCacheProvider !== null) {
            try {
                $cachedData = $this->flagDefinitionCacheProvider->getFlagDefinitions();
                if ($cachedData !== null) {
                    $normalizedData = $this->normalizeFlagDefinitionCacheData($cachedData);
                    if ($normalizedData !== null) {
                        $this->applyFlagDefinitions($normalizedData, false);
                        if ($this->debug) {
                            error_log("[PostHog][Client] Using cached flag definitions from external cache");
                        }
                        return;
                    }

                    $this->logFlagDefinitionCacheWarning('Cache provider returned malformed flag definitions');
                    if ($this->hasFlagDefinitionsLoaded()) {
                        return;
                    }
                } elseif ($this->hasFlagDefinitionsLoaded()) {
                    return;
                }
            } catch (Throwable $throwable) {
                $this->logFlagDefinitionCacheWarning(
                    'Cache provider read error: ' . $throwable->getMessage()
                );
                if ($this->hasFlagDefinitionsLoaded()) {
                    return;
                }
            }

            $shouldFetch = $this->secretKey !== null;
        }

        if ($shouldFetch) {
            $this->fetchAndApplyFlagDefinitionsFromApi();
        }
    }

    /**
     * Decide whether to fetch flag definitions directly from PostHog.
     *
     * @return bool
     */
    private function shouldFetchFlagDefinitionsFromApi(): bool
    {
        if ($this->flagDefinitionCacheProvider === null) {
            return true;
        }

        // Cache-only readers must not acquire fetch leadership through the provider.
        if ($this->secretKey === null) {
            return false;
        }

        try {
            return $this->flagDefinitionCacheProvider->shouldFetchFlagDefinitions();
        } catch (Throwable $throwable) {
            $this->logFlagDefinitionCacheWarning(
                'Cache provider fetch-decision error: ' . $throwable->getMessage()
            );
            return true;
        }
    }

    /**
     * Fetch, apply, and optionally store flag definitions from PostHog.
     *
     * @return void
     * @throws Exception
     */
    private function fetchAndApplyFlagDefinitionsFromApi(): void
    {
        $response = $this->localFlags();

        // Handle 304 Not Modified - flags haven't changed, skip processing.
        // On 304, we preserve the existing ETag unless the server sends a new one.
        // This handles edge cases like server restarts where the server may send
        // a refreshed ETag even though the content hasn't changed.
        if ($response->isNotModified()) {
            if ($response->getEtag()) {
                $this->flagsEtag = $response->getEtag();
            }
            if ($this->debug) {
                error_log("[PostHog][Client] Flags not modified (304), using cached data");
            }
            return;
        }

        $responseCode = $response->getResponseCode();
        if ($responseCode !== 200) {
            error_log(
                "[PostHog][Client] Failed to load feature flags (HTTP $responseCode): "
                . $response->getResponse()
            );
            return;
        }

        $payload = json_decode($response->getResponse(), true);

        if ($payload && array_key_exists("detail", $payload)) {
            throw new Exception($payload["detail"]);
        }

        if (!is_array($payload)) {
            error_log("[PostHog][Client] Failed to load feature flags: invalid JSON response");
            return;
        }

        // On 200 responses, always update ETag (even if null) since we're replacing
        // the cached flag data. A null ETag means the server doesn't support caching.
        $this->flagsEtag = $response->getEtag();

        $data = $this->normalizeFlagDefinitionData($payload);
        $this->applyFlagDefinitions($data, true);
        $this->storeFlagDefinitionsInCacheProvider($data);
    }

    /**
     * Warn about flags whose definition local evaluation cannot resolve. Each flag is warned about
     * once per client until its definition changes. Cache loads reconcile history without emitting
     * warnings on every PHP-FPM request.
     *
     * @param bool $emitWarnings Whether this load fetched a fresh API response.
     * @return void
     */
    private function warnAboutUnresolvableFlags(bool $emitWarnings): void
    {
        if (!$emitWarnings && $this->warnedUnresolvableFlags === []) {
            return;
        }

        $flagKeysByReason = [
            UnresolvedFlagReason::EXPERIENCE_CONTINUITY => [],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION => [],
        ];
        // Rebuilt from the current definitions, so deleted, resolvable or client-only flags are
        // forgotten and warn again if they later return to an eligible unresolvable definition.
        $warnedFlags = [];
        $uncheckedFlags = [];
        foreach ($this->featureFlags as $flag) {
            if (
                !is_array($flag) || !is_string($flag['key'] ?? null)
                || ($flag['evaluation_runtime'] ?? null) === 'client'
            ) {
                continue;
            }
            try {
                $reason = FeatureFlag::getDefinitionUnresolvedReason(
                    $flag,
                    $this->featureFlagsByKey,
                    $this->cohorts,
                    $this->groupTypeMapping
                );
            } catch (Throwable $throwable) {
                // A malformed definition must not stop the load or the warning for the other flags.
                $uncheckedFlags[] = $flag['key'];
                continue;
            }
            if ($reason === null) {
                continue;
            }
            $fingerprint = ($flag['version'] ?? '') . ':'
                . sha1(serialize($this->sortFlagDefinitionKeys($flag))) . ':' . $reason;
            $alreadyWarned = ($this->warnedUnresolvableFlags[$flag['key']] ?? null) === $fingerprint;
            if ($emitWarnings || $alreadyWarned) {
                $warnedFlags[$flag['key']] = $fingerprint;
            }
            if ($emitWarnings && !$alreadyWarned) {
                $flagKeysByReason[$reason][] = $flag['key'];
            }
        }
        $this->warnedUnresolvableFlags = $warnedFlags;
        if (!$emitWarnings) {
            return;
        }

        $experienceContinuityFlags = $flagKeysByReason[UnresolvedFlagReason::EXPERIENCE_CONTINUITY];
        if (count($experienceContinuityFlags) > 0) {
            $this->logWarning(sprintf(
                'You are using local evaluation but %d flag(s) have experience continuity enabled and cannot be '
                . 'resolved locally (reason: %s): %s. Experience continuity is incompatible with local evaluation '
                . 'and causes a server request on every evaluation of these flags. To evaluate them locally, '
                . 'disable experience continuity on these flags in PostHog; with onlyEvaluateLocally: true they '
                . 'are left unresolved.',
                count($experienceContinuityFlags),
                UnresolvedFlagReason::EXPERIENCE_CONTINUITY,
                implode(', ', $experienceContinuityFlags)
            ));
        }

        $unsupportedDefinitionFlags = $flagKeysByReason[UnresolvedFlagReason::UNSUPPORTED_DEFINITION];
        if (count($unsupportedDefinitionFlags) > 0) {
            $this->logWarning(sprintf(
                'You are using local evaluation but %d flag(s) use something local evaluation does not support, '
                . 'such as a static cohort, an unknown operator or filter type, a malformed value, or a missing '
                . 'or circular flag dependency (reason: %s): %s. Evaluating these flags falls back to a server '
                . 'request when evaluation reaches that part. To evaluate them locally, change these flags in '
                . 'PostHog or upgrade posthog-php.',
                count($unsupportedDefinitionFlags),
                UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
                implode(', ', $unsupportedDefinitionFlags)
            ));
        }

        if (count($uncheckedFlags) > 0) {
            $this->logWarning(sprintf(
                'You are using local evaluation but the SDK could not check the definition of %d flag(s) '
                . 'because it is malformed: %s. Evaluating these flags can fall back to a server request.',
                count($uncheckedFlags),
                implode(', ', $uncheckedFlags)
            ));
        }
    }

    /**
     * Sort object keys recursively for warning deduplication without changing condition list order.
     *
     * @param array<mixed> $definition
     * @return array<mixed>
     */
    private function sortFlagDefinitionKeys(array $definition): array
    {
        if (!array_is_list($definition)) {
            ksort($definition, SORT_STRING);
        }
        foreach ($definition as $key => $value) {
            if (is_array($value)) {
                $definition[$key] = $this->sortFlagDefinitionKeys($value);
            }
        }
        return $definition;
    }

    /**
     * Normalize API flag definition data using SDK defaults for optional fields.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalizeFlagDefinitionData(array $data): array
    {
        return [
            'flags' => isset($data['flags']) && is_array($data['flags']) ? $data['flags'] : [],
            'group_type_mapping' => isset($data['group_type_mapping']) && is_array($data['group_type_mapping'])
                ? $data['group_type_mapping']
                : [],
            'cohorts' => isset($data['cohorts']) && is_array($data['cohorts']) ? $data['cohorts'] : [],
            'minimal_flag_called_events' => ($data['minimal_flag_called_events'] ?? null) === true,
            'property_matching_version' => $data['property_matching_version'] ?? 1,
        ];
    }

    /**
     * Validate cached flag definition data from an external cache provider.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function normalizeFlagDefinitionCacheData(array $data): ?array
    {
        if (!array_key_exists('flags', $data) || !is_array($data['flags'])) {
            return null;
        }

        $hasSnakeCaseGroupTypeMapping = array_key_exists('group_type_mapping', $data);
        $hasCamelCaseGroupTypeMapping = array_key_exists('groupTypeMapping', $data);
        if (!$hasSnakeCaseGroupTypeMapping && !$hasCamelCaseGroupTypeMapping) {
            return null;
        }

        $groupTypeMapping = $hasSnakeCaseGroupTypeMapping
            ? $data['group_type_mapping']
            : $data['groupTypeMapping'];
        if (!is_array($groupTypeMapping)) {
            return null;
        }

        if (!array_key_exists('cohorts', $data) || !is_array($data['cohorts'])) {
            return null;
        }

        return [
            'flags' => $data['flags'],
            'group_type_mapping' => $groupTypeMapping,
            'cohorts' => $data['cohorts'],
            'minimal_flag_called_events' => ($data['minimal_flag_called_events'] ?? null) === true,
            'property_matching_version' => $data['property_matching_version'] ?? 1,
        ];
    }

    /**
     * Apply flag definitions to in-memory state.
     *
     * @param array<string, mixed> $data
     * @param bool $emitWarnings Whether this load fetched a fresh API response.
     * @return void
     */
    private function applyFlagDefinitions(array $data, bool $emitWarnings): void
    {
        $this->featureFlags = $data['flags'];
        $this->groupTypeMapping = $data['group_type_mapping'];
        $this->cohorts = $data['cohorts'];
        $this->propertyMatchingVersion = $data['property_matching_version'];
        $this->minimalFlagCalledEvents = $data['minimal_flag_called_events'];

        // Build flags by key dictionary for dependency resolution
        $this->featureFlagsByKey = [];
        foreach ($this->featureFlags as $flag) {
            if (is_array($flag) && array_key_exists('key', $flag)) {
                $this->featureFlagsByKey[$flag['key']] = $flag;
            }
        }

        $this->flagDefinitionsLoaded = true;
        $this->warnAboutUnresolvableFlags($emitWarnings);
    }

    /**
     * Store fetched flag definitions in the configured external cache provider.
     *
     * @param array<string, mixed> $data
     * @return void
     */
    private function storeFlagDefinitionsInCacheProvider(array $data): void
    {
        if ($this->flagDefinitionCacheProvider === null) {
            return;
        }

        try {
            $this->flagDefinitionCacheProvider->onFlagDefinitionsReceived($data);
        } catch (Throwable $throwable) {
            $this->logFlagDefinitionCacheWarning(
                'Cache provider store error: ' . $throwable->getMessage()
            );
        }
    }

    /**
     * Whether this client has successfully loaded a complete flag definition set.
     *
     * @return bool
     */
    private function hasFlagDefinitionsLoaded(): bool
    {
        return $this->flagDefinitionsLoaded;
    }

    /**
     * Release resources held by the configured external cache provider.
     *
     * @return void
     */
    private function shutdownFlagDefinitionCacheProvider(): void
    {
        if ($this->flagDefinitionCacheProvider === null || $this->flagDefinitionCacheProviderShutdown) {
            return;
        }

        try {
            $this->flagDefinitionCacheProvider->shutdown();
        } catch (Throwable $throwable) {
            $this->logFlagDefinitionCacheWarning(
                'Cache provider shutdown error: ' . $throwable->getMessage()
            );
        } finally {
            $this->flagDefinitionCacheProviderShutdown = true;
        }
    }

    /**
     * Emit a non-fatal warning for flag definition cache provider failures.
     *
     * @param string $message Warning message without the SDK prefix.
     * @return void
     */
    private function logFlagDefinitionCacheWarning(string $message): void
    {
        $this->logWarning('Flag definition cache warning: ' . $message);
    }

    /**
     * Fetch local feature flag definitions from the PostHog API.
     *
     * @return HttpResponse Raw HTTP response, including ETag metadata when available.
     *     Returns a 401 response without making a request when no secret key is configured.
     */
    public function localFlags(): HttpResponse
    {
        if ($this->isDisabled()) {
            return new HttpResponse(
                json_encode([
                    'flags' => [],
                    'group_type_mapping' => [],
                    'cohorts' => [],
                ]),
                200
            );
        }

        if ($this->secretKey === null) {
            $message = 'A secret key is required to fetch flag definitions from PostHog';
            $this->logWarning($message);
            return new HttpResponse($message, 401);
        }

        $headers = [
            // Send user agent in the form of {library_name}/{library_version} as per RFC 7231.
            "User-Agent: " . $this->options['library_name'] . "/" . $this->options['library_version'],
            "Authorization: Bearer " . $this->secretKey
        ];

        // Add If-None-Match header if we have a cached ETag
        if ($this->flagsEtag !== null) {
            $headers[] = "If-None-Match: " . $this->flagsEtag;
        }

        return $this->httpClient->sendRequest(
            '/flags/definitions?send_cohorts&token=' . $this->apiKey,
            null,
            $headers,
            [
                'includeEtag' => true
            ]
        );
    }

    /**
     * Get the current cached ETag for feature flag definitions
     *
     * @return string|null
     */
    public function getFlagsEtag(): ?string
    {
        return $this->flagsEtag;
    }

    /**
     * Normalize feature flags response to ensure consistent format.
     * Decodes JSON, checks for quota limits, and transforms v4 to v3 format.
     *
     * @param string $response The raw JSON response
     * @return array The normalized response
     * @throws HttpException On invalid JSON or quota limit
     */
    private function normalizeFeatureFlags(string $response): array
    {
        $decoded = json_decode($response, true);

        if (!is_array($decoded)) {
            throw new HttpException(
                HttpException::API_ERROR,
                0,
                "Invalid JSON response"
            );
        }

        // Check for quota limit in response body
        if (
            isset($decoded['quotaLimited'])
            && is_array($decoded['quotaLimited'])
            && in_array('feature_flags', $decoded['quotaLimited'])
        ) {
            throw new HttpException(
                HttpException::QUOTA_LIMITED,
                0,
                "Feature flags quota limited"
            );
        }

        if (isset($decoded['flags']) && !empty($decoded['flags'])) {
            // This is a v4 response, we need to transform it to a v3 response for backwards compatibility
            $transformedFlags = [];
            $transformedPayloads = [];
            foreach ($decoded['flags'] as $key => $flag) {
                // Skip flags that failed evaluation to avoid overwriting cached values
                if (isset($flag['failed']) && $flag['failed']) {
                    continue;
                }
                if ($flag['variant'] !== null) {
                    $transformedFlags[$key] = $flag['variant'];
                } else {
                    $transformedFlags[$key] = $flag['enabled'] ?? false;
                }
                if (isset($flag['metadata']['payload'])) {
                    $transformedPayloads[$key] = $flag['metadata']['payload'];
                }
            }
            $decoded['featureFlags'] = $transformedFlags;
            $decoded['featureFlagPayloads'] = $transformedPayloads;
        }

        return $decoded;
    }

    /**
     * Fetch feature flags from the PostHog API.
     *
     * @param string $distinctId The user's distinct ID.
     * @param array<string, mixed> $groups Group identifiers.
     * @param array<string, mixed> $personProperties Person properties for flag evaluation.
     * @param array<string, array<string, mixed>> $groupProperties Group properties for flag evaluation.
     * @param bool|null $disableGeoip Override GeoIP enrichment; null inherits the client setting.
     * @param list<string>|null $flagKeys Optional list of flag keys to evaluate.
     * @param list<string>|null $personPropertyKeysKnownAbsent Person property keys known to be absent for
     *     this evaluation. See evaluateFlags().
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent Group property keys known to be
     *     absent, by group type name. See evaluateFlags().
     * @return array<string, mixed> The normalized feature flags response.
     */
    public function flags(
        string $distinctId,
        array $groups = array(),
        array $personProperties = [],
        array $groupProperties = [],
        ?bool $disableGeoip = null,
        ?array $flagKeys = null,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null
    ): array {
        try {
            return $this->requestFlags(
                $distinctId,
                $groups,
                $personProperties,
                $groupProperties,
                $disableGeoip,
                $flagKeys,
                $personPropertyKeysKnownAbsent,
                $groupPropertyKeysKnownAbsent
            );
        } catch (HttpException $e) {
            error_log('[PostHog][Client] Unable to fetch feature flags: ' . $e->getMessage());
            return $this->emptyFlagsResponse();
        }
    }

    /**
     * @param list<string>|null $personPropertyKeysKnownAbsent
     * @param array<string, list<string>>|null $groupPropertyKeysKnownAbsent
     * @return array<string, mixed>
     * @throws HttpException On network errors, API errors, or quota limits.
     * @throws InvalidArgumentException When a known-absent list is invalid.
     */
    private function requestFlags(
        string $distinctId,
        array $groups = array(),
        array $personProperties = [],
        array $groupProperties = [],
        ?bool $disableGeoip = null,
        ?array $flagKeys = null,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null
    ): array {
        KnownAbsentKeys::assertValid($personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent);
        if ($this->isDisabled()) {
            return $this->emptyFlagsResponse();
        }

        $payload = array(
            'api_key' => $this->apiKey,
            'distinct_id' => $distinctId,
            'groups' => empty($groups) ? (object) [] : $groups,
            'person_properties' => empty($personProperties) ? (object) [] : $personProperties,
            'group_properties' => empty($groupProperties) ? (object) [] : $groupProperties,
            'geoip_disable' => $disableGeoip ?? $this->options['disableGeoip'],
        );

        if ($flagKeys !== null) {
            $payload["flag_keys_to_evaluate"] = array_values($flagKeys);
        }

        if ($deviceId !== null && $deviceId !== '') {
            $payload["device_id"] = $deviceId;
        }

        if (!empty($personPropertyKeysKnownAbsent)) {
            $payload["person_property_keys_known_absent"] = array_values($personPropertyKeysKnownAbsent);
        }

        $groupKeysKnownAbsent = array_map('array_values', array_filter($groupPropertyKeysKnownAbsent ?? []));
        if (!empty($groupKeysKnownAbsent)) {
            $payload["group_property_keys_known_absent"] = (object) $groupKeysKnownAbsent;
        }

        $httpResponse = $this->sendFeatureFlagsRequest($payload);

        $responseCode = $httpResponse->getResponseCode();
        $curlErrno = $httpResponse->getCurlErrno();

        if ($responseCode === 0) {
            // CURLE_OPERATION_TIMEDOUT (28)
            // https://curl.se/libcurl/c/libcurl-errors.html
            if ($curlErrno === 28) {
                throw new HttpException(
                    HttpException::TIMEOUT,
                    0,
                    "Request timed out"
                );
            }
            // Consider everything else a connection error
            // CURLE_COULDNT_RESOLVE_HOST (6)
            // CURLE_COULDNT_CONNECT (7)
            // CURLE_WEIRD_SERVER_REPLY (8)
            // etc.
            throw new HttpException(
                HttpException::CONNECTION_ERROR,
                0,
                "Connection error (curl errno: {$curlErrno})"
            );
        }

        if ($responseCode >= 400) {
            throw new HttpException(
                HttpException::API_ERROR,
                $responseCode,
                "API error: HTTP {$responseCode}"
            );
        }

        $response = $this->normalizeFeatureFlags($httpResponse->getResponse());
        // Only gated projects receive the field on v2 responses, so absence means off.
        $this->minimalFlagCalledEvents = ($response['minimalFlagCalledEvents'] ?? null) === true;

        return $response;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendFeatureFlagsRequest(array $payload): HttpResponse
    {
        $backoff = self::FLAGS_RETRY_INITIAL_BACKOFF_MS;
        $requestPayload = json_encode($payload);
        $retries = 0;

        while (true) {
            $httpResponse = $this->httpClient->sendRequest(
                '/flags/?v=2',
                $requestPayload,
                [
                    // Send user agent in the form of {library_name}/{library_version} as per RFC 7231.
                    "User-Agent: " . $this->options['library_name'] . "/" . $this->options['library_version'],
                ],
                [
                    "shouldRetry" => false,
                    "timeout" => $this->featureFlagsRequestTimeout
                ]
            );

            if (
                $retries >= $this->featureFlagRequestMaxRetries
                || !$this->shouldRetryFeatureFlagsRequest($httpResponse)
            ) {
                return $httpResponse;
            }

            $retries++;
            usleep(min($backoff, $this->maximumBackoffDurationMs) * 1000);
            $backoff = min($backoff * 2, $this->maximumBackoffDurationMs);
        }
    }

    private function shouldRetryFeatureFlagsRequest(HttpResponse $httpResponse): bool
    {
        $responseCode = $httpResponse->getResponseCode();

        if ($responseCode === 0) {
            return $this->isRetryableFlagsCurlError($httpResponse->getCurlErrno());
        }

        return $this->isRetryableFlagsStatusCode($responseCode);
    }

    private function isRetryableFlagsCurlError(int $curlErrno): bool
    {
        // Match Ruby's transient subset: timeouts, connection resets/receive failures,
        // and empty replies/EOF. Do not retry refused connections or DNS failures.
        return in_array($curlErrno, [28, 52, 56], true);
    }

    private function isRetryableFlagsStatusCode(int $statusCode): bool
    {
        return in_array($statusCode, [502, 504], true);
    }

    /** @return array{featureFlags: array<string, mixed>, featureFlagPayloads: array<string, mixed>, flags: array<string, mixed>} */
    private function emptyFlagsResponse(): array
    {
        return [
            'featureFlags' => [],
            'featureFlagPayloads' => [],
            'flags' => [],
        ];
    }

    /**
     * Aliases from one user id to another.
     *
     * @param array{
     *     distinctId?: string,
     *     distinct_id?: string,
     *     alias: string,
     *     properties?: array<string, mixed>,
     *     timestamp?: int|float|string|null,
     *     disableGeoip?: bool
     * } $message Integer and float timestamps are Unix epoch seconds; strings must be parseable.
     *     Null or invalid values use the current SDK time. Timestamps are converted to the equivalent
     *     UTC instant before serialization. `disableGeoip` overrides the client setting.
     * @return bool Whether the alias call succeeded.
     */
    public function alias(array $message)
    {
        if ($this->isDisabled()) {
            return false;
        }

        $message = $this->message($message);
        $message["event"] = '$create_alias';
        unset($message["send_feature_flags"]);

        $message['properties']['distinct_id'] = $message['distinct_id'];
        $message['properties']['alias'] = $message['alias'];

        $message['distinct_id'] = null;
        unset($message['alias']);

        $message = $this->applyBeforeSend($message);
        if ($message === null) {
            return false;
        }

        return $this->consumer->alias($message);
    }

    /**
     * Queue a raw, already-prepared message.
     *
     * @param array<string, mixed> $message Prepared message payload. If a top-level `uuid` is supplied
     *     it must be a valid UUID; invalid values are replaced with a generated UUID v4.
     * @return mixed Whether the underlying consumer accepted the message.
     */
    public function raw(array $message)
    {
        if ($this->isDisabled()) {
            return false;
        }

        return $this->consumer->enqueue($this->normalizeMessageUuid($message));
    }

    /**
     * Flush any async consumers.
     *
     * @return bool True if flushed successfully.
     */
    public function flush()
    {
        if (method_exists($this->consumer, 'flush')) {
            return $this->consumer->flush();
        }

        return true;
    }

    /**
     * Formats a timestamp by making sure it is set
     * and converting it to ISO 8601 without discarding fractional seconds.
     *
     * Integer and float values are Unix epoch seconds, including zero. Strings are parsed as dates.
     * Null, empty, and invalid inputs use the SDK clock.
     *
     * @param mixed $ts
     */
    private function formatTime($ts): string
    {
        if (null === $ts || '' === $ts) {
            return $this->formatDateTime(Clock::get()->now());
        }

        if (false !== filter_var($ts, FILTER_VALIDATE_INT)) {
            return $this->formatUnixTimestamp((int)$ts);
        }

        // Anything else try to parse as a date string.
        if (false === filter_var($ts, FILTER_VALIDATE_FLOAT)) {
            if (is_string($ts)) {
                try {
                    return $this->formatDateTime(new \DateTimeImmutable($ts));
                } catch (\Exception) {
                    return $this->formatDateTime(Clock::get()->now());
                }
            }

            return $this->formatDateTime(Clock::get()->now());
        }

        // date() only accepts integer timestamps, so use DateTimeImmutable for microtime(true).
        $date = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float)$ts));
        if (false === $date) {
            return $this->formatUnixTimestamp((int)$ts);
        }

        return $this->formatDateTime($date);
    }

    /**
     * Format a Unix timestamp in UTC.
     */
    private function formatUnixTimestamp(int $timestamp): string
    {
        return $this->formatDateTime((new \DateTimeImmutable())->setTimestamp($timestamp));
    }

    /**
     * Format in UTC, including microseconds when present.
     */
    private function formatDateTime(\DateTimeInterface $date): string
    {
        $date = \DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new \DateTimeZone('UTC'));
        $format = '000000' === $date->format('u') ? 'Y-m-d\\TH:i:sP' : 'Y-m-d\\TH:i:s.uP';

        return $date->format($format);
    }

    /**
     * Run a callback with request context applied to all captures in the callback.
     *
     * Prefer this over enterContext() whenever the work can be wrapped in a callback: the
     * previous context is restored when the callback returns or throws.
     *
     * @param array{
     *     distinctId?: string,
     *     distinct_id?: string,
     *     sessionId?: string,
     *     session_id?: string,
     *     properties?: array<string, mixed>
     * } $data
     * @param callable $fn Callback to run while the context is active.
     * @param array{fresh?: bool} $options Use `fresh => true` to avoid inheriting the current context.
     * @return mixed
     * @throws \Throwable Re-throws any exception thrown by $fn after restoring context.
     */
    public function withContext(array $data, callable $fn, array $options = []): mixed
    {
        return RequestContext::withContext($data, function () use ($fn): mixed {
            Internal\SpanContext::enrichCurrent($this);
            return $fn();
        }, $options, $this->contextKey());
    }

    /**
     * Apply request context until the returned scope is closed.
     *
     * Use this only when the work starts and ends in separate callbacks, such as framework
     * lifecycle events or before/after middleware hooks; otherwise prefer withContext().
     * Retain the returned scope: discarding it immediately closes the context.
     * Close the scope on every exit path, including failures. An unclosed scope leaks its context
     * into later work until the scope is garbage-collected. Closing a scope is idempotent.
     *
     * ```php
     * // Job started callback
     * $this->scope = $client->enterContext(['distinctId' => $userId]);
     *
     * // Job finished or failed callback
     * $this->scope?->close();
     * $this->scope = null;
     * ```
     *
     * @param array{
     *     distinctId?: string,
     *     distinct_id?: string,
     *     sessionId?: string,
     *     session_id?: string,
     *     properties?: array<string, mixed>
     * } $data
     * @param array{fresh?: bool} $options Use `fresh => true` to avoid inheriting the current context.
     */
    public function enterContext(array $data, array $options = []): ContextScope
    {
        $scope = RequestContext::enterContext($data, $options, $this->contextKey());
        Internal\SpanContext::enrichCurrent($this);
        // The bound closure keeps this client alive so its context key cannot be reused before close.
        return new ContextScope(function () use ($scope): void {
            $scope->close();
        });
    }

    /**
     * Get the currently active request context for this client, if any.
     *
     * @return array{distinctId?: string|null, sessionId?: string|null, properties: array<string, mixed>}|null
     */
    public function getContext(): ?array
    {
        return RequestContext::getContext($this->contextKey());
    }

    /**
     * Extract PostHog frontend tracing context from HTTP headers.
     *
     * @param array<string, mixed> $headers HTTP headers, including $_SERVER-style HTTP_* keys.
     * @return array{distinctId?: string|null, sessionId?: string|null, properties: array<string, mixed>}
     */
    public function contextFromHeaders(array $headers): array
    {
        return RequestContext::contextFromHeaders($headers);
    }

    private function contextKey(): int
    {
        return spl_object_id($this);
    }

    private function resolveDistinctId(?string $distinctId): string
    {
        if ($distinctId !== null && $distinctId !== '') {
            return $distinctId;
        }

        return RequestContext::getDistinctId($this->contextKey()) ?? '';
    }

    private function warnMissingDistinctId(string $operation): void
    {
        if (isset($this->missingDistinctIdWarnings[$operation])) {
            return;
        }

        $this->missingDistinctIdWarnings[$operation] = true;
        $this->logWarning(
            "$operation requires distinctId — pass it explicitly or use withContext()."
        );
    }

    private function shouldApplyCaptureContext(array $msg): bool
    {
        return ($msg['event'] ?? null) !== '$groupidentify';
    }

    /**
     * Apply request context to capture-like events only. Identification, alias,
     * and group identify calls must keep explicit identity/properties to avoid
     * accidentally mutating the wrong entity from ambient request state.
     *
     * @param array $msg
     * @return array
     */
    private function applyCaptureContext(array $msg, bool &$usedGeneratedPersonlessDistinctId): array
    {
        if (!isset($msg["properties"]) || !is_array($msg["properties"])) {
            $msg["properties"] = array();
        }

        $explicitDistinctId = $this->hasExplicitCaptureDistinctId($msg);

        $context = RequestContext::getContext($this->contextKey());
        $msg["properties"] = array_merge($context['properties'] ?? [], $msg["properties"]);

        if (
            isset($context['sessionId'])
            && !array_key_exists('$session_id', $msg["properties"])
        ) {
            $msg["properties"]['$session_id'] = $context['sessionId'];
        }

        if (!$explicitDistinctId && isset($context['distinctId']) && (string) $context['distinctId'] !== '') {
            $msg["distinct_id"] = $context['distinctId'];
            $explicitDistinctId = true;
        }

        if (!$explicitDistinctId) {
            $msg["distinct_id"] = Uuid::v4();
            $usedGeneratedPersonlessDistinctId = true;
            if (!array_key_exists('$process_person_profile', $msg["properties"])) {
                $msg["properties"]['$process_person_profile'] = false;
            }
        }

        return $msg;
    }

    private function hasExplicitCaptureDistinctId(array &$msg): bool
    {
        if (array_key_exists("distinctId", $msg)) {
            if (is_scalar($msg["distinctId"]) && (string) $msg["distinctId"] !== '') {
                return true;
            }

            unset($msg["distinctId"]);
        }

        if (array_key_exists("distinct_id", $msg)) {
            if (is_scalar($msg["distinct_id"]) && (string) $msg["distinct_id"] !== '') {
                return true;
            }

            unset($msg["distinct_id"]);
        }

        return false;
    }

    private function normalizeMessageUuid(array $msg): array
    {
        if (!array_key_exists('uuid', $msg) || !$this->isValidUuid($msg['uuid'])) {
            $msg['uuid'] = Uuid::v4();
        }

        return $msg;
    }

    private function isValidUuid(mixed $uuid): bool
    {
        if (!is_string($uuid)) {
            return false;
        }

        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $uuid
        ) === 1;
    }

    /**
     * Add common fields to the given `message`
     *
     * @param array $msg
     * @return array
     */
    private function message($msg)
    {
        if (!isset($msg["properties"]) || !is_array($msg["properties"])) {
            $msg["properties"] = array();
        }

        if (($msg['disableGeoip'] ?? $this->options['disableGeoip']) === true) {
            $msg['properties']['$geoip_disable'] = true;
        }
        unset($msg['disableGeoip']);

        $legacyLibrary = $msg["library"] ?? null;
        $legacyLibraryVersion = $msg["library_version"] ?? null;
        $legacyLibraryConsumer = $msg["library_consumer"] ?? null;

        unset($msg["type"], $msg["library"], $msg["library_version"], $msg["library_consumer"]);

        if (!array_key_exists('$lib', $msg["properties"])) {
            $msg["properties"]['$lib'] = is_scalar($legacyLibrary)
                && (string) $legacyLibrary !== ''
                ? (string) $legacyLibrary
                : $this->options['library_name'];
        }

        if (!array_key_exists('$lib_version', $msg["properties"])) {
            $msg["properties"]['$lib_version'] = is_scalar($legacyLibraryVersion)
                && (string) $legacyLibraryVersion !== ''
                ? (string) $legacyLibraryVersion
                : $this->options['library_version'];
        }

        if (!array_key_exists('$lib_consumer', $msg["properties"])) {
            $msg["properties"]['$lib_consumer'] = is_scalar($legacyLibraryConsumer)
                && (string) $legacyLibraryConsumer !== ''
                ? (string) $legacyLibraryConsumer
                : $this->consumer->getConsumer();
        }

        if ($this->releaseId !== null && !array_key_exists('$release_id', $msg["properties"])) {
            $msg["properties"]['$release_id'] = $this->releaseId;
        }

        // When running as a server SDK (the default), tag events as server-side so
        // PostHog does not attribute the host machine's device/OS to the event.
        // Set the `is_server` option to false when using posthog-php as a
        // client/CLI so the device OS is attributed normally.
        if (($this->options['is_server'] ?? true) === true) {
            $msg["properties"]['$is_server'] = true;
        }

        if (isset($msg["distinctId"])) {
            $msg["distinct_id"] = $msg["distinctId"];
            unset($msg["distinctId"]);
        }

        if (isset($msg["sendFeatureFlags"])) {
            $msg["send_feature_flags"] = $msg["sendFeatureFlags"];
            unset($msg["sendFeatureFlags"]);
        }

        if (!isset($msg["groups"])) {
            $msg["groups"] = [];
        }

        if (!isset($msg["timestamp"])) {
            $msg["timestamp"] = null;
        }
        $msg["timestamp"] = $this->formatTime($msg["timestamp"]);

        return $msg;
    }

    /**
     * The groups as a `/flags` request carries them: a key that is an object, such as a UUID, becomes its JSON value.
     * An object that can't be encoded stays as it is, and counts as no group key.
     */
    private static function groupsAsSent(array $groups): array
    {
        return array_map(static function (mixed $key): mixed {
            if (!$key instanceof \JsonSerializable && !$key instanceof \BackedEnum) {
                return $key;
            }
            try {
                return json_decode(json_encode($key, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return $key;
            }
        }, $groups);
    }

    private function addLocalPersonAndGroupProperties(
        array $groups,
        array $personProperties,
        array $groupProperties
    ): array {
        $allGroupProperties = [];
        if (count($groups) > 0) {
            foreach ($groups as $groupName => $groupValue) {
                $allGroupProperties[$groupName] = array_merge(
                    ["\$group_key" => $groupValue],
                    $groupProperties[$groupName] ?? []
                );
            }
        }

        return [$personProperties, $allGroupProperties];
    }
}
