<?php

namespace PostHog\Laravel;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher;
use PostHog\Client;
use PostHog\ContextScope;
use PostHog\FeatureFlagEvaluations;
use PostHog\FeatureFlagResult;
use PostHog\Internal\KnownAbsentKeys;
use PostHog\Laravel\Delivery\QueuedConsumer;
use Throwable;

class PostHog
{
    public const VERSION = '0.8.2';

    private ?Client $client = null;
    private ?bool $disabled = null;
    /** @var list<array{?bool, ?bool}> Manager override, then the client's own state when it existed. */
    private array $disabledScopes = [];
    private ?int $definitionsLoadedAt = null;

    public function __construct(protected Container $app)
    {
    }

    public function enabled(): bool
    {
        return $this->configured() && !($this->client?->isDisabled() ?? $this->disabledSetting());
    }

    /**
     * Turn PostHog off or back on for the rest of the current request, job or command. The manager
     * is scoped, so Octane and queue workers start each request or job with the configured state.
     * While disabled, nothing is captured, autocapture and context collection stop, and flag
     * evaluation returns defaults. Use `posthog.enabled` to turn PostHog off for every request.
     */
    public function setDisabled(bool $disabled): void
    {
        $this->applyDisabled($disabled);
    }

    /**
     * Also true when `posthog.enabled` is false or there is no project token, which setDisabled(false)
     * can't change.
     */
    public function isDisabled(): bool
    {
        return !$this->enabled();
    }

    /** @internal Save the caller's runtime disabled state when a command or synchronous job starts. */
    public function enterDisabledScope(): void
    {
        $this->disabledScopes[] = [$this->disabled, $this->client?->isDisabled()];
    }

    /** @internal Restore the caller's runtime disabled state when that command or job ends. */
    public function leaveDisabledScope(): void
    {
        if ($this->disabledScopes !== []) {
            [$disabled, $clientDisabled] = array_pop($this->disabledScopes);
            $this->applyDisabled($disabled, $clientDisabled);
        }
    }

    private function applyDisabled(?bool $disabled, ?bool $clientDisabled = null): void
    {
        $wasEnabled = $this->enabled();
        $this->disabled = $disabled;
        $this->client?->setDisabled($clientDisabled ?? $this->disabledSetting());
        if ($this->enabled() !== $wasEnabled) {
            Features\PennantCache::flush();
        }
    }

    protected function disabledSetting(): bool
    {
        return $this->disabled ?? (bool) $this->app['config']->get('posthog.sdk.disabled', false);
    }

    /** @internal Whether `posthog.enabled` is on and a project token is set, ignoring the runtime switch. */
    public function configured(): bool
    {
        return (bool) $this->app['config']->get('posthog.enabled', true)
            && ProjectToken::fromConfig($this->app['config']->get('posthog', [])) !== null;
    }

    public function client(): Client
    {
        if ($this->client !== null) {
            return $this->client;
        }
        if (!$this->configured()) {
            return $this->client = new Client(null, ['consumer' => 'noop'], loadFeatureFlags: false);
        }
        $config = $this->app['config']->get('posthog', []);
        $token = ProjectToken::fromConfig($config);
        $options = $config['sdk'] ?? [];
        $options += ['disableGeoip' => true];
        $options['disabled'] = $this->disabledSetting();
        $options['host'] = $config['host'] ?? 'https://us.i.posthog.com';
        // Laravel owns reporting and process-wide PHP handlers.
        $options['error_tracking'] = array_replace($options['error_tracking'] ?? [], [
            'enabled' => false,
        ]);
        foreach (['before_send', 'error_handler', 'flag_definition_cache_provider'] as $key) {
            if (isset($options[$key]) && is_string($options[$key])) {
                $options[$key] = $this->app->make($options[$key]);
            }
        }
        if (isset($options['error_handler'])) {
            $options['error_handler'] = Closure::fromCallable($options['error_handler']);
        }
        if (!isset($options['flag_definition_cache_provider']) && ($config['flag_cache']['enabled'] ?? false)) {
            $options['flag_definition_cache_provider'] = $this->app->make(FlagDefinitionCacheProvider::class);
        }
        $laravelQueue = $config['laravel_queue'] ?? [];
        $queuedConsumer = ($laravelQueue['enabled'] ?? false) && ($options['consumer'] ?? null) !== 'noop'
            ? new QueuedConsumer(
                $token,
                $options,
                $this->app->make(Dispatcher::class),
                $laravelQueue,
                $this->app,
            )
            : null;
        return $this->client = new LaravelClient(
            $token,
            $options,
            $config['release_id'] ?? null,
            $config['secret_key'] ?? null,
            $queuedConsumer,
        );
    }

    public function capture(
        string|array $event,
        array $properties = [],
        ?string $distinctId = null,
        array $groups = [],
    ): bool {
        $message = is_array($event) ? $event : ['event' => $event, 'properties' => $properties];
        if ($distinctId !== null) {
            $message['distinctId'] = $distinctId;
        }
        if ($groups !== []) {
            $message['groups'] = $groups;
        }
        return $this->message('capture', $message);
    }

    public function identify(array $message): bool
    {
        return $this->message('identify', $message);
    }

    public function alias(array $message): bool
    {
        return $this->message('alias', $message);
    }

    public function groupIdentify(array $message): bool
    {
        return $this->message('groupIdentify', $message);
    }

    protected function message(string $method, array $message): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        $data = $this->app->make(Context::class)->data();
        if (isset($data['groups']) && !array_key_exists('groups', $message)) {
            $message['groups'] = $data['groups'];
        }
        return $this->client()->withContext(
            $data,
            fn () => (bool) $this->client()->$method($message),
            ['fresh' => true],
        );
    }

    public function captureException(
        Throwable|string $exception,
        ?string $distinctId = null,
        array $properties = [],
        array $options = [],
    ): bool {
        if (!$this->enabled()) {
            return false;
        }
        $data = $this->app->make(Context::class)->data();
        $properties += isset($data['groups']) ? ['$groups' => $data['groups']] : [];
        return $this->client()->withContext(
            $data,
            fn () => $this->client()->captureException($exception, $distinctId, $properties, $options),
            ['fresh' => true],
        );
    }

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
        ?string $deviceId = null,
    ): FeatureFlagEvaluations {
        KnownAbsentKeys::assertValid($personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent);
        $context = $this->app->make(Context::class);
        $data = $context->data();
        $distinctId ??= $data['distinctId'] ?? null;
        $groups = $groups ?: ($data['groups'] ?? []);
        $disableGeoip ??= $this->app['config']->get('posthog.sdk.disableGeoip', true);
        $inputs = [
            $distinctId, $groups, $personProperties, $groupProperties, $onlyEvaluateLocally, $disableGeoip, $flagKeys,
            $personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent, $deviceId,
        ];
        if (!$this->enabled() || $distinctId === null || $distinctId === '') {
            // A disabled snapshot is bound to '' so its reads never report, even after re-enabling.
            return new FeatureFlagEvaluations(
                $this->enabled() ? $distinctId ?? '' : '',
                [],
                $groups,
                $this->client(),
                disableGeoip: $disableGeoip,
            );
        }
        return $context->flags(hash('sha256', serialize($inputs)), function () use ($inputs, $flagKeys, $data) {
            if ($flagKeys !== []) {
                $this->loadDefinitionsIfNeeded();
            }
            return $this->client()->withContext(
                $data,
                fn () => $this->client()->evaluateFlags(...$inputs),
                ['fresh' => true],
            );
        });
    }

    private function loadDefinitionsIfNeeded(): void
    {
        $config = $this->app['config']->get('posthog');
        $hasDefinitions = !empty($config['secret_key'])
            || !empty($config['sdk']['flag_definition_cache_provider'])
            || ($config['flag_cache']['enabled'] ?? false);
        $interval = max(1, (int) ($config['flag_cache']['refresh_interval'] ?? 30));
        $refreshDue = $this->definitionsLoadedAt === null || time() - $this->definitionsLoadedAt >= $interval;
        if ($hasDefinitions && $refreshDue) {
            $this->client()->loadFlags();
            $this->definitionsLoadedAt = time();
        }
    }

    public function flush(): bool
    {
        return $this->client !== null ? (bool) $this->client->flush() : false;
    }

    public function shutdown(): bool
    {
        return $this->client !== null ? $this->client->shutdown() : false;
    }

    public function withContext(array $data, callable $fn, array $options = []): mixed
    {
        $scope = $this->enterContext($data, $options);
        try {
            return $fn();
        } catch (Throwable $exception) {
            $this->app->make(ExceptionReporter::class)->rememberContext($exception);
            throw $exception;
        } finally {
            $scope->close();
        }
    }

    public function enterContext(array $data, array $options = []): ContextScope
    {
        $context = $this->app->make(Context::class);
        $client = $this->client();
        $scopes = [];
        $groups = [];
        if (!($options['fresh'] ?? false)) {
            $parent = $context->data();
            $groups = $parent['groups'] ?? [];
            $raw = $client->getContext();
            $scopes[] = $client->enterContext($parent, ['fresh' => true]);
            if ($raw !== null) {
                $scopes[] = $client->enterContext($raw);
            }
        }
        $scopes[] = $client->enterContext($data, $options);
        $resolved = $client->getContext();
        if (array_key_exists('groups', $data)) {
            $groups = $data['groups'];
        }
        if ($groups !== []) {
            $resolved['groups'] = $groups;
        }
        $scope = $context->enterResolvedContext($resolved);
        return new ContextScope(static function () use ($scope, $scopes): void {
            $scope->close();
            foreach (array_reverse($scopes) as $coreScope) {
                $coreScope->close();
            }
        });
    }

    public function getContext(): ?array
    {
        return $this->withContext([], fn () => $this->client()->getContext());
    }

    /** @deprecated Use evaluateFlags()->isEnabled() instead. */
    public function isFeatureEnabled(
        string $key,
        ?string $distinctId = null,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        bool $onlyEvaluateLocally = false,
        bool $sendFeatureFlagEvents = true,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null,
    ): ?bool {
        return $this->callFlagMethod(__FUNCTION__, [
            $key, $distinctId, $groups, $personProperties, $groupProperties,
            $onlyEvaluateLocally, $sendFeatureFlagEvents, $personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent,
            $deviceId,
        ], $distinctId);
    }

    /** @deprecated Use evaluateFlags()->getFlag() instead. */
    public function getFeatureFlag(
        string $key,
        ?string $distinctId = null,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        bool $onlyEvaluateLocally = false,
        bool $sendFeatureFlagEvents = true,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null,
    ): bool|string|null {
        return $this->callFlagMethod(__FUNCTION__, [
            $key, $distinctId, $groups, $personProperties, $groupProperties,
            $onlyEvaluateLocally, $sendFeatureFlagEvents, $personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent,
            $deviceId,
        ], $distinctId);
    }

    /** @deprecated Use evaluateFlags() to read the value and payload from one snapshot. */
    public function getFeatureFlagResult(
        string $key,
        ?string $distinctId = null,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        bool $onlyEvaluateLocally = false,
        bool $sendFeatureFlagEvents = true,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null,
    ): ?FeatureFlagResult {
        return $this->callFlagMethod(__FUNCTION__, [
            $key, $distinctId, $groups, $personProperties, $groupProperties,
            $onlyEvaluateLocally, $sendFeatureFlagEvents, $personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent,
            $deviceId,
        ], $distinctId);
    }

    /**
     * @deprecated Use evaluateFlags()->getFlagPayload() instead.
     *
     * A remote config flag with an encrypted payload is not available here; use
     * getRemoteConfigPayload() for it.
     */
    public function getFeatureFlagPayload(
        string $key,
        ?string $distinctId = null,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null,
    ): mixed {
        return $this->callFlagMethod(__FUNCTION__, [
            $key, $distinctId, $groups, $personProperties, $groupProperties,
            $personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent, $deviceId,
        ], $distinctId);
    }

    /**
     * Fetch the payload of a remote config feature flag by key, with no distinct ID. Use this
     * instead of `evaluateFlags()->getFlagPayload()` (or the deprecated `getFeatureFlagPayload()`)
     * for a remote config flag, and always when its payload is encrypted: flag evaluation leaves a
     * remote config flag with an encrypted payload out of its response. Needs `posthog.secret_key`
     * (`POSTHOG_SECRET_KEY`).
     *
     * See \PostHog\Client::getRemoteConfigPayload() for the key types and failure behavior.
     */
    public function getRemoteConfigPayload(string $key): mixed
    {
        return $this->client()->getRemoteConfigPayload($key);
    }

    public function getAllFlags(
        ?string $distinctId = null,
        array $groups = [],
        array $personProperties = [],
        array $groupProperties = [],
        bool $onlyEvaluateLocally = false,
        ?array $personPropertyKeysKnownAbsent = null,
        ?array $groupPropertyKeysKnownAbsent = null,
        ?string $deviceId = null,
    ): array {
        return $this->callFlagMethod(__FUNCTION__, [
            $distinctId, $groups, $personProperties, $groupProperties, $onlyEvaluateLocally,
            $personPropertyKeysKnownAbsent, $groupPropertyKeysKnownAbsent, $deviceId,
        ], $distinctId);
    }

    public function loadFlags(): void
    {
        $this->client()->loadFlags();
    }

    public function contextFromHeaders(array $headers): array
    {
        return $this->client()->contextFromHeaders($headers);
    }

    private function callFlagMethod(string $method, array $arguments, ?string $distinctId): mixed
    {
        // Every flag method takes the known-absent lists, then the device id, as its last arguments.
        KnownAbsentKeys::assertValid(...array_slice($arguments, -3, 2));
        $data = $this->app->make(Context::class)->data();
        $groupsIndex = $method === 'getAllFlags' ? 1 : 2;
        $arguments[$groupsIndex] = $arguments[$groupsIndex] ?: ($data['groups'] ?? []);
        if ($distinctId === null || $distinctId === '') {
            $distinctId = $data['distinctId'] ?? null;
        }
        if ($this->enabled() && is_string($distinctId) && $distinctId !== '') {
            $this->loadDefinitionsIfNeeded();
        }
        return $this->client()->withContext(
            $data,
            fn () => $this->client()->$method(...$arguments),
            ['fresh' => true],
        );
    }
}
