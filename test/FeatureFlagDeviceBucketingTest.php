<?php

// phpcs:disable PSR1.Files.SideEffects
namespace PostHog\Test;

// comment out below to print all logs instead of failing tests
require_once 'test/error_log_mock.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use PostHog\Client;
use PostHog\FeatureFlag;
use PostHog\FeatureFlagEvaluations;
use PostHog\InconclusiveMatchException;
use PostHog\PostHog;
use PostHog\UnresolvedFlagReason;

/**
 * Device-id bucketing (`bucketing_identifier: "device_id"`) in local evaluation.
 *
 * Hashes used below, for flag key "checkout":
 * - rollout hash: "user-2" 0.9007, "device-1" 0.1160, "device-4" 0.5682, "initech" 0.2375
 * - variant hash: "user-1" 0.5740, "device-1" 0.3460
 * - holdout hash: "user-1" 0.1781, "user-5" 0.6564
 * For flag key "parent": rollout hash "user-2" 0.7991, "device-2" 0.3281.
 */
class FeatureFlagDeviceBucketingTest extends TestCase
{
    private const REMOTE_VALUE = 'remote-value';

    private MockedHttpClient $httpClient;
    private Client $client;

    public function setUp(): void
    {
        date_default_timezone_set('UTC');
        global $errorMessages;
        $errorMessages = [];
    }

    private function makeClient(array $flags): void
    {
        $remoteFlags = [];
        foreach ($flags as $flag) {
            $remoteFlags[$flag['key']] = [
                'key' => $flag['key'],
                'enabled' => true,
                'variant' => self::REMOTE_VALUE,
                'reason' => ['description' => 'Matched condition set 1'],
                'metadata' => ['id' => 1, 'version' => 1],
            ];
        }
        $this->httpClient = new MockedHttpClient(
            'app.posthog.com',
            flagEndpointResponse: [
                'flags' => $flags,
                'group_type_mapping' => (object) ['0' => 'company'],
                'cohorts' => (object) [],
            ],
            flagsEndpointResponse: ['flags' => $remoteFlags],
        );
        $this->client = new Client('random_key', [], $this->httpClient, 'test-personal-key');
        PostHog::init(null, null, $this->client);
    }

    /** @return list<array<string, mixed>> */
    private function flagsRequestBodies(): array
    {
        $bodies = [];
        foreach ($this->httpClient->calls ?? [] as $call) {
            if (str_starts_with($call['path'], '/flags/?')) {
                $bodies[] = json_decode($call['payload'], true);
            }
        }
        return $bodies;
    }

    private static function deviceFlag(array $conditions, array $filters = [], string $key = 'checkout'): array
    {
        return [
            'id' => 1,
            'key' => $key,
            'active' => true,
            'bucketing_identifier' => 'device_id',
            'filters' => ['groups' => $conditions] + $filters,
        ];
    }

    private static function variants(int $control, int $test): array
    {
        return [
            'multivariate' => [
                'variants' => [
                    ['key' => 'control', 'rollout_percentage' => $control],
                    ['key' => 'test', 'rollout_percentage' => $test],
                ],
            ],
        ];
    }

    private function evaluateLocally(
        string $distinctId,
        ?string $deviceId = null,
        array $personProperties = [],
        array $groups = []
    ): FeatureFlagEvaluations {
        return $this->client->evaluateFlags(
            $distinctId,
            $groups,
            $personProperties,
            onlyEvaluateLocally: true,
            deviceId: $deviceId
        );
    }

    public function testDeviceIdDecidesPersonRollout(): void
    {
        $this->makeClient([self::deviceFlag([['rollout_percentage' => 50]])]);

        $this->assertTrue($this->evaluateLocally('user-2', 'device-1')->getFlag('checkout'));
        $this->assertFalse($this->evaluateLocally('user-1', 'device-4')->getFlag('checkout'));
    }

    public function testDeviceIdDecidesPersonVariant(): void
    {
        $this->makeClient([self::deviceFlag([['rollout_percentage' => 100]], self::variants(50, 50))]);

        $this->assertSame('control', $this->evaluateLocally('user-1', 'device-1')->getFlag('checkout'));
    }

    public function testBucketingIdentifierInFiltersIsAccepted(): void
    {
        $flag = self::deviceFlag([['rollout_percentage' => 50]]);
        unset($flag['bucketing_identifier']);
        $flag['filters']['bucketing_identifier'] = 'device_id';
        $this->makeClient([$flag]);

        $this->assertTrue($this->evaluateLocally('user-2', 'device-1')->getFlag('checkout'));
    }

    #[DataProvider('distinctIdBucketingProvider')]
    public function testOtherBucketingIdentifiersBucketOnDistinctId(array $flagFields): void
    {
        $flag = self::deviceFlag([['rollout_percentage' => 50]], self::variants(50, 50));
        unset($flag['bucketing_identifier']);
        $this->makeClient([$flagFields + $flag]);

        // "user-2" is outside the 50% rollout while "device-1" is inside it.
        $this->assertFalse($this->evaluateLocally('user-2', 'device-1')->getFlag('checkout'));
        $this->assertSame([], $this->evaluateLocally('user-2')->getUnresolvedFlags());
    }

    public static function distinctIdBucketingProvider(): iterable
    {
        yield 'missing' => [[]];
        yield 'null' => [['bucketing_identifier' => null]];
        yield 'distinct_id' => [['bucketing_identifier' => 'distinct_id']];
        yield 'unknown value' => [['bucketing_identifier' => 'session_id']];
        yield 'different case' => [['bucketing_identifier' => 'DEVICE_ID']];
    }

    public function testDevicePropertyIsUsedWithoutAnExplicitDeviceId(): void
    {
        $this->makeClient([self::deviceFlag([['rollout_percentage' => 50]])]);

        $snapshot = $this->evaluateLocally('user-2', null, ['$device_id' => 'device-1']);

        $this->assertTrue($snapshot->getFlag('checkout'));
    }

    public function testExplicitDeviceIdWinsOverTheDeviceProperty(): void
    {
        $this->makeClient([self::deviceFlag([['rollout_percentage' => 50]])]);

        $snapshot = $this->evaluateLocally('user-2', 'device-4', ['$device_id' => 'device-1']);

        $this->assertFalse($snapshot->getFlag('checkout'));
    }

    public function testEmptyExplicitDeviceIdFallsBackToTheDeviceProperty(): void
    {
        $this->makeClient([self::deviceFlag([['rollout_percentage' => 50]])]);

        $snapshot = $this->evaluateLocally('user-2', '', ['$device_id' => 'device-1']);

        $this->assertTrue($snapshot->getFlag('checkout'));
    }

    #[DataProvider('missingDeviceIdProvider')]
    public function testMissingDeviceIdLeavesAMatchingPersonConditionUnresolved(
        ?string $deviceId,
        array $personProperties,
        array $condition,
        array $flagFilters
    ): void {
        $this->makeClient([self::deviceFlag([$condition], $flagFilters)]);

        $snapshot = $this->evaluateLocally('user-1', $deviceId, $personProperties);

        $this->assertNull($snapshot->getFlag('checkout'));
        $this->assertSame(['checkout' => UnresolvedFlagReason::MISSING_CONTEXT], $snapshot->getUnresolvedFlags());
    }

    public static function missingDeviceIdProvider(): iterable
    {
        $partialRollout = [['rollout_percentage' => 50], []];
        yield 'no device id, partial rollout' => [null, [], ...$partialRollout];
        yield 'empty device id, partial rollout' => ['', [], ...$partialRollout];
        yield 'empty device property, partial rollout' => [null, ['$device_id' => ''], ...$partialRollout];
        yield 'non-string device property, partial rollout' => [null, ['$device_id' => 42], ...$partialRollout];
        // Like the spec, a person condition without a device id is inconclusive whatever its rollout,
        // variants or variant override.
        yield 'no device id, full rollout' => [null, [], ['rollout_percentage' => 100], []];
        yield 'no device id, no rollout percentage' => [null, [], [], []];
        yield 'no device id, split variants' => [null, [], ['rollout_percentage' => 100], self::variants(50, 50)];
        yield 'no device id, single live variant' => [
            null,
            [],
            ['rollout_percentage' => 100],
            self::variants(0, 100),
        ];
        yield 'no device id, valid variant override' => [
            null,
            [],
            ['rollout_percentage' => 100, 'variant' => 'test'],
            self::variants(50, 50),
        ];
        yield 'no device id, invalid variant override' => [
            null,
            [],
            ['rollout_percentage' => 100, 'variant' => 'unknown'],
            self::variants(50, 50),
        ];
    }

    public function testMissingDeviceIdResolvesAFullRolloutPropertyMismatchLocally(): void
    {
        $this->makeClient([self::deviceFlag([[
            'properties' => [['key' => 'plan', 'type' => 'person', 'operator' => 'exact', 'value' => 'pro']],
            'rollout_percentage' => 100,
        ]])]);

        $snapshot = $this->evaluateLocally('user-1', null, ['plan' => 'free']);

        $this->assertFalse($snapshot->getFlag('checkout'));
        $this->assertSame([], $snapshot->getUnresolvedFlags());
    }

    public function testMissingDeviceIdLetsALaterGroupConditionDecide(): void
    {
        $this->makeClient([self::deviceFlag([
            ['rollout_percentage' => 50, 'aggregation_group_type_index' => null],
            ['rollout_percentage' => 100, 'aggregation_group_type_index' => 0],
        ])]);

        $snapshot = $this->client->evaluateFlags('user-1', groups: ['company' => 'initech']);

        $this->assertTrue($snapshot->getFlag('checkout'));
        $this->assertSame([], $this->flagsRequestBodies());
    }

    public function testMissingDeviceIdFallsBackToRemoteWhenNothingElseMatches(): void
    {
        $this->makeClient([self::deviceFlag([['rollout_percentage' => 50]])]);

        $snapshot = $this->client->evaluateFlags('user-1');

        $this->assertSame(self::REMOTE_VALUE, $snapshot->getFlag('checkout'));
        $bodies = $this->flagsRequestBodies();
        $this->assertCount(1, $bodies);
        $this->assertArrayNotHasKey('device_id', $bodies[0]);
    }

    public function testGroupConditionKeepsBucketingOnTheGroupKey(): void
    {
        $this->makeClient([self::deviceFlag([['rollout_percentage' => 50]], ['aggregation_group_type_index' => 0])]);

        // "initech" is inside the 50% rollout while "device-4" and "user-2" are outside it.
        $snapshot = $this->evaluateLocally('user-2', 'device-4', [], ['company' => 'initech']);

        $this->assertTrue($snapshot->getFlag('checkout'));
    }

    public function testGroupConditionWithoutDeviceIdIsNotBlocked(): void
    {
        $this->makeClient([self::deviceFlag([['rollout_percentage' => 50]], ['aggregation_group_type_index' => 0])]);

        $snapshot = $this->evaluateLocally('user-2', null, [], ['company' => 'initech']);

        $this->assertTrue($snapshot->getFlag('checkout'));
    }

    public function testFullRolloutPersonConditionInAGroupFlagNeedsADeviceId(): void
    {
        $this->makeClient([self::deviceFlag(
            [['rollout_percentage' => 100, 'aggregation_group_type_index' => null]],
            ['aggregation_group_type_index' => 0]
        )]);

        $this->assertTrue($this->evaluateLocally('user-2', 'device-1')->getFlag('checkout'));
        $this->assertSame(
            ['checkout' => UnresolvedFlagReason::MISSING_CONTEXT],
            $this->evaluateLocally('user-2')->getUnresolvedFlags()
        );
    }

    public function testPersonConditionInAGroupFlagBucketsOnTheDeviceId(): void
    {
        $this->makeClient([self::deviceFlag(
            [['rollout_percentage' => 50, 'aggregation_group_type_index' => null]],
            ['aggregation_group_type_index' => 0]
        )]);

        $this->assertTrue($this->evaluateLocally('user-2', 'device-1')->getFlag('checkout'));
        $this->assertSame(
            ['checkout' => UnresolvedFlagReason::MISSING_CONTEXT],
            $this->evaluateLocally('user-2')->getUnresolvedFlags()
        );
    }

    public function testDependencyUsesTheSameDeviceId(): void
    {
        $parent = self::deviceFlag([['rollout_percentage' => 50]], [], 'parent');
        $child = [
            'id' => 2,
            'key' => 'child',
            'active' => true,
            'filters' => ['groups' => [[
                'properties' => [[
                    'key' => 'parent',
                    'type' => 'flag',
                    'operator' => 'flag_evaluates_to',
                    'value' => true,
                    'dependency_chain' => ['parent'],
                ]],
                'rollout_percentage' => 100,
            ]]],
        ];
        $this->makeClient([$parent, $child]);

        $this->assertTrue($this->evaluateLocally('user-2', 'device-2')->getFlag('child'));
        $this->assertSame(
            UnresolvedFlagReason::UNRESOLVED_DEPENDENCY,
            $this->evaluateLocally('user-2')->getUnresolvedFlags()['child']
        );
    }

    public function testRemoteFallbackSendsAnExplicitDeviceId(): void
    {
        $this->makeClient([self::deviceFlag([[
            'properties' => [['key' => 'plan', 'type' => 'person', 'operator' => 'exact', 'value' => 'pro']],
            'rollout_percentage' => 100,
        ]])]);

        $this->client->evaluateFlags('user-1', deviceId: 'device-1');
        $this->client->evaluateFlags('user-1', deviceId: '');
        $this->client->evaluateFlags('user-1', personProperties: ['$device_id' => 'device-2']);

        $bodies = $this->flagsRequestBodies();
        $this->assertCount(3, $bodies);
        $this->assertSame('device-1', $bodies[0]['device_id']);
        $this->assertArrayNotHasKey('device_id', $bodies[1]);
        $this->assertArrayNotHasKey('device_id', $bodies[2]);
        $this->assertSame('device-2', $bodies[2]['person_properties']['$device_id']);
    }

    #[IgnoreDeprecations]
    public function testLegacyFlagMethodsAcceptADeviceId(): void
    {
        $flag = self::deviceFlag([['rollout_percentage' => 50]]);
        $flag['filters']['payloads'] = ['true' => '{"color":"blue"}'];
        $this->makeClient([$flag]);

        $this->assertTrue(PostHog::isFeatureEnabled('checkout', 'user-2', deviceId: 'device-1'));
        $this->assertTrue(PostHog::getFeatureFlag('checkout', 'user-2', deviceId: 'device-1'));
        $this->assertTrue(PostHog::getFeatureFlagResult('checkout', 'user-2', deviceId: 'device-1')->getValue());
        $this->assertSame(
            ['color' => 'blue'],
            PostHog::getFeatureFlagPayload('checkout', 'user-2', deviceId: 'device-1')
        );
        $this->assertSame(['checkout' => true], PostHog::getAllFlags('user-2', deviceId: 'device-1'));
        $this->assertTrue(PostHog::evaluateFlags('user-2', deviceId: 'device-1')->getFlag('checkout'));
        $this->assertSame([], $this->flagsRequestBodies());
    }

    #[IgnoreDeprecations]
    public function testLegacyRemoteFallbackSendsAnExplicitDeviceId(): void
    {
        $this->makeClient([self::deviceFlag([[
            'properties' => [['key' => 'plan', 'type' => 'person', 'operator' => 'exact', 'value' => 'pro']],
        ]])]);

        $this->client->getFeatureFlag('checkout', 'user-1', deviceId: 'device-1');
        $this->client->getAllFlags('user-1', deviceId: 'device-1');
        $this->client->getFeatureFlag('checkout', 'user-1');

        $bodies = $this->flagsRequestBodies();
        $this->assertCount(3, $bodies);
        $this->assertSame('device-1', $bodies[0]['device_id']);
        $this->assertSame('device-1', $bodies[1]['device_id']);
        $this->assertArrayNotHasKey('device_id', $bodies[2]);
    }

    public function testHoldoutBucketsOnTheDeviceId(): void
    {
        $this->makeClient([self::deviceFlag(
            [['rollout_percentage' => 100]],
            ['holdout' => ['id' => 727, 'exclusion_percentage' => 20]] + self::variants(100, 0)
        )]);

        // The holdout hash is 0.1781 for "user-1" (held out) and 0.6564 for "user-5".
        $this->assertSame('holdout-727', $this->evaluateLocally('user-5', 'user-1')->getFlag('checkout'));
        $this->assertSame('control', $this->evaluateLocally('user-1', 'user-5')->getFlag('checkout'));
    }

    #[DataProvider('holdoutWithoutADeviceIdProvider')]
    public function testHoldoutWithoutADeviceIdIsUnresolved(int $exclusionPercentage): void
    {
        $this->makeClient([self::deviceFlag(
            [['rollout_percentage' => 100]],
            ['holdout' => ['id' => 727, 'exclusion_percentage' => $exclusionPercentage]]
        )]);

        $snapshot = $this->evaluateLocally('user-1');

        $this->assertNull($snapshot->getFlag('checkout'));
        $this->assertSame(['checkout' => UnresolvedFlagReason::MISSING_CONTEXT], $snapshot->getUnresolvedFlags());
    }

    public static function holdoutWithoutADeviceIdProvider(): iterable
    {
        yield 'partial holdout' => [20];
        yield 'full holdout' => [100];
    }

    public function testPartialHoldoutWithoutDeviceIdKeepsUnsupportedDefinitionReason(): void
    {
        $this->makeClient([self::deviceFlag(
            [[
                'properties' => [
                    ['key' => 'plan', 'value' => 'pro', 'operator' => 'operator_from_the_future', 'type' => 'person'],
                ],
                'rollout_percentage' => 100,
            ]],
            ['holdout' => ['id' => 727, 'exclusion_percentage' => 20]]
        )]);

        $snapshot = $this->evaluateLocally('user-5', null, ['plan' => 'pro']);

        $this->assertNull($snapshot->getFlag('checkout'));
        $this->assertSame(
            ['checkout' => UnresolvedFlagReason::UNSUPPORTED_DEFINITION],
            $snapshot->getUnresolvedFlags()
        );
    }

    public function testGroupHoldoutWithoutGroupKeyKeepsUnsupportedDefinitionReason(): void
    {
        $this->makeClient([self::deviceFlag(
            [[
                'properties' => [
                    ['key' => 'plan', 'value' => 'pro', 'operator' => 'operator_from_the_future', 'type' => 'person'],
                ],
                'rollout_percentage' => 100,
            ]],
            ['aggregation_group_type_index' => 0, 'holdout' => ['id' => 727, 'exclusion_percentage' => 20]]
        )]);

        // The groups are known, but none is a company.
        $snapshot = $this->evaluateLocally('user-5', 'device-1', ['plan' => 'pro'], ['project' => 'p-1']);

        $this->assertNull($snapshot->getFlag('checkout'));
        $this->assertSame(
            ['checkout' => UnresolvedFlagReason::UNSUPPORTED_DEFINITION],
            $snapshot->getUnresolvedFlags()
        );
    }

    public function testMissingDeviceIdReadsTheConditionFiltersFirst(): void
    {
        $this->makeClient([self::deviceFlag([[
            'properties' => [['key' => 'plan', 'value' => 'pro', 'operator' => 'exact', 'type' => 'person']],
            'rollout_percentage' => 50,
        ]])]);

        $excluded = $this->evaluateLocally('user-1', null, ['plan' => 'free']);
        $this->assertFalse($excluded->getFlag('checkout'));
        $this->assertSame([], $excluded->getUnresolvedFlags());

        $included = $this->evaluateLocally('user-1', null, ['plan' => 'pro']);
        $this->assertNull($included->getFlag('checkout'));
        $this->assertSame(['checkout' => UnresolvedFlagReason::MISSING_CONTEXT], $included->getUnresolvedFlags());
    }

    public function testMissingDeviceIdKeepsAHigherDefinitionReason(): void
    {
        $this->makeClient([self::deviceFlag([[
            'properties' => [
                ['key' => 'plan', 'value' => 'pro', 'operator' => 'operator_from_the_future', 'type' => 'person'],
            ],
            'rollout_percentage' => 50,
        ]])]);

        $snapshot = $this->evaluateLocally('user-1', null, ['plan' => 'pro']);

        $this->assertNull($snapshot->getFlag('checkout'));
        $this->assertSame(
            ['checkout' => UnresolvedFlagReason::UNSUPPORTED_DEFINITION],
            $snapshot->getUnresolvedFlags()
        );
    }

    public function testZeroHoldoutWithoutADeviceIdResolves(): void
    {
        // A group condition decides, as a person condition needs the device id.
        $this->makeClient([self::deviceFlag(
            [['rollout_percentage' => 100, 'aggregation_group_type_index' => 0]],
            ['holdout' => ['id' => 727, 'exclusion_percentage' => 0]]
        )]);

        $snapshot = $this->evaluateLocally('user-1', null, [], ['company' => 'initech']);

        $this->assertTrue($snapshot->getFlag('checkout'));
        $this->assertSame([], $snapshot->getUnresolvedFlags());
    }

    public function testGroupFlagHoldoutKeepsBucketingOnTheGroupKey(): void
    {
        $this->makeClient([self::deviceFlag(
            [['rollout_percentage' => 100]],
            ['aggregation_group_type_index' => 0, 'holdout' => ['id' => 727, 'exclusion_percentage' => 20]]
        )]);

        // The holdout hash of "user-1" is 0.1781, so a group key of "user-1" is held out.
        $snapshot = $this->evaluateLocally('user-5', null, [], ['company' => 'user-1']);

        $this->assertSame('holdout-727', $snapshot->getFlag('checkout'));
    }

    public function testZeroVariantOverrideIsReturnedWithADeviceId(): void
    {
        $this->makeClient([self::deviceFlag(
            [['rollout_percentage' => 100, 'variant' => '0']],
            ['multivariate' => ['variants' => [
                ['key' => '1', 'rollout_percentage' => 50],
                ['key' => '0', 'rollout_percentage' => 50],
            ]]]
        )]);

        // The variant hash of "device-1" is 0.3460, which selects "1" without the override.
        $snapshot = $this->evaluateLocally('user-1', 'device-1');

        $this->assertSame('0', $snapshot->getFlag('checkout'));
        $this->assertSame([], $snapshot->getUnresolvedFlags());
    }

    public function testMatchFeatureFlagPropertiesReadsTheDeviceProperty(): void
    {
        $flag = self::deviceFlag([['rollout_percentage' => 50]]);

        $this->assertTrue(FeatureFlag::matchFeatureFlagProperties($flag, 'user-2', ['$device_id' => 'device-1']));

        $this->expectException(InconclusiveMatchException::class);
        FeatureFlag::matchFeatureFlagProperties($flag, 'user-2', []);
    }
}
