<?php

// phpcs:disable PSR1.Files.SideEffects
namespace PostHog\Test;

require_once 'test/error_log_mock.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use PostHog\Client;
use PostHog\FeatureFlagEvaluations;
use PostHog\HttpClient;
use PostHog\HttpResponse;
use PostHog\Internal\FlagRecord;
use PostHog\Internal\FlagsResponse;
use stdClass;

/**
 * Reads of the `/flags?v=4` response. The fixtures are copied unchanged from the released contract in
 * PostHog/posthog-sdk-test-harness; `SOURCE.json` names the release.
 */
class FlagsV4ResponseTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/feature_flag_rules_v2/';

    /** @var list<array{path: string, payload: ?string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        global $errorMessages;
        $errorMessages = [];
        $this->calls = [];
    }

    public function testFixturesMatchTheRecordedReleaseDigests(): void
    {
        foreach (self::fixture('SOURCE.json')->files as $name => $file) {
            $this->assertSame($file->sha256, hash_file('sha256', self::FIXTURES . $name), $name);
        }
    }

    public static function readerCases(): iterable
    {
        $fixture = self::fixture('readers.json');
        foreach ($fixture->cases as $case) {
            $response = unserialize(serialize($fixture->templates->{$case->template}));
            foreach ($case->remove ?? [] as $pointer) {
                [$parent, $name] = self::locate($response, $pointer);
                unset($parent->$name);
            }
            foreach ($case->set ?? [] as $pointer => $value) {
                [$parent, $name] = self::locate($response, $pointer);
                $parent->$name = $value;
            }
            yield $case->id => [self::encode($response), $case->reader];
        }
    }

    #[DataProvider('readerCases')]
    public function testReadsTheContractReaderFixtures(string $json, stdClass $expected): void
    {
        $record = FlagsResponse::fromJson($json)->records[$expected->requested_key] ?? null;

        if ($expected->error_code === 'FLAG_NOT_FOUND') {
            $this->assertNull($record);
            return;
        }
        $this->assertNotNull($record);
        $this->assertSame($expected->error_code === 'PARSE_ERROR', $record->unreadableField !== null);
        $this->assertSame($expected->error_code === 'GENERAL', $record->failedOnServer());
        if ($expected->error_code !== 'PARSE_ERROR') {
            $this->assertSame($expected->config_version, $record->configVersion);
        }
        if ($expected->error_code === null) {
            // The fixture's value is what a typed read returns: the caller default for a null value.
            $this->assertEquals($expected->value, $record->value ?? $expected->caller_default);
            $this->assertSame(gettype($expected->value), gettype($record->value ?? $expected->caller_default));
        } else {
            $this->assertNull($record->value);
            $this->assertNull($record->payload);
            $this->assertFalse($record->enabled);
        }
        if (property_exists($expected, 'legacy_payload')) {
            $this->assertEquals($expected->legacy_payload, json_decode($record->payload ?? 'null'));
        }
    }

    public static function typedValueCases(): iterable
    {
        foreach (self::fixture('v2_value_evaluation.json')->cases as $case) {
            if ($case->expected->status === 'success') {
                yield $case->id => [$case->expected->value, $case->legacy];
            }
        }
    }

    /** The getters, snapshot and events read the same from a v4 record and from the older record it replaces. */
    #[DataProvider('typedValueCases')]
    #[IgnoreDeprecations]
    public function testTypedValuesReadLikeTheOlderResponse(mixed $value, stdClass $legacy): void
    {
        // The older response sent a number or object value as a JSON-encoded payload.
        $payload = $legacy->payload === null ? null : (is_string($legacy->payload)
            ? $legacy->payload
            : self::encode($legacy->payload));
        $common = ['key' => 'flag', 'reason' => ['code' => 'c', 'condition_index' => 0, 'description' => 'Matched']];
        $metadata = ['id' => 7, 'version' => 3, 'description' => 'About', 'has_experiment' => true];
        $older = $common + [
            'enabled' => $legacy->enabled,
            'variant' => $legacy->variant,
            'metadata' => $metadata + ['payload' => $payload],
        ];
        $typed = $common + [
            'value' => $value,
            'metadata' => $metadata + ['payload' => null, 'config_version' => 2, 'rule_type' => 'targeted_release'],
        ];

        $expected = $this->readEverything(['flag' => $older]);
        $this->assertSame($legacy->value, $expected['getFeatureFlag']);
        $this->assertSame($payload === null ? null : json_decode($payload, true), $expected['getFlagPayload']);
        $this->assertCount(1, $expected['events']);
        $this->assertEquals(
            ['id' => 7, 'version' => 3, 'reason' => 'Matched', 'has_experiment' => true],
            array_intersect_key($expected['events'][0], array_flip(['id', 'version', 'reason', 'has_experiment']))
        );
        $this->assertSame($expected, $this->readEverything(['flag' => $typed]));
    }

    public function testAConfigVersion1RecordKeepsItsPayload(): void
    {
        $record = $this->typedRecord(['value' => 'compact']);
        $record['metadata']['payload'] = '{"columns":2}';

        $snapshot = $this->client(['flag' => $record])->evaluateFlags('user');

        $this->assertSame('compact', $snapshot->getFlag('flag'));
        $this->assertSame(['columns' => 2], $snapshot->getFlagPayload('flag'));
    }

    public static function valuePayloads(): iterable
    {
        yield 'integer' => ['42', '42', 42];
        yield 'integral float' => ['2.0', '2.0', 2.0];
        yield 'zero' => ['0', '0', 0];
        yield 'empty object' => ['{}', '{}', []];
        yield 'object with list keys' => ['{"0":"a/é"}', '{"0":"a/é"}', ['a/é']];
        yield 'empty list and object inside' => ['{"a":[],"b":{}}', '{"a":[],"b":{}}', ['a' => [], 'b' => []]];
    }

    #[DataProvider('valuePayloads')]
    public function testANumberOrObjectValueIsItsOwnPayload(string $value, string $encoded, mixed $decoded): void
    {
        $json = '{"flags":{"flag":{"value":' . $value . ',"metadata":{"payload":"\"ignored\""}}}}';

        $this->assertSame($encoded, FlagsResponse::fromJson($json)->body['featureFlagPayloads']['flag']);
        $snapshot = $this->clientForJson($json)->evaluateFlags('user');
        $this->assertTrue($snapshot->getFlag('flag'));
        $this->assertSame($decoded, $snapshot->getFlagPayload('flag'));
    }

    public static function wrongTypes(): iterable
    {
        $shared = [
            'key' => 3,
            'failed' => 'true',
            'reason' => 'matched',
            'reason.code' => 1,
            'reason.condition_index' => 1.5,
            'reason.description' => false,
            'metadata' => [],
            'metadata.id' => '7',
            'metadata.version' => true,
            'metadata.description' => 1,
            'metadata.has_experiment' => 'yes',
        ];
        $typed = [
            'value' => [],
            'metadata.config_version' => '2',
            'metadata.rule_type' => 2,
            'metadata.rule_id' => 3,
            'metadata.variant_key' => true,
            'metadata.forced_variant' => 'true',
            'metadata.experiment_id' => '301',
        ];
        foreach ($shared + $typed as $field => $value) {
            yield "typed $field" => [['value' => true], $field, $value];
        }
        foreach ($shared + ['enabled' => 1, 'variant' => 2] as $field => $value) {
            yield "older $field" => [['enabled' => true], $field, $value];
        }
    }

    #[DataProvider('wrongTypes')]
    public function testAKnownFieldWithTheWrongTypeFailsOnlyThatRecord(array $base, string $field, mixed $value): void
    {
        $bad = $this->typedRecord($base);
        $path = explode('.', $field);
        if (count($path) === 1) {
            $bad[$field] = $value;
        } else {
            $bad[$path[0]][$path[1]] = $value;
        }

        $response = FlagsResponse::fromJson(self::encode(['flags' => ['bad' => $bad, 'good' => ['value' => 'blue']]]));

        $this->assertSame($field, $response->records['bad']->unreadableField);
        $this->assertSame(['bad' => false, 'good' => 'blue'], $response->body['featureFlags']);
        $this->assertSame([], $response->body['featureFlagPayloads']);
        $this->assertFalse($response->body['flags']['bad']['enabled']);
        $this->assertArrayNotHasKey('failed', $response->body['flags']['bad']);
    }

    public function testARecordThatIsNotAnObjectIsUnreadable(): void
    {
        $response = FlagsResponse::fromJson('{"flags":{"a":[],"b":null,"c":true,"good":{"value":true}}}');

        foreach (['a', 'b', 'c'] as $key) {
            $this->assertSame('record', $response->records[$key]->unreadableField);
        }
        $this->assertSame(['a' => false, 'b' => false, 'c' => false, 'good' => true], $response->body['featureFlags']);
        $this->assertFalse($response->withoutTypedValues);
    }

    public function testAValueWithANumberOutOfRangeFailsOnlyThatRecord(): void
    {
        $json = '{"flags":{"number":{"value":1e999},"object":{"value":{"a":1e999}},"good":{"value":true}}}';

        $this->assertSame(
            ['number' => false, 'object' => false, 'good' => true],
            $this->clientForJson($json)->fetchFeatureVariants('user')
        );
    }

    public function testAnUnreadableRecordDoesNotReplaceALocallyEvaluatedValue(): void
    {
        $rollout = ['groups' => [['properties' => [], 'rollout_percentage' => 100]]];
        $bad = $this->typedRecord(['value' => true]);
        $bad['metadata']['rule_id'] = 5;
        $http = new MockedHttpClient(
            'app.posthog.com',
            flagEndpointResponse: ['flags' => [
                ['key' => 'local', 'active' => true, 'filters' => $rollout],
                ['key' => 'remote', 'active' => true, 'ensure_experience_continuity' => true, 'filters' => $rollout],
            ]],
            flagsEndpointResponse: ['flags' => ['local' => $bad, 'remote' => ['value' => true], 'other' => $bad]]
        );
        $client = new Client('key', [], $http, 'secret');

        $this->assertSame(['local' => true, 'remote' => true, 'other' => false], $client->getAllFlags('user'));
    }

    public function testRuleContextOfAnOlderRecordIsIgnored(): void
    {
        $json = '{"flags":{"flag":{"enabled":true,'
            . '"metadata":{"config_version":"2","rule_id":3,"variant_key":"a"}}}}';
        $record = FlagsResponse::fromJson($json)->records['flag'];

        $this->assertNull($record->unreadableField);
        $this->assertTrue($record->value);
        $this->assertSame(1, $record->configVersion);
        $this->assertNull($record->ruleId);
        $this->assertNull($record->variantKey);
    }

    public function testTheMapKeyIsTheFlagKeyAndNullFieldsReadAsAbsent(): void
    {
        $json = '{"flags":{"flag":{"key":"other","value":null,"failed":null,"reason":null,"metadata":null}}}';
        $record = FlagsResponse::fromJson($json)->records['flag'];

        $this->assertSame('flag', $record->key);
        $this->assertFalse($record->failed);
        $this->assertFalse($record->legacyValue());
        $this->assertNull($record->configVersion);
    }

    #[IgnoreDeprecations]
    public function testAnUnreadableRecordReadsAsDisabledAndReportsAnUnknownError(): void
    {
        $bad = $this->typedRecord(['value' => true]);
        $bad['metadata']['id'] = '7';

        $reads = $this->readEverything(['flag' => $bad]);

        $this->assertFalse($reads['getFeatureFlag']);
        $this->assertNull($reads['getFeatureFlagPayload']);
        $this->assertSame(['flag' => false], $reads['getAllFlags']);
        $this->assertFalse($reads['getFlag']);
        $this->assertSame('unknown_error', $reads['events'][0]['error']);
        foreach (['request_id', 'evaluated_at', 'id', 'version', 'reason', 'has_experiment'] as $property) {
            $this->assertArrayNotHasKey($property, $reads['events'][0]);
        }
    }

    #[IgnoreDeprecations]
    public function testAFailedRecordHasNoValueWhateverItCarries(): void
    {
        $failed = $this->typedRecord(['value' => ['columns' => 2], 'failed' => true]);

        $reads = $this->readEverything(['flag' => $failed]);

        $this->assertNull($reads['getFeatureFlag']);
        $this->assertNull($reads['getFeatureFlagPayload']);
        $this->assertSame([], $reads['getAllFlags']);
        $this->assertNull($reads['getFlag']);
        $this->assertSame('evaluation_failed', $reads['events'][0]['error']);
    }

    public function testFlagsReturnsTheOlderShapeWithoutTheTypedFields(): void
    {
        $older = ['key' => 'older', 'enabled' => true, 'variant' => null, 'conditions' => [['matched' => true]]];
        $response = $this->client(['flag' => $this->typedRecord(['value' => 5]), 'older' => $older])->flags('user');

        $this->assertSame([
            'key' => 'flag',
            'enabled' => true,
            'variant' => null,
            'reason' => ['code' => 'targeting_match', 'condition_index' => 0, 'description' => null],
            'metadata' => [
                'id' => 7,
                'version' => 3,
                'description' => null,
                'payload' => '5',
                'has_experiment' => false,
            ],
        ], $response['flags']['flag']);
        $this->assertSame($older, $response['flags']['older']);
        $this->assertSame(['flag' => true, 'older' => true], $response['featureFlags']);
        $this->assertSame('request', $response['requestId']);
    }

    public function testASnapshotKeepsTheTypedRecord(): void
    {
        $snapshot = $this->client(['flag' => $this->typedRecord(['value' => 5])])->evaluateFlags('user');
        $snapshot = $snapshot->only(['flag']);

        $entry = (new \ReflectionProperty(FeatureFlagEvaluations::class, 'flags'))->getValue($snapshot)['flag'];
        $record = FlagRecord::keptFor($entry);

        $this->assertSame(5, $record->value);
        $this->assertSame('targeting_match', $record->reasonCode);
        $this->assertSame(2, $record->configVersion);
        $this->assertSame('rule-1', $record->ruleId);
        $this->assertStringNotContainsString('rule-1', print_r($entry, true));
    }

    public static function untypedResponses(): iterable
    {
        yield 'older records' => ['{"flags":{"flag":{"enabled":true}}}', true, 1];
        yield 'legacy map' => ['{"featureFlags":{"flag":true}}', true, 1];
        yield 'not a debug client' => ['{"flags":{"flag":{"enabled":true}}}', false, 0];
        yield 'typed records' => ['{"flags":{"flag":{"value":true}}}', true, 0];
        yield 'no flags' => ['{"flags":{},"featureFlags":{}}', true, 0];
    }

    #[DataProvider('untypedResponses')]
    public function testADebugClientLogsAResponseWithoutTypedValuesOnce(string $json, bool $debug, int $logs): void
    {
        global $errorMessages;
        $client = $this->clientForJson($json, ['debug' => $debug]);
        $client->flags('user');
        $client->flags('user');

        $this->assertCount($logs, preg_grep('/no typed flag values/', $errorMessages));
        $this->assertSame(['/flags/?v=4', '/flags/?v=4'], array_column($this->calls, 'path'));
    }

    /** Every public read of `flag`, and the properties of its $feature_flag_called events. */
    private function readEverything(array $flags): array
    {
        $this->calls = [];
        $client = $this->client($flags);
        $reads = [
            'getFeatureFlag' => $client->getFeatureFlag('flag', 'user'),
            'isFeatureEnabled' => $client->isFeatureEnabled('flag', 'user'),
            'getFeatureFlagPayload' => $client->getFeatureFlagPayload('flag', 'user'),
            'getAllFlags' => $client->getAllFlags('user'),
        ];
        // Another person, so that the snapshot's event is not deduplicated against the getter's.
        $snapshot = $this->client($flags)->evaluateFlags('snapshot-user');
        $reads += [
            'getFlag' => $snapshot->getFlag('flag'),
            'isEnabled' => $snapshot->isEnabled('flag'),
            'getFlagPayload' => $snapshot->getFlagPayload('flag'),
            'getEventProperties' => $snapshot->getEventProperties(),
        ];
        $client->flush();

        $reads['events'] = [];
        foreach ($this->calls as $call) {
            if ($call['path'] !== '/batch/') {
                continue;
            }
            foreach (json_decode($call['payload'], true)['batch'] as $event) {
                $properties = [];
                foreach ($event['properties'] as $name => $value) {
                    if (str_starts_with($name, '$feature_flag_')) {
                        $properties[substr($name, strlen('$feature_flag_'))] = $value;
                    }
                }
                $reads['events'][] = $properties;
            }
        }

        return $reads;
    }

    private function typedRecord(array $fields): array
    {
        return $fields + [
            'key' => 'flag',
            'reason' => ['code' => 'targeting_match', 'condition_index' => 0],
            'metadata' => [
                'id' => 7,
                'version' => 3,
                'config_version' => 2,
                'has_experiment' => false,
                'payload' => null,
                'rule_type' => 'targeted_release',
                'rule_id' => 'rule-1',
            ],
        ];
    }

    private function client(array $flags): Client
    {
        return $this->clientForJson(self::encode([
            'errorsWhileComputingFlags' => false,
            'flags' => $flags,
            'requestId' => 'request',
            'evaluatedAt' => 1800000000000,
        ]));
    }

    private function clientForJson(string $json, array $options = []): Client
    {
        $record = function (string $path, ?string $payload): void {
            $this->calls[] = ['path' => $path, 'payload' => $payload];
        };
        $http = new class ($json, $record) extends HttpClient {
            public function __construct(private readonly string $json, private readonly \Closure $record)
            {
                parent::__construct('app.posthog.com');
            }

            public function sendRequest(
                string $path,
                ?string $payload,
                array $extraHeaders = [],
                array $requestOptions = []
            ): HttpResponse {
                ($this->record)($path, $payload);
                return new HttpResponse(str_starts_with($path, '/flags/') ? $this->json : '{"status":1}', 200);
            }
        };

        return new Client('key', $options, $http, null);
    }

    /** @return array{stdClass, string} */
    private static function locate(stdClass $document, string $pointer): array
    {
        $path = explode('/', substr($pointer, 1));
        $name = array_pop($path);
        foreach ($path as $part) {
            $document = $document->$part;
        }

        return [$document, $name];
    }

    private static function fixture(string $name): stdClass
    {
        return json_decode(file_get_contents(self::FIXTURES . $name), false, 512, JSON_THROW_ON_ERROR);
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
