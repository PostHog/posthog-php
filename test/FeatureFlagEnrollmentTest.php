<?php

// phpcs:disable PSR1.Files.SideEffects
namespace PostHog\Test;

// comment out below to print all logs instead of failing tests
require_once 'test/error_log_mock.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PostHog\Client;
use PostHog\FeatureFlag;
use PostHog\InconclusiveMatchException;
use PostHog\UnresolvedFlagReason;

class FeatureFlagEnrollmentTest extends TestCase
{
    private const ENROLLMENT_KEY = '$feature_enrollment/beta-feature';
    private const MATCH_EVERYONE = [['properties' => [], 'rollout_percentage' => 100]];
    private const MATCH_NOBODY = [['properties' => [], 'rollout_percentage' => 0]];
    private const FULL_HOLDOUT = ['id' => 7, 'exclusion_percentage' => 100];
    private const STATIC_COHORT = [['properties' => [['key' => 'id', 'type' => 'cohort', 'value' => 99]]]];

    private MockedHttpClient $httpClient;
    private Client $client;

    public function setUp(): void
    {
        date_default_timezone_set('UTC');
        global $errorMessages;
        $errorMessages = [];
    }

    private function makeClient(array $flags, array $groupTypeMapping = [], array $remoteFlags = []): void
    {
        $this->httpClient = new MockedHttpClient(
            'app.posthog.com',
            flagEndpointResponse: [
                'flags' => $flags,
                'group_type_mapping' => (object) $groupTypeMapping,
                'cohorts' => (object) [],
            ],
            flagsEndpointResponse: ['flags' => $remoteFlags ?: (object) []],
        );
        $this->client = new Client('random_key', [], $this->httpClient, 'test-personal-key');
    }

    private static function flag(array $conditions, array $filters = [], array $flag = []): array
    {
        return $flag + [
            'id' => 1,
            'key' => 'beta-feature',
            'active' => true,
            'filters' => $filters + ['feature_enrollment' => true, 'groups' => $conditions],
        ];
    }

    private static function dependent(): array
    {
        return [
            'id' => 2,
            'key' => 'dependent',
            'active' => true,
            'filters' => ['groups' => [[
                'properties' => [[
                    'key' => 'beta-feature',
                    'type' => 'flag',
                    'operator' => 'flag_evaluates_to',
                    'value' => true,
                    'dependency_chain' => ['beta-feature'],
                ]],
                'rollout_percentage' => 100,
            ]]],
        ];
    }

    private function flagsRequestCount(): int
    {
        $count = 0;
        foreach ($this->httpClient->calls ?? [] as $call) {
            if (str_starts_with($call['path'], '/flags/?')) {
                $count++;
            }
        }
        return $count;
    }

    private function evaluateLocally(array $personProperties, array $groups = [], array $groupProperties = [])
    {
        return $this->client->evaluateFlags(
            'user-1',
            groups: $groups,
            personProperties: $personProperties,
            groupProperties: $groupProperties,
            onlyEvaluateLocally: true
        );
    }

    #[DataProvider('enrolledValueProvider')]
    public function testEnrolledPersonDoesNotNeedMatchingCondition(mixed $value): void
    {
        $this->makeClient([self::flag(self::MATCH_NOBODY)]);

        $snapshot = $this->client->evaluateFlags('user-1', personProperties: [self::ENROLLMENT_KEY => $value]);

        $this->assertTrue($snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public static function enrolledValueProvider(): iterable
    {
        yield 'true' => [true];
        yield '"true"' => ['true'];
    }

    #[DataProvider('optedOutValueProvider')]
    public function testPresentNonEnrolledValueOverridesMatchingTargeting(mixed $value): void
    {
        $this->makeClient([self::flag(self::MATCH_EVERYONE)]);

        $snapshot = $this->client->evaluateFlags('user-1', personProperties: [self::ENROLLMENT_KEY => $value]);

        $this->assertFalse($snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public static function optedOutValueProvider(): iterable
    {
        yield 'false' => [false];
        yield '"false"' => ['false'];
        yield '1' => [1];
        yield '0' => [0];
        yield 'null' => [null];
        yield '"True"' => ['True'];
        yield '""' => [''];
        yield '[]' => [[]];
        yield '{}' => [json_decode('{}', true)];
        yield 'decoded object' => [new \stdClass()];
    }

    #[DataProvider('booleanProvider')]
    public function testEnrollmentTakesPrecedenceOverHoldout(bool $value): void
    {
        $this->makeClient([self::flag(self::MATCH_EVERYONE, ['holdout' => self::FULL_HOLDOUT])]);

        $snapshot = $this->client->evaluateFlags('user-1', personProperties: [self::ENROLLMENT_KEY => $value]);

        $this->assertSame($value, $snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public static function booleanProvider(): iterable
    {
        yield 'true' => [true];
        yield 'false' => [false];
    }

    #[DataProvider('inactivePropertiesProvider')]
    public function testInactiveEnrollmentFlagStaysDisabled(array $properties): void
    {
        $this->makeClient([self::flag(self::MATCH_EVERYONE, flag: ['active' => false])]);

        $snapshot = $this->client->evaluateFlags('user-1', personProperties: $properties);

        $this->assertFalse($snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public static function inactivePropertiesProvider(): iterable
    {
        yield 'enrolled' => [[self::ENROLLMENT_KEY => true]];
        yield 'no properties' => [[]];
    }

    #[DataProvider('inactiveMarkerProvider')]
    public function testInactiveEnrollmentMarkerKeepsOrdinaryTargeting(array $marker): void
    {
        $flag = self::flag(self::MATCH_EVERYONE);
        unset($flag['filters']['feature_enrollment']);
        $flag['filters'] += $marker;
        $this->makeClient([$flag]);

        $snapshot = $this->client->evaluateFlags('user-1');

        $this->assertTrue($snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public static function inactiveMarkerProvider(): iterable
    {
        yield 'absent' => [[]];
        yield 'null' => [['feature_enrollment' => null]];
        yield 'false' => [['feature_enrollment' => false]];
        yield '"true"' => [['feature_enrollment' => 'true']];
    }

    #[DataProvider('booleanProvider')]
    public function testBulkAndDependencyEvaluationUseEnrollment(bool $value): void
    {
        $this->makeClient([self::flag(self::MATCH_NOBODY), self::dependent()]);

        $snapshot = $this->client->evaluateFlags('user-1', personProperties: [self::ENROLLMENT_KEY => $value]);

        $this->assertSame($value, $snapshot->getFlag('beta-feature'));
        $this->assertSame($value, $snapshot->getFlag('dependent'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public function testLocalOnlyMissingEnrollmentAndDependencyStayUnresolved(): void
    {
        $this->makeClient([self::flag(self::MATCH_EVERYONE), self::dependent()]);

        $snapshot = $this->evaluateLocally([]);

        $this->assertSame([], $snapshot->getKeys());
        $this->assertSame(
            [
                'beta-feature' => UnresolvedFlagReason::MISSING_CONTEXT,
                'dependent' => UnresolvedFlagReason::UNRESOLVED_DEPENDENCY,
            ],
            $snapshot->getUnresolvedFlags()
        );
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public function testMissingEnrollmentFallsBackToFlagsDespiteMatchingTargeting(): void
    {
        $this->makeClient([self::flag(self::MATCH_EVERYONE)], remoteFlags: [
            'beta-feature' => [
                'key' => 'beta-feature',
                'enabled' => false,
                'variant' => null,
                'reason' => ['description' => 'No matching condition set'],
                'metadata' => ['id' => 1, 'version' => 1],
            ],
        ]);

        $snapshot = $this->client->evaluateFlags('user-1');

        $this->assertFalse($snapshot->getFlag('beta-feature'));
        $this->assertSame(1, $this->flagsRequestCount());
    }

    #[DataProvider('knownAbsentOverrideProvider')]
    public function testKnownAbsentEnrollmentContinuesThroughTargeting(
        bool $suppliedValue,
        array $conditions,
        bool $expected
    ): void {
        $this->makeClient([self::flag($conditions)]);

        $snapshot = $this->client->evaluateFlags(
            'user-1',
            personProperties: [self::ENROLLMENT_KEY => $suppliedValue],
            personPropertyKeysKnownAbsent: [self::ENROLLMENT_KEY]
        );

        $this->assertSame($expected, $snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public static function knownAbsentOverrideProvider(): iterable
    {
        yield 'supplied true with 0% rollout' => [true, self::MATCH_NOBODY, false];
        yield 'supplied false with 100% rollout' => [false, self::MATCH_EVERYONE, true];
    }

    public function testKnownAbsentEnrollmentReachesHoldout(): void
    {
        $this->makeClient([self::flag(self::MATCH_EVERYONE, ['holdout' => self::FULL_HOLDOUT])]);

        $snapshot = $this->client->evaluateFlags('user-1', personPropertyKeysKnownAbsent: [self::ENROLLMENT_KEY]);

        $this->assertSame('holdout-7', $snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public function testKnownAbsentEnrollmentKeepsAHigherDefinitionReason(): void
    {
        $members = [
            'id' => 3,
            'key' => 'members',
            'active' => true,
            'filters' => ['groups' => [[
                'properties' => [['key' => 'id', 'type' => 'cohort', 'value' => 999]],
                'rollout_percentage' => 100,
            ]]],
        ];
        $this->makeClient([$members, self::flag([
            [
                'properties' => [[
                    'key' => 'members',
                    'type' => 'flag',
                    'value' => true,
                    'operator' => 'flag_evaluates_to',
                    'dependency_chain' => ['members'],
                ]],
                'rollout_percentage' => 100,
            ],
            [
                'properties' => [
                    ['key' => 'plan', 'type' => 'person', 'value' => 'pro', 'operator' => 'operator_from_the_future'],
                ],
                'rollout_percentage' => 100,
            ],
        ])]);

        $snapshot = $this->client->evaluateFlags(
            'user-1',
            onlyEvaluateLocally: true,
            personPropertyKeysKnownAbsent: [self::ENROLLMENT_KEY]
        );

        $this->assertSame(
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
            $snapshot->getUnresolvedFlags()['beta-feature']
        );
    }

    #[DataProvider('experienceContinuityPropertiesProvider')]
    public function testExperienceContinuityKeepsPrecedence(array $properties): void
    {
        $this->makeClient([self::flag(self::MATCH_EVERYONE, flag: ['ensure_experience_continuity' => true])]);

        $snapshot = $this->evaluateLocally($properties);

        $this->assertSame(
            ['beta-feature' => UnresolvedFlagReason::EXPERIENCE_CONTINUITY],
            $snapshot->getUnresolvedFlags()
        );
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public static function experienceContinuityPropertiesProvider(): iterable
    {
        yield 'no properties' => [[]];
        yield 'enrolled' => [[self::ENROLLMENT_KEY => true]];
        yield 'opted out' => [[self::ENROLLMENT_KEY => false]];
    }

    public function testMissingEnrollmentDoesNotInspectUnsupportedConditions(): void
    {
        $this->makeClient([self::flag(self::STATIC_COHORT)]);

        $snapshot = $this->evaluateLocally([]);

        $this->assertSame(['beta-feature' => UnresolvedFlagReason::MISSING_CONTEXT], $snapshot->getUnresolvedFlags());
        $this->assertSame(0, $this->flagsRequestCount());
    }

    #[DataProvider('booleanProvider')]
    public function testKnownEnrollmentBypassesUnsupportedConditions(bool $value): void
    {
        $this->makeClient([self::flag(self::STATIC_COHORT)]);

        $snapshot = $this->client->evaluateFlags('user-1', personProperties: [self::ENROLLMENT_KEY => $value]);

        $this->assertSame($value, $snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public function testGroupEnrollmentNeedsNoGroupContext(): void
    {
        $this->makeClient(
            [self::flag(self::MATCH_NOBODY, ['aggregation_group_type_index' => 0])],
            ['0' => 'company']
        );

        $snapshot = $this->evaluateLocally([self::ENROLLMENT_KEY => true]);

        $this->assertTrue($snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public function testGroupEnrollmentIgnoresGroupPropertyWhenPersonPropertyIsMissing(): void
    {
        $this->makeClient(
            [self::flag(self::MATCH_EVERYONE, ['aggregation_group_type_index' => 0])],
            ['0' => 'company']
        );

        $snapshot = $this->evaluateLocally([], ['company' => 'acme'], ['company' => [self::ENROLLMENT_KEY => true]]);

        $this->assertSame(['beta-feature' => UnresolvedFlagReason::MISSING_CONTEXT], $snapshot->getUnresolvedFlags());
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public function testGroupEnrollmentCannotOverridePersonOptOut(): void
    {
        $this->makeClient(
            [self::flag(self::MATCH_EVERYONE, ['aggregation_group_type_index' => 0])],
            ['0' => 'company']
        );

        $snapshot = $this->client->evaluateFlags(
            'user-1',
            groups: ['company' => 'acme'],
            personProperties: [self::ENROLLMENT_KEY => false],
            groupProperties: ['company' => [self::ENROLLMENT_KEY => true]]
        );

        $this->assertFalse($snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    #[DataProvider('booleanProvider')]
    public function testUnknownGroupTypeIndexIsDecidedByEnrollment(bool $value): void
    {
        $this->makeClient([self::flag(self::MATCH_EVERYONE, ['aggregation_group_type_index' => 5])]);

        $snapshot = $this->evaluateLocally([self::ENROLLMENT_KEY => $value]);

        $this->assertSame($value, $snapshot->getFlag('beta-feature'));
        $this->assertSame(0, $this->flagsRequestCount());
    }

    public function testDefinitionReasonIgnoresConditionsOfEnrollmentFlag(): void
    {
        $this->assertNull(FeatureFlag::getDefinitionUnresolvedReason(
            self::flag(self::STATIC_COHORT, ['aggregation_group_type_index' => 5]),
            [],
            [],
            []
        ));
        $this->assertSame(
            UnresolvedFlagReason::EXPERIENCE_CONTINUITY,
            FeatureFlag::getDefinitionUnresolvedReason(
                self::flag(self::MATCH_EVERYONE, flag: ['ensure_experience_continuity' => true]),
                [],
                [],
                []
            )
        );
    }

    public function testMatchFeatureFlagPropertiesUsesEnrollment(): void
    {
        $flag = self::flag(self::MATCH_EVERYONE, ['holdout' => self::FULL_HOLDOUT]);

        $this->assertTrue(FeatureFlag::matchFeatureFlagProperties($flag, 'user-1', [self::ENROLLMENT_KEY => 'true']));
        $this->assertFalse(FeatureFlag::matchFeatureFlagProperties($flag, 'user-1', [self::ENROLLMENT_KEY => null]));
    }

    public function testMatchFeatureFlagPropertiesCannotReadEnrollmentForAGroupFlag(): void
    {
        $flag = self::flag(self::MATCH_EVERYONE, ['aggregation_group_type_index' => 0]);

        try {
            FeatureFlag::matchFeatureFlagProperties(
                $flag,
                'acme',
                [self::ENROLLMENT_KEY => true],
                groupTypeMapping: ['0' => 'company']
            );
            $this->fail('Expected an inconclusive result');
        } catch (InconclusiveMatchException $e) {
            $this->assertSame(UnresolvedFlagReason::UNSUPPORTED_DEFINITION, $e->getReason());
        }
    }
}
