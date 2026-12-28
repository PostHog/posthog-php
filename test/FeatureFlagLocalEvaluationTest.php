<?php
// phpcs:ignoreFile
namespace PostHog\Test;

// comment out below to print all logs instead of failing tests
require_once 'test/error_log_mock.php';

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PostHog\FeatureFlag;
use PostHog\Client;
use PostHog\ConditionMatch;
use PostHog\PostHog;
use PostHog\Test\Assets\MockedResponses;
use PostHog\InconclusiveMatchException;
use PostHog\RequiresServerEvaluationException;
use PostHog\UnresolvedFlagReason;
use PostHog\SizeLimitedHash;

class FeatureFlagLocalEvaluationTest extends TestCase
{
    use ClockMockTrait;
    protected const FAKE_API_KEY = "random_key";

    protected Client $client;

    protected MockedHttpClient $http_client;

    public function setUp(): void
    {
        date_default_timezone_set("UTC");

        // This class verifies legacy single-flag local evaluation behavior. Deprecation
        // messages for those methods are asserted in FeatureFlagEvaluationsTest.
        $previous = set_error_handler(
            function (int $errno, string $errstr) use (&$previous) {
                if ($errno === E_USER_DEPRECATED && $this->isLegacyFeatureFlagDeprecation($errstr)) {
                    return true;
                }

                if ($previous !== null) {
                    return $previous($errno, $errstr);
                }

                return false;
            },
            E_USER_DEPRECATED
        );

        // Reset the errorMessages array before each test
        global $errorMessages;
        $errorMessages = [];
    }

    public function tearDown(): void
    {
        restore_error_handler();
    }

    private function isLegacyFeatureFlagDeprecation(string $message): bool
    {
        return str_contains($message, 'Client::getFeatureFlag() is deprecated')
            || str_contains($message, 'Client::isFeatureEnabled() is deprecated')
            || str_contains($message, 'Client::getFeatureFlagPayload() is deprecated');
    }

    public function checkEmptyErrorLogs(): void
    {
        $messages = $this->errorLogsExceptUntypedFlags();
        $this->assertTrue(empty($messages), "Error logs are not empty: " . implode("\n", $messages));
    }

    /** The mocked /flags responses have no typed values, which a debug client logs. */
    private function errorLogsExceptUntypedFlags(): array
    {
        global $errorMessages;
        return array_values(array_filter(
            $errorMessages,
            fn (string $message): bool => !str_contains($message, 'has no typed flag values')
        ));
    }

    private function checkOnlyUnsupportedDefinitionWarning(string $flagKey): void
    {
        $messages = $this->errorLogsExceptUntypedFlags();
        $this->assertCount(1, $messages, "Error logs: " . implode("\n", $messages));
        $this->assertStringContainsString("(reason: unsupported_definition): {$flagKey}.", $messages[0]);
    }

    private function assertHttpCallsEqual(array $expectedCalls): void
    {
        $this->assertEquals(
            $this->normalizeHttpCalls($expectedCalls, false),
            $this->normalizeHttpCalls($this->http_client->calls ?? [], true)
        );
    }

    private function normalizeHttpCalls(array $calls, bool $assertBatchUuids): array
    {
        foreach ($calls as $callIndex => $call) {
            if (!isset($call['payload']) || !is_string($call['payload'])) {
                continue;
            }

            $payload = json_decode($call['payload'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                continue;
            }

            if (isset($payload['batch']) && is_array($payload['batch'])) {
                foreach ($payload['batch'] as $eventIndex => $event) {
                    if (!is_array($event)) {
                        continue;
                    }

                    if (!array_key_exists('uuid', $event)) {
                        if ($assertBatchUuids) {
                            $this->fail('Expected batch event to include a UUID');
                        }
                        continue;
                    }

                    $this->assertMatchesRegularExpression(
                        '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
                        $event['uuid']
                    );
                    unset($payload['batch'][$eventIndex]['uuid']);
                }
            }

            $calls[$callIndex]['payload'] = $payload;
        }

        return $calls;
    }

    public function testMatchPropertyEquals(): void
    {
        $prop = [
            "key" => "key",
            "value" => "value",
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => null,
        ]));

        $prop = [
            "key" => "key",
            "value" => "value",
            "operator" => "exact"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        $prop = [
            "key" => "key",
            "value" => ["value1", "value2", "value3"],
            "operator" => "exact"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value1",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value3",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value4",
        ]));

        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, [
            "key2" => "value",
        ]);
    }

    public function testDefaultExactOperatorWithMissingPropertyIsInconclusive(): void
    {
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty(['key' => 'key', 'value' => 'value'], ['key2' => 'value2']);
    }

    public function testMatchPropertyNotIn(): void
    {
        $prop = [
            "key" => "key",
            "value" => "value",
            "operator" => "is_not"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => null,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "",
        ]));

        $prop = [
            "key" => "key",
            "value" => ["value1", "value2", "value3"],
            "operator" => "is_not"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value4",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value5",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value6",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => null,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value3",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value1",
        ]));

        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, [
            "key2" => "value",
        ]);
    }

    public function testMatchPropertyExactUsesUnicodeLowercase(): void
    {
        $exact = [
            "key" => "key",
            "value" => "Ä",
            "operator" => "exact",
        ];

        self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => "ä"]));

        $exact["value"] = "İ";
        self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => "i\u{0307}"]));
        self::assertFalse(FeatureFlag::matchProperty($exact, ["key" => "i"]));

        $exact["value"] = ["FREE", "Ä"];
        self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => "ä"]));

        $isNot = $exact;
        $isNot["operator"] = "is_not";
        self::assertFalse(FeatureFlag::matchProperty($isNot, ["key" => "ä"]));

        foreach ([["ß", "ss"], ["Σ", "ς"]] as [$filter, $property]) {
            $exact["value"] = $filter;
            self::assertFalse(FeatureFlag::matchProperty($exact, ["key" => $property]));

            $isNot["value"] = $filter;
            self::assertTrue(FeatureFlag::matchProperty($isNot, ["key" => $property]));
        }

        foreach ([["ΟΣ", "ος"], ["ΟΔΟΣ", "οδος"], ["ΠΑΡΑΓΓΕΛΙΕΣ", "παραγγελιες"]] as [$filter, $property]) {
            $exact["value"] = $filter;
            self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => $property]));

            $isNot["value"] = $filter;
            self::assertFalse(FeatureFlag::matchProperty($isNot, ["key" => $property]));
        }

        foreach ([["ΟΣ", "οσ"], ["ΟΔΟΣ", "οδοσ"], ["ΠΑΡΑΓΓΕΛΙΕΣ", "παραγγελιεσ"]] as [$filter, $property]) {
            $exact["value"] = $filter;
            self::assertFalse(FeatureFlag::matchProperty($exact, ["key" => $property]));

            $isNot["value"] = $filter;
            self::assertTrue(FeatureFlag::matchProperty($isNot, ["key" => $property]));
        }

        $exact["value"] = "invalid-\xFF";
        self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => "invalid-\xFF"]));
    }

    public function testMatchPropertyExactUsesBackendBooleanCoercion(): void
    {
        $cases = [
            [false, "banana", true],
            ["false", 0, true],
            [false, ["a" => true], true],
            [true, ["a" => true], false],
            [false, new \stdClass(), true],
            [["false"], null, true],
            [["true", "false"], "true", false],
            [["true", "false"], "pro", true],
            [[], true, true],
            [[], "true", true],
            [[], [], true],
            [[], [true], true],
            [[], false, false],
            [[], "banana", false],
            [["FREE", "PRO"], "pro", true],
        ];

        foreach ($cases as [$filter, $property, $expected]) {
            $exact = ["key" => "key", "value" => $filter, "operator" => "exact"];
            self::assertSame($expected, FeatureFlag::matchProperty($exact, ["key" => $property]));

            $exact["operator"] = "is_not";
            self::assertSame(!$expected, FeatureFlag::matchProperty($exact, ["key" => $property]));
        }
    }

    public function testMatchPropertyStringificationPreservesIntegralFloats(): void
    {
        $exact = [
            "key" => "key",
            "value" => "323.0",
            "operator" => "exact",
        ];

        self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => 323.0]));
        self::assertFalse(FeatureFlag::matchProperty($exact, ["key" => 323]));

        $endsWith = [
            "key" => "key",
            "value" => "3",
            "operator" => "ends_with",
        ];

        self::assertFalse(FeatureFlag::matchProperty($endsWith, ["key" => 323.0]));
        self::assertTrue(FeatureFlag::matchProperty($endsWith, ["key" => 323]));

        foreach ([["1e+20", 1.0e20], ["-1e-7", -1.0e-7], ["INF", INF], ["NAN", NAN]] as [$filter, $property]) {
            $exact["value"] = $filter;
            self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => $property]));
        }
    }

    public function testMatchPropertyStringificationMatchesBackendJson(): void
    {
        $cases = [
            ["[1,2]", [1, 2]],
            ['{"a":2,"b":1}', ["b" => 1, "a" => 2]],
            ['{"outer":{"a":2,"b":1}}', ["outer" => ["b" => 1, "a" => 2]]],
            ["1e-7", 1.0e-7],
            ["1e-6", 1.0e-6],
            ["1.2e-6", 1.2e-6],
            ["1e+16", 1.0e16],
            ["0.00001", 1.0e-5],
            ["0.000099", 9.9e-5],
        ];

        foreach ($cases as [$filter, $property]) {
            $exact = ["key" => "key", "value" => $filter, "operator" => "exact"];
            self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => $property]));

            $exact["operator"] = "is_not";
            self::assertFalse(FeatureFlag::matchProperty($exact, ["key" => $property]));
        }

        $exact = ["key" => "key", "value" => "Array", "operator" => "exact"];
        self::assertFalse(FeatureFlag::matchProperty($exact, ["key" => [1, 2]]));

        $jsonSerializable = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ["b" => 1, "a" => 2];
            }
        };
        $exact["value"] = '{"a":2,"b":1}';
        self::assertTrue(FeatureFlag::matchProperty($exact, ["key" => $jsonSerializable]));
    }

    public function testMatchPropertyReadsAnObjectAsTheValueThatARequestSends(): void
    {
        $sentAs = fn(mixed $json) => new class ($json) implements \JsonSerializable {
            public function __construct(private mixed $json)
            {
            }

            public function jsonSerialize(): mixed
            {
                return $this->json;
            }
        };
        $sentAsItself = new class implements \JsonSerializable {
            public string $plan = "pro";

            public function jsonSerialize(): static
            {
                return $this;
            }
        };
        $date = new class ("2026-01-01") extends \DateTime implements \JsonSerializable {
            public function jsonSerialize(): string
            {
                return "New Year's Day";
            }
        };

        $cases = [
            ["exact", "0190f3a2", $sentAs("0190f3a2")],
            ["gte", 5, $sentAs(5)],
            ["exact", "match", ConditionMatch::Match],
            ["exact", '["match"]', [ConditionMatch::Match]],
            ["exact", '{"plan":"pro"}', $sentAsItself],
            // A date filter still reads a date object itself.
            ["is_date_before", "2030-01-01", $date],
        ];
        foreach ($cases as [$operator, $filter, $property]) {
            $prop = ["key" => "key", "value" => $filter, "operator" => $operator];
            self::assertTrue(FeatureFlag::matchProperty($prop, ["key" => $property]), "{$operator} {$filter}");
        }
    }

    #[DataProvider('presentPresenceOperatorValuesProvider')]
    public function testMatchPropertyPresenceOperatorsTreatPresentValuesAsSet($value): void
    {
        foreach (["is_set" => true, "is_not_set" => false] as $operator => $expected) {
            $prop = [
                "key" => "key",
                "value" => $operator,
                "operator" => $operator,
            ];

            self::assertSame($expected, FeatureFlag::matchProperty($prop, [
                "key" => $value,
            ]));
        }
    }

    public static function presentPresenceOperatorValuesProvider(): array
    {
        return [
            'null' => [null],
            'false' => [false],
            'zero' => [0],
            'empty string' => [''],
            'empty array' => [[]],
            // stdClass is PHP's JSON-object host equivalent and keeps it distinct from [] (an empty array).
            'empty object' => [new \stdClass()],
        ];
    }

    public function testMatchPropertyPresenceOperatorsAreInconclusiveForOmittedKey(): void
    {
        foreach (["is_set", "is_not_set"] as $operator) {
            $prop = [
                "key" => "key",
                "value" => $operator,
                "operator" => $operator,
            ];

            try {
                FeatureFlag::matchProperty($prop, [
                    "key2" => "value",
                ]);
                self::fail("Expected InconclusiveMatchException for operator {$operator}");
            } catch (InconclusiveMatchException $exception) {
                self::assertInstanceOf(InconclusiveMatchException::class, $exception);
            }
        }
    }

    public function testMatchPropertyContains(): void
    {
        $prop = [
            "key" => "key",
            "value" => "valUe",
            "operator" => "icontains"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value3",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value4",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "343tfvalue5",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "Alakazam",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 123,
        ]));

        $prop = [
            "key" => "key",
            "value" => 3,
            "operator" => "icontains"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "3",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 323,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "val3",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "three",
        ]));

        // Case folding is ASCII-only, mirroring the flags service.
        $prop["value"] = "ä";
        self::assertFalse(FeatureFlag::matchProperty($prop, ["key" => "ÄBC"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["key" => "äbc"]));
    }

    public function testMatchPropertyNotContainsNegatesMatchAtOffsetZero(): void
    {
        $prop = [
            "key" => "key",
            "value" => "VALUE",
            "operator" => "not_icontains",
        ];

        self::assertFalse(FeatureFlag::matchProperty($prop, ["key" => "value suffix"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["key" => "prefix value suffix"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["key" => "different"]));
    }

    public function testMatchPropertyStartsWith(): void
    {
        $prop = [
            "key" => "key",
            "value" => "Val",
            "operator" => "starts_with"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "VALUE",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "vaLue4",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "prevalue",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "Alakazam",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 123,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => null,
        ]));

        $prop = [
            "key" => "key",
            "value" => 3,
            "operator" => "starts_with"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "3",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 323,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 123,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "val3",
        ]));

        $prop = [
            "key" => "key",
            "value" => "Val",
            "operator" => "not_starts_with"
        ];

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "VALUE",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "prevalue",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "Alakazam",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => null,
        ]));

        // Case folding is ASCII-only, mirroring the flags service: non-ASCII
        // characters do not match across case.
        $prop = [
            "key" => "key",
            "value" => "ä",
            "operator" => "starts_with"
        ];

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "ÄBC",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "äbc",
        ]));
    }

    public function testMatchPropertyEndsWith(): void
    {
        $prop = [
            "key" => "key",
            "value" => "lUe",
            "operator" => "ends_with"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "VALUE",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "343tfvalue",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "Alakazam",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 123,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => null,
        ]));

        $prop = [
            "key" => "key",
            "value" => 3,
            "operator" => "ends_with"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "3",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 323,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 13,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 321,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "3val",
        ]));

        $prop = [
            "key" => "key",
            "value" => "lUe",
            "operator" => "not_ends_with"
        ];

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "VALUE",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "Alakazam",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => null,
        ]));

        // Case folding is ASCII-only, mirroring the flags service: non-ASCII
        // characters do not match across case.
        $prop = [
            "key" => "key",
            "value" => "é",
            "operator" => "ends_with"
        ];

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "CAFÉ",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "café",
        ]));
    }

    public function testMatchPropertyUnknownOperatorIsInconclusive(): void
    {
        $prop = [
            "key" => "key",
            "value" => "value",
            "operator" => "future_operator"
        ];

        $this->expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]);
    }

    public function testMatchPropertyStartsWithEndsWithMissingKeyIsInconclusive(): void
    {
        foreach (["starts_with", "not_starts_with", "ends_with", "not_ends_with"] as $operator) {
            $prop = [
                "key" => "key",
                "value" => "Val",
                "operator" => $operator
            ];

            try {
                FeatureFlag::matchProperty($prop, [
                    "key2" => "value",
                ]);
                self::fail("Expected InconclusiveMatchException for operator {$operator}");
            } catch (InconclusiveMatchException $exception) {
                self::assertInstanceOf(InconclusiveMatchException::class, $exception);
            }
        }
    }

    public function testMatchPropertyRegex(): void
    {
        $prop = [
            "key" => "key",
            "value" => ".com",
            "operator" => "regex"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value.com",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "value2.com",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => ".com343tfvalue5",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "Alakazam",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 123,
        ]));


        $prop = [
            "key" => "key",
            "value" => "3",
            "operator" => "regex"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "3",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 323,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "val3",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "three",
        ]));

        $prop = [
            "key" => "key",
            "value" => "?*",
            "operator" => "regex"
        ];

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value2",
        ]));

        $prop = [
            "key" => "key",
            "value" => "4",
            "operator" => "regex"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "4",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 4,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "value",
        ]));
    }

    #[DataProvider('regexLikeFlagsServiceProvider')]
    public function testMatchPropertyRegexMatchesLikeFlagsService(
        string $operator,
        $pattern,
        $propertyValue,
        bool $expected
    ): void {
        $prop = [
            "key" => "key",
            "value" => $pattern,
            "operator" => $operator,
        ];

        self::assertSame($expected, FeatureFlag::matchProperty($prop, [
            "key" => $propertyValue,
        ]));
    }

    public static function regexLikeFlagsServiceProvider(): array
    {
        return [
            'unescaped slash' => ["regex", "^https://example\\.com/", "https://example.com/pricing", true],
            'unescaped slash negated' => ["not_regex", "^https://example\\.com/", "https://example.com/pricing", false],
            'slash mid pattern' => ["regex", "a/b", "a/b", true],
            'escaped slash' => ["regex", "a\\/b", "a/b", true],
            'escaped backslash before slash' => ["regex", "a\\\\/b", "a\\/b", true],
            'bracket class' => ["regex", "[abc]", "b", true],
            'bracket class negated' => ["not_regex", "[abc]", "b", false],
            'parenthesized alternation' => ["regex", "(foo|bar)", "xbarx", true],
            'slash-wrapped pattern is literal' => ["regex", "/abc/i", "ABC", false],
            'slash-wrapped pattern matches literally' => ["regex", "/abc/i", "x/abc/iy", true],
            'empty pattern' => ["regex", "", "admin@example.com", true],
            'empty pattern negated' => ["not_regex", "", "admin@example.com", false],
            'invalid pattern' => ["regex", "[", "admin@example.com", false],
            'invalid pattern negated' => ["not_regex", "[", "admin@example.com", false],
            'case sensitive' => ["regex", "EXAMPLE", "admin@example.com", false],
            'inline case flag' => ["regex", "(?i)EXAMPLE", "admin@example.com", true],
            'unicode word' => ["regex", "^\\w+$", "héllo", true],
            'unicode dot' => ["regex", "^.$", "é", true],
            'numeric pattern' => ["regex", 12, 123, true],
            'boolean property' => ["regex", "^true$", true, true],
            'float property' => ["regex", "^1\\.0$", 1.0, true],
            'array property' => ["regex", "\\[1,2\\]", [1, 2], true],
            'null property' => ["regex", "^null$", null, true],
            'null property negated' => ["not_regex", "x", null, true],
        ];
    }

    public function testMatchPropertyRegexExecutionFailureIsInconclusive(): void
    {
        foreach (["regex", "not_regex"] as $operator) {
            try {
                FeatureFlag::matchProperty([
                    "key" => "key",
                    "value" => "x",
                    "operator" => $operator,
                ], [
                    "key" => "\xff",
                ]);
                self::fail("Expected {$operator} to be inconclusive");
            } catch (InconclusiveMatchException $exception) {
                self::assertInstanceOf(InconclusiveMatchException::class, $exception);
            }
        }
    }

    public function testMatchPropertyMathOperators(): void
    {
        $prop = [
            "key" => "key",
            "value" => 1,
            "operator" => "gt"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 2,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 3,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 0,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => -1,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "23",
        ]));

        $prop = [
            "key" => "key",
            "value" => 1,
            "operator" => "lt"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 0,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => -1,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => -3,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 1,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "1",
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "3",
        ]));

        $prop = [
            "key" => "key",
            "value" => 1,
            "operator" => "gte"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 1,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 2,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 0,
        ]));

        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => -1,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "3",
        ]));

        $prop = [
            "key" => "key",
            "value" => 43,
            "operator" => "lte"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 0,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 43,
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => 42,
        ]));


        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => 44,
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "1",
        ]));
        self::assertFalse(FeatureFlag::matchProperty($prop, [
            "key" => "50",
        ]));

        self::assertTrue(FeatureFlag::matchProperty($prop, [
            "key" => "3",
        ]));

        $prop_e = [
            "key" => "key",
            "value" => "30",
            "operator" => "lt"
        ];
        self::assertTrue(FeatureFlag::matchProperty($prop_e, [
            "key" => "29",
        ]));
        self::assertFalse(FeatureFlag::matchProperty($prop_e, [
            "key" => "100",
        ]));
        self::assertFalse(FeatureFlag::matchProperty($prop_e, [
            "key" => 100,
        ]));

    }

    #[DataProvider('numericOrderingProvider')]
    public function testMatchPropertyNumericOrdering($actual, $filter, string $operator, bool $expected): void
    {
        self::assertSame($expected, FeatureFlag::matchProperty(
            ['key' => 'number', 'value' => $filter, 'operator' => $operator],
            ['number' => $actual]
        ));
    }

    public static function numericOrderingProvider(): iterable
    {
        $operators = ['gt', 'gte', 'lt', 'lte'];
        foreach ([
            [10, 2, [true, true, false, false]],
            [100, 30, [true, true, false, false]],
            [10, 5, [true, true, false, false]],
            [5, 10, [false, false, true, true]],
            [10, 10, [false, true, false, true]],
            [-10, -2, [false, false, true, true]],
            [0, 0, [false, true, false, true]],
        ] as [$actual, $filter, $expected]) {
            foreach ([$actual, (string) $actual] as $property) {
                foreach ([$filter, (string) $filter] as $condition) {
                    foreach ($operators as $index => $operator) {
                        yield "$operator " . gettype($property) . " $property / " . gettype($condition) . " $condition"
                            => [$property, $condition, $operator, $expected[$index]];
                    }
                }
            }
        }

        foreach ([
            ['+10', 10.0], ['-10', -10.0], ['10.', 10.0], ['+.5', 0.5],
            ['-.5', -0.5], ['01.50', 1.5], ['1e2', 100.0], ['-2E+1', -20.0],
            ['2.5e-1', 0.25], ['-0', 0.0], ['1e-9999', 0.0],
            ['9007199254740993', 9007199254740992.0],
            ['1.7976931348623157e308', PHP_FLOAT_MAX],
        ] as [$string, $number]) {
            foreach ([[$string, $number], [$number, $string], [$string, $string]] as [$actual, $filter]) {
                foreach ($operators as $index => $operator) {
                    yield "$operator decimal $string " . gettype($actual) . '/' . gettype($filter)
                        => [$actual, $filter, $operator, [false, true, false, true][$index]];
                }
            }
        }
        yield 'integer operands round to binary64' => [9007199254740993, 9007199254740992, 'gt', false];
    }

    public static function invalidNumericOperandProvider(): iterable
    {
        $invalid = [
            'empty' => '', 'partial' => '10px', 'padded' => ' 10 ',
            'leading space' => ' 10', 'trailing space' => '10 ',
            'newline' => "10\n", 'leading newline' => "\n10", 'tab' => "10\t",
            'underscore' => '1_0', 'hex' => '0x10', 'comma' => '1,5',
            'unicode digit' => '١٠', 'incomplete exponent' => '1e', 'dot' => '.',
            'nan string' => 'NaN', 'infinity string' => 'Infinity', 'inf string' => '-inf', 'null string' => 'null',
            'overflow string' => '1e309', 'negative overflow string' => '-1e309',
            'nan' => NAN, 'infinity' => INF, 'negative infinity' => -INF,
            'null' => null, 'true' => true, 'false' => false,
            'array' => [], 'numeric array' => [10], 'object' => (object) ['number' => 10],
        ];
        foreach (['gt', 'gte', 'lt', 'lte'] as $operator) {
            foreach ($invalid as $name => $value) {
                yield "$operator $name" => [$operator, $value];
            }
        }
    }

    #[DataProvider('invalidNumericOperandProvider')]
    public function testMatchPropertyInvalidNumericActualDoesNotMatch(string $operator, $actual): void
    {
        foreach ([2, '2'] as $filter) {
            self::assertFalse(FeatureFlag::matchProperty(
                ['key' => 'number', 'value' => $filter, 'operator' => $operator],
                ['number' => $actual]
            ));
        }
    }

    #[DataProvider('invalidNumericOperandProvider')]
    public function testMatchPropertyInvalidNumericFilterIsInconclusive(string $operator, $filter): void
    {
        foreach ([10, '10', null] as $actual) {
            try {
                FeatureFlag::matchProperty(
                    ['key' => 'number', 'value' => $filter, 'operator' => $operator],
                    ['number' => $actual]
                );
                self::fail('Expected an invalid numeric filter to be inconclusive');
            } catch (InconclusiveMatchException $exception) {
                self::assertSame('The number set on the flag is not a valid format', $exception->getMessage());
            }
        }
    }

    public function testMatchPropertyMissingNumericActualIsInconclusive(): void
    {
        foreach (['gt', 'gte', 'lt', 'lte'] as $operator) {
            try {
                FeatureFlag::matchProperty(['key' => 'number', 'value' => '2', 'operator' => $operator], []);
                self::fail('Expected a missing numeric property to be inconclusive');
            } catch (InconclusiveMatchException $exception) {
                self::assertSame("Can't match properties without a given property value", $exception->getMessage());
            }
        }
    }

    public function testMatchPropertyDateOperators(): void
    {
        // is date before
        $prop_a = [
            "key" => "key",
            "value" => "2022-05-01",
            "operator" => "is_date_before"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop_a, [
            "key" => "2022-03-01",
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_a, [
            "key" => "2022-04-30",
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_a, [
            "key" => new \DateTime('2022-04-30'),
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_a, [
            "key" => new \DateTime('2022-04-30 01:02:03'),
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_a, [
            "key" => new \DateTime('2022-04-30T00:00:00+02:00'),
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_a, [
            "key" => new \DateTime('2022-04-30'),
        ]));
        self::assertFalse(FeatureFlag::matchProperty($prop_a, [
            "key" => "2022-05-30",
        ]));

        // is date after
        // is date after
        // const property_b = { key: 'key', value: '2022-05-01', operator: 'is_date_after' }
        // expect(matchProperty(property_b, { key: '2022-05-02' })).toBe(true)
        // expect(matchProperty(property_b, { key: '2022-05-30' })).toBe(true)
        // expect(matchProperty(property_b, { key: new Date(2022, 4, 30) })).toBe(true)
        // expect(matchProperty(property_b, { key: new Date('2022-05-30') })).toBe(true)
        // expect(matchProperty(property_b, { key: '2022-04-30' })).toBe(false)
        $prop_b = [
            "key" => "key",
            "value" => "2022-05-01",
            "operator" => "is_date_after"
        ];
        self::assertTrue(FeatureFlag::matchProperty($prop_b, [
            "key" => "2022-05-02",
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_b, [
            "key" => "2022-05-30",
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_b, [
            "key" => new \DateTime('2022-05-30'),
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_b, [
            "key" => new \DateTime('2022-05-30 01:02:03'),
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_b, [
            "key" => new \DateTime('2022-05-30T00:00:00+02:00'),
        ]));
        self::assertFalse(FeatureFlag::matchProperty($prop_b, [
            "key" => "2022-04-30",
        ]));

        // // Timezone
        $prop_d = [
            "key" => "key",
            "value" => "2022-04-05 12:34:12 +01:00",
            "operator" => "is_date_before"
        ];
        self::assertFalse(FeatureFlag::matchProperty($prop_d, [
            "key" => "2022-05-30",
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_d, [
            "key" => "2022-03-30",
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_d, [
            "key" => "2022-04-05 12:34:11+01:00",
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_d, [
            "key" => "2022-04-05 11:34:11 +00:00",
        ]));
        self::assertFalse(FeatureFlag::matchProperty($prop_d, [
            "key" => "2022-04-05 11:34:13 +00:00",
        ]));
    }

    public static function invalidAbsoluteDateCases(): array
    {
        return [
            'invalid property' => ['2022-05-01', 'abcdef'],
            'oversized numeric date' => ['2022-05-01', '62802180000012345'],
            'invalid condition' => ['abcd123', '2022-05-30'],
        ];
    }

    #[DataProvider('invalidAbsoluteDateCases')]
    public function testMalformedAbsoluteDateThrows(string $condition, string $value): void
    {
        self::expectException(Exception::class);
        self::expectExceptionMessage('Failed to parse time string');
        FeatureFlag::matchProperty([
            'key' => 'key', 'value' => $condition, 'operator' => 'is_date_before',
        ], ['key' => $value]);
    }

    public function testMatchPropertyRelativeDateOperators(): void
    {
        $this->executeAtFrozenDateTime(new \DateTime('2022-05-01'), function () {

            $prop_a = [
                "key" => "key",
                "value" => "-6h",
                "operator" => "is_date_before"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_a, [
                "key" => "2022-03-01",
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_a, [
                "key" => "2022-04-30",
            ]));

            self::assertTrue(FeatureFlag::matchProperty($prop_a, [
                "key" => new \DateTime('2022-04-30 01:02:03'),
            ]));
            // false because date comparison, instead of datetime, so reduces to same date
            self::assertFalse(FeatureFlag::matchProperty($prop_a, [
                "key" => new \DateTime('2022-04-30 19:02:03'),
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_a, [
                "key" => new \DateTime('2022-04-30T01:02:03+02:00'),
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_a, [
                "key" => new \DateTime('2022-04-30T20:02:03+02:00'),
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_a, [
                "key" => new \DateTime('2022-04-30T19:59:03+02:00'),
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_a, [
                "key" => new \DateTime('2022-04-30'),
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_a, [
                "key" => "2022-05-30",
            ]));

            // // # can't be an invalid string
            try {
                FeatureFlag::matchProperty($prop_a, [
                    "key" => "abcdef",
                ]);
                self::fail('Expected malformed property date to throw');
            } catch (Exception $exception) {
                self::assertStringContainsString("Failed to parse time string (abcdef) at position 0 (a): The timezone could not be found in the database", $exception->getMessage());
            }

            $prop_b = [
                "key" => "key",
                "value" => "1h",
                "operator" => "is_date_after"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_b, [
                "key" => "2022-05-02",
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_b, [
                "key" => "2022-05-30",
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_b, [
                "key" => new \DateTime('2022-05-30'),
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_b, [
                "key" => new \DateTime('2022-05-30 01:02:03'),
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_b, [
                "key" => new \DateTime('2022-04-30 01:02:03'),
            ]));

            $prop_c = [
                "key" => "key",
                "value" => 1234,
                "operator" => "is_date_after"
            ];

            try {
                FeatureFlag::matchProperty($prop_c, [
                    "key" => "2022-05-30",
                ]);
                self::fail('Expected invalid condition date to be inconclusive');
            } catch (InconclusiveMatchException $exception) {
                self::assertStringContainsString("The date provided 1234 must be a string or date object", $exception->getMessage());
            }

            try {
                FeatureFlag::matchProperty($prop_a, [
                    "key" => 1,
                ]);
                self::fail('Expected invalid property date to be inconclusive');
            } catch (InconclusiveMatchException $exception) {
                self::assertStringContainsString("The date provided 1 must be a string or date object", $exception->getMessage());
            }

            // # Try all possible relative dates
            $prop_e = [
                "key" => "key",
                "value" => "1h",
                "operator" => "is_date_before"
            ];
            self::assertFalse(FeatureFlag::matchProperty($prop_e, [
                "key" => "2022-05-01 00:00:00",
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_e, [
                "key" => "2022-04-30 22:00:00",
            ]));

            $prop_f = [
                "key" => "key",
                "value" => "1d",
                "operator" => "is_date_before"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_f, [
                "key" => "2022-04-29 23:59:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_f, [
                "key" => "2022-04-30 00:00:01",
            ]));

            $prop_g = [
                "key" => "key",
                "value" => "1w",
                "operator" => "is_date_before"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_g, [
                "key" => "2022-04-23 00:00:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_g, [
                "key" => "2022-04-24 00:00:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_g, [
                "key" => "2022-04-24 00:00:01",
            ]));

            $prop_h = [
                "key" => "key",
                "value" => "1m",
                "operator" => "is_date_before"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_h, [
                "key" => "2022-03-01 00:00:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_h, [
                "key" => "2022-04-05 00:00:00",
            ]));

            $prop_i = [
                "key" => "key",
                "value" => "1y",
                "operator" => "is_date_before"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_i, [
                "key" => "2021-04-28 00:00:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_i, [
                "key" => "2021-05-01 00:00:01",
            ]));

            $prop_j = [
                "key" => "key",
                "value" => "122h",
                "operator" => "is_date_after"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_j, [
                "key" => "2022-05-01 00:00:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_j, [
                "key" => "2022-04-23 01:00:00",
            ]));

            $prop_k = [
                "key" => "key",
                "value" => "2d",
                "operator" => "is_date_after"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_k, [
                "key" => "2022-05-01 00:00:00",
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_k, [
                "key" => "2022-04-29 00:00:01",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_k, [
                "key" => "2022-04-29 00:00:00",
            ]));

            $prop_l = [
                "key" => "key",
                "value" => "-02w",
                "operator" => "is_date_after"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_l, [
                "key" => "2022-05-01 00:00:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_l, [
                "key" => "2022-04-16 00:00:00",
            ]));

            $prop_m = [
                "key" => "key",
                "value" => "1m",
                "operator" => "is_date_after"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_m, [
                "key" => "2022-04-01 00:00:01",
            ]));

            self::assertFalse(FeatureFlag::matchProperty($prop_m, [
                "key" => "2022-04-01 00:00:00",
            ]));

            $prop_n = [
                "key" => "key",
                "value" => "-1y",
                "operator" => "is_date_after"
            ];
            self::assertTrue(FeatureFlag::matchProperty($prop_n, [
                "key" => "2022-05-01 00:00:00",
            ]));
            self::assertTrue(FeatureFlag::matchProperty($prop_n, [
                "key" => "2021-05-01 00:00:01",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_n, [
                "key" => "2021-05-01 00:00:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_n, [
                "key" => "2021-04-30 00:00:00",
            ]));
            self::assertFalse(FeatureFlag::matchProperty($prop_n, [
                "key" => "2021-03-01 12:13:00",
            ]));
        });
    }

    public function testMatchPropertyWithNones(): void
    {
        $prop_a = [
            "key" => "key",
            "value" => "null",
            "operator" => "is_not"
        ];

        self::assertFalse(FeatureFlag::matchProperty($prop_a, [
            "key" => null,
        ]));
        self::assertFalse(FeatureFlag::matchProperty($prop_a, [
            "key" => "null",
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_a, [
            "key" => "nul",
        ]));

        $prop_b = [
            "key" => "key",
            "value" => "null",
            "operator" => "is_set"
        ];

        self::assertTrue(FeatureFlag::matchProperty($prop_b, [
            "key" => null,
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_b, [
            "key" => "null",
        ]));

        $prop_c = [
            "key" => "key",
            "value" => "null",
            "operator" => "regex"
        ];
        self::assertTrue(FeatureFlag::matchProperty($prop_c, [
            "key" => null,
        ]));
        self::assertTrue(FeatureFlag::matchProperty($prop_c, [
            "key" => "null",
        ]));

    }

    public function testRelativeDateParsingInvalidInput()
    {
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('1'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('1x'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('1.2y'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('1z'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('1s'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('123344000m'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('bazinga'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('000bello'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('000hello'));

        self::assertNotNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('000h'));
        self::assertNotNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('1000h'));

    }

    public function testRelativeDateParsingOverflow()
    {
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('1000000h'));
        self::assertNull(FeatureFlag::relativeDateParseForFeatureFlagMatching('100000000000000000y'));
    }

    public function testRelativeDateParsingHours()
    {

        $this->executeAtFrozenDateTime(new \DateTime('2020-01-01T12:01:20Z'), function () {
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1h'), new \DateTime('2020-01-01T11:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('2h'), new \DateTime('2020-01-01T10:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('24h'), new \DateTime('2019-12-31T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('30h'), new \DateTime('2019-12-31T06:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('48h'), new \DateTime('2019-12-30T12:01:20Z'));

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('24h'), FeatureFlag::relativeDateParseForFeatureFlagMatching('1d'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('48h'), FeatureFlag::relativeDateParseForFeatureFlagMatching('2d'));
        });
    }

    public function testRelativeDateParsingDays()
    {
        $this->executeAtFrozenDateTime(new \DateTime('2020-01-01T12:01:20Z'), function () {
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1d'), new \DateTime('2019-12-31T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('2d'), new \DateTime('2019-12-30T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('7d'), new \DateTime('2019-12-25T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('14d'), new \DateTime('2019-12-18T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('30d'), new \DateTime('2019-12-02T12:01:20Z'));

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('7d'), FeatureFlag::relativeDateParseForFeatureFlagMatching('1w'));
        });
    }

    public function testRelativeDateParsingWeeks()
    {
        $this->executeAtFrozenDateTime(new \DateTime('2020-01-01T12:01:20Z'), function () {
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1w'), new \DateTime('2019-12-25T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('2w'), new \DateTime('2019-12-18T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('4w'), new \DateTime('2019-12-04T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('8w'), new \DateTime('2019-11-06T12:01:20Z'));

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1m'), new \DateTime('2019-12-01T12:01:20Z'));
            self::assertNotEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('4w'), FeatureFlag::relativeDateParseForFeatureFlagMatching('1m'));
        });
    }

    public function testRelativeDateParsingMonths()
    {
        $this->executeAtFrozenDateTime(new \DateTime('2020-01-01T12:01:20Z'), function () {
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1m'), new \DateTime('2019-12-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('2m'), new \DateTime('2019-11-01T12:01:20Z'));

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('4m'), new \DateTime('2019-09-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('5m'), new \DateTime('2019-08-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('6m'), new \DateTime('2019-07-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('8m'), new \DateTime('2019-05-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('10m'), new \DateTime('2019-03-01T12:01:20Z'));

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('24m'), new \DateTime('2018-01-01T12:01:20Z'));

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1y'), new \DateTime('2019-01-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('12m'), FeatureFlag::relativeDateParseForFeatureFlagMatching('1y'));
        });

        $this->executeAtFrozenDateTime(new \DateTime('2020-04-03T00:00:00Z'), function () {
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1m'), new \DateTime('2020-03-03T00:00:00Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('2m'), new \DateTime('2020-02-03T00:00:00Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('4m'), new \DateTime('2019-12-03T00:00:00Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('8m'), new \DateTime('2019-08-03T00:00:00Z'));

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1y'), new \DateTime('2019-04-03T00:00:00Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('12m'), FeatureFlag::relativeDateParseForFeatureFlagMatching('1y'));

        });
    }

    public static function relativeDateClampProvider(): array
    {
        return [
            'one month from March 31' => ['2025-03-31T12:00:00Z', '1m', '2025-02-28T12:00:00Z'],
            'one month from May 31' => ['2025-05-31T12:00:00Z', '1m', '2025-04-30T12:00:00Z'],
            'one month into a leap February' => ['2024-03-31T12:00:00Z', '1m', '2024-02-29T12:00:00Z'],
            'two months keep the February clamp' => ['2025-03-31T12:00:00Z', '2m', '2025-01-28T12:00:00Z'],
            'thirteen months' => ['2025-03-31T12:00:00Z', '13m', '2024-02-28T12:00:00Z'],
            'ten months from December 31' => ['2025-12-31T12:00:00Z', '10m', '2025-02-28T12:00:00Z'],
            'twelve months pass through February' => ['2019-01-29T12:00:00Z', '12m', '2018-01-28T12:00:00Z'],
            'one year does not' => ['2019-01-29T12:00:00Z', '1y', '2018-01-29T12:00:00Z'],
            'zero months' => ['2025-03-31T12:00:00Z', '0m', '2025-03-31T12:00:00Z'],
            'one year from February 29' => ['2024-02-29T12:00:00Z', '1y', '2023-02-28T12:00:00Z'],
            'four years from February 29' => ['2024-02-29T12:00:00Z', '4y', '2020-02-28T12:00:00Z'],
            'zero years from February 29' => ['2024-02-29T12:00:00Z', '0y', '2024-02-29T12:00:00Z'],
        ];
    }

    #[DataProvider('relativeDateClampProvider')]
    public function testRelativeDateParsingClampsAfterEveryStep(string $now, string $value, string $expected)
    {
        $this->executeAtFrozenDateTime(new \DateTime($now), function () use ($value, $expected) {
            self::assertEquals(new \DateTime($expected), FeatureFlag::relativeDateParseForFeatureFlagMatching($value));
        });
    }

    public function testRelativeDateParsingYears()
    {
        $this->executeAtFrozenDateTime(new \DateTime('2020-01-01T12:01:20Z'), function () {

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1y'), new \DateTime('2019-01-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('2y'), new \DateTime('2018-01-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('4y'), new \DateTime('2016-01-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('8y'), new \DateTime('2012-01-01T12:01:20Z'));

            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('1y'), new \DateTime('2019-01-01T12:01:20Z'));
            self::assertEquals(FeatureFlag::relativeDateParseForFeatureFlagMatching('12m'), FeatureFlag::relativeDateParseForFeatureFlagMatching('1y'));
        });
    }






    public function testFlagPersonProperties()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_REQUEST);

        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );

        PostHog::init(null, null, $this->client);

        $this->assertTrue(PostHog::getFeatureFlag('person-flag', 'some-distinct-id', [], ["region" => "USA"]));
        $this->assertFalse(PostHog::getFeatureFlag('person-flag', 'some-distinct-id-2', [], ["region" => "Canada"]));

        $this->checkEmptyErrorLogs();
    }

    public function testFlagDistinctIdPropertyIsAvailableForLocalEvaluationOnly()
    {
        $localEvaluationResponse = MockedResponses::LOCAL_EVALUATION_SIMPLE_REQUEST;
        $localEvaluationResponse['flags'][0]['key'] = 'distinct-id-flag';
        $localEvaluationResponse['flags'][0]['filters']['groups'][0]['properties'] = [
            [
                'key' => 'distinct_id',
                'operator' => 'exact',
                'value' => 'some-distinct-id',
                'type' => 'person',
            ],
        ];

        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: $localEvaluationResponse);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);
        $this->http_client->calls = array();

        $personProperties = ['region' => 'USA'];
        $this->assertTrue(PostHog::getFeatureFlag(
            'distinct-id-flag',
            'some-distinct-id',
            [],
            $personProperties,
            [],
            true,
            false
        ));
        $this->assertEquals(['region' => 'USA'], $personProperties);
        $this->assertEquals(array(), $this->http_client->calls);

        $this->checkEmptyErrorLogs();
    }

    public function testRegexFlagEvaluatesLocallyLikeFlagsService()
    {
        $localEvaluationResponse = MockedResponses::LOCAL_EVALUATION_SIMPLE_REQUEST;
        $localEvaluationResponse['flags'][0]['key'] = 'regex-flag';
        $localEvaluationResponse['flags'][0]['filters']['groups'][0]['properties'] = [
            [
                'key' => 'landing_page',
                'operator' => 'regex',
                'value' => '^https://example\\.com/pricing',
                'type' => 'person',
            ],
        ];

        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: $localEvaluationResponse);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);
        $this->http_client->calls = array();

        $this->assertTrue(PostHog::getFeatureFlag(
            'regex-flag',
            'some-distinct-id',
            [],
            ['landing_page' => 'https://example.com/pricing?plan=team'],
            [],
            true,
            false
        ));
        $this->assertFalse(PostHog::getFeatureFlag(
            'regex-flag',
            'some-distinct-id',
            [],
            ['landing_page' => ['https://example.com/blog']],
            [],
            true,
            false
        ));
        $this->assertEquals(array(), $this->http_client->calls);

        $this->checkEmptyErrorLogs();
    }

    public function testFlagPersonBooleanProperties()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_BOOLEAN_REQUEST);

        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );

        PostHog::init(null, null, $this->client);

        $this->assertTrue(PostHog::getFeatureFlag('person-flag', 'some-distinct-id', [], ["region" => "true", "region_array" => "true"], [], true, false));

        PostHog::flush();
        $this->assertEquals(
            $this->http_client->calls,
            array(
                0 => array(
                    "path" => "/flags/definitions?send_cohorts&token=random_key",
                    "payload" => null,
                    "extraHeaders" => array(0 => 'User-Agent: posthog-php/' . PostHog::VERSION, 1 => 'Authorization: Bearer test'),
                    "requestOptions" => array("includeEtag" => true),
                ),
                // no decide or capture calls
            )
        );

        $this->checkEmptyErrorLogs();

        // reset calls
        $this->http_client->calls = array();

        $this->assertTrue(PostHog::getFeatureFlag('person-flag', 'some-distinct-id', [], ["region" => "true", "region_array" => true], [], true, false));
        $this->assertTrue(PostHog::getFeatureFlag('person-flag', 'some-distinct-id', [], ["region" => true, "region_array" => true], [], true, false));
        $this->assertTrue(PostHog::getFeatureFlag('person-flag', 'some-distinct-id', [], ["region" => true, "region_array" => "true"], [], true, false));
        $this->assertFalse(PostHog::getFeatureFlag('person-flag', 'some-distinct-id', [], ["region" => 1, "region_array" => "1"], [], true, false));
        $this->assertFalse(PostHog::getFeatureFlag('person-flag', 'some-distinct-id', [], ["region" => true, "region_array" => "1"], [], true, false));
        $this->assertFalse(PostHog::getFeatureFlag('person-flag', 'some-distinct-id', [], ["region" => "1", "region_array" => "true"], [], true, false));

        $this->assertEquals(
            $this->http_client->calls,
            array()
                // no decide or capture calls
        );

        $this->assertTrue(PostHog::getFeatureFlag('person-flag-with-boolean', 'some-distinct-id', [], ["region" => "true", "region_array" => true], [], true, false));
        $this->assertTrue(PostHog::getFeatureFlag('person-flag-with-boolean', 'some-distinct-id', [], ["region" => "true", "region_array" => true], [], true, false));
        $this->assertTrue(PostHog::getFeatureFlag('person-flag-with-boolean', 'some-distinct-id', [], ["region" => true, "region_array" => true], [], true, false));
        $this->assertTrue(PostHog::getFeatureFlag('person-flag-with-boolean', 'some-distinct-id', [], ["region" => true, "region_array" => "true"], [], true, false));
        $this->assertFalse(PostHog::getFeatureFlag('person-flag-with-boolean', 'some-distinct-id', [], ["region" => true, "region_array" => "false"], [], true, false));
        $this->assertFalse(PostHog::getFeatureFlag('person-flag-with-boolean', 'some-distinct-id', [], ["region" => false, "region_array" => "true"], [], true, false));

        $this->assertEquals(
            $this->http_client->calls,
            array()
                // no decide or capture calls
        );

        $this->assertTrue(PostHog::getFeatureFlag('person-flag-with-boolean-icontains', 'some-distinct-id', [], ["region" => "true", "region_array" => true], [], true, false));
        $this->assertTrue(PostHog::getFeatureFlag('person-flag-with-boolean-icontains', 'some-distinct-id', [], ["region" => true, "region_array" => true], [], true, false));
        $this->assertFalse(PostHog::getFeatureFlag('person-flag-with-boolean-icontains', 'some-distinct-id', [], ["region" => false, "region_array" => "true"], [], true, false));

        $this->assertEquals(
            $this->http_client->calls,
            array()
                // no decide or capture calls
        );
    }

    public function testFlagGroupProperties()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_GROUP_PROPERTIES_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertFalse(PostHog::getFeatureFlag('group-flag', 'some-distinct-1', [], [], ["company" => ["name" => "Project Name 1"]]));
        $this->assertFalse(PostHog::getFeatureFlag('group-flag', 'some-distinct-2', [], [], ["company" => ["name" => "Project Name 2"]]));
        $this->assertTrue(PostHog::getFeatureFlag('group-flag', 'some-distinct-id', ["company" => "amazon_without_rollout"], [], ["company" => ["name" => "Project Name 1"]]));
        $this->assertFalse(PostHog::getFeatureFlag('group-flag', 'some-distinct-id', ["company" => "amazon"], [], ["company" => ["name" => "Project Name 1"]]));
        $this->assertFalse(PostHog::getFeatureFlag('group-flag', 'some-distinct-id', ["company" => "amazon_without_rollout"], [], ["company" => ["name" => "Project Name 2"]]));
        $this->assertEquals(PostHog::getFeatureFlag('group-flag', 'some-distinct-id', ["company" => "amazon"], [], ["company" => []]), 'decide-fallback-value');
    }

    #[DataProvider('mixedTargetingProvider')]
    public function testMixedTargetingLocalEvaluation(string $flagKey, array $opts, $expected, array $localFlags)
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: $localFlags);
        $this->client = new Client(self::FAKE_API_KEY, ["debug" => true], $this->http_client, "test");
        PostHog::init(null, null, $this->client);

        $result = PostHog::getFeatureFlag(
            $flagKey,
            'test-distinct-id',
            $opts['groups'] ?? [],
            $opts['person_properties'] ?? [],
            $opts['group_properties'] ?? []
        );
        $this->assertSame($expected, $result);
        $this->assertSame(
            ['/flags/definitions?send_cohorts&token=random_key'],
            array_column($this->http_client->calls, 'path')
        );
    }

    public static function mixedTargetingProvider(): array
    {
        return [
            'person condition matches when no groups passed' => [
                'mixed-flag',
                ['person_properties' => ['email' => 'test@example.com']],
                true,
                MockedResponses::LOCAL_EVALUATION_MIXED_TARGETING_REQUEST,
            ],
            'group condition matches when group props match' => [
                'mixed-flag',
                [
                    'groups' => ['company' => 'acme'],
                    'group_properties' => ['company' => ['plan' => 'enterprise']],
                    'person_properties' => ['email' => 'nope@example.com'],
                ],
                true,
                MockedResponses::LOCAL_EVALUATION_MIXED_TARGETING_REQUEST,
            ],
            'no match when both person and group fail' => [
                'mixed-flag',
                [
                    'groups' => ['company' => 'acme'],
                    'group_properties' => ['company' => ['plan' => 'free']],
                    'person_properties' => ['email' => 'nope@example.com'],
                ],
                false,
                MockedResponses::LOCAL_EVALUATION_MIXED_TARGETING_REQUEST,
            ],
            'only group condition, no groups passed: returns false without server fallback' => [
                'only-group-flag',
                [],
                false,
                MockedResponses::LOCAL_EVALUATION_ONLY_GROUP_CONDITION_REQUEST,
            ],
        ];
    }

    public function testMixedTargetingRolloutBucketing()
    {
        $definitions = MockedResponses::LOCAL_EVALUATION_GROUP_ROLLOUT_REQUEST;
        $definitions['flags'][0]['filters']['groups'][0]['rollout_percentage'] = 50;
        $this->http_client = new MockedHttpClient(
            host: "app.posthog.com",
            flagEndpointResponse: $definitions
        );
        $this->client = new Client(self::FAKE_API_KEY, ["debug" => true], $this->http_client, "test");
        PostHog::init(null, null, $this->client);

        // SHA-1 rollout fractions: person-a = 0.48159, person-b = 0.52761.
        $this->assertTrue(PostHog::getFeatureFlag(
            'rollout-flag', 'person-b', ['company' => 'person-a'], [], ['company' => []]
        ));
        $this->assertFalse(PostHog::getFeatureFlag(
            'rollout-flag', 'person-a', ['company' => 'person-b'], [], ['company' => []]
        ));
        $this->assertSame(
            ['/flags/definitions?send_cohorts&token=random_key'],
            array_column($this->http_client->calls, 'path')
        );
    }

    public function testFlagComplexDefinition()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_COMPLEX_FLAG_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertTrue(PostHog::getFeatureFlag('complex-flag', 'some-distinct-id', [], ["region" => "USA", "name" => "Aloha"], []));
        $this->assertTrue(PostHog::getFeatureFlag('complex-flag', 'some-distinct-within-roll', [], ["region" => "USA", "email" => "a@b.com"], []));
        $this->assertEquals(PostHog::getFeatureFlag('complex-flag', 'some-distinct-within-rollout', [], ["region" => "USA", "email" => "a@b.com"], []), 'decide-fallback-value');
        $this->assertEquals(PostHog::getFeatureFlag('complex-flag', 'some-distinct-within-rollout', [], ["doesnt_matter" => "1"], []), 'decide-fallback-value');
        $this->assertEquals(PostHog::getFeatureFlag('complex-flag', 'some-distinct-id', [], ["region" => "USA"], []), 'decide-fallback-value');
        $this->assertFalse(PostHog::getFeatureFlag('complex-flag', 'some-distinct-within-rollout', [], ["region" => "USA", "email" => "a@b.com", "name" => "X", "doesnt_matter" => "1"], []));
    }

    public function testFlagFallbackToDecide()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::FALLBACK_TO_FLAGS_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertEquals(PostHog::getFeatureFlag('feature-1', 'some-distinct'), 'decide-fallback-value');
        $this->assertEquals(PostHog::getFeatureFlag('feature-2', 'some-distinct'), 'decide-fallback-value');

        $this->checkOnlyUnsupportedDefinitionWarning('feature-1');
    }

    public function testFlagFallbackToDecideWithFalseFlag()
    {
        $this->http_client = new MockedHttpClient(
            host: "app.posthog.com",
            flagEndpointResponse: MockedResponses::FALLBACK_TO_FLAGS_REQUEST,
            flagsEndpointResponse: ['featureFlags' => ['false-flag' => false]]
        );
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertNull(PostHog::getFeatureFlag('unknown-flag???', 'some-distinct'));
        $this->assertFalse(PostHog::getFeatureFlag('false-flag', 'some-distinct'));
        $this->assertSame(
            ['/flags/definitions?send_cohorts&token=random_key', '/flags/?v=4', '/flags/?v=4'],
            array_column($this->http_client->calls, 'path')
        );

        $this->checkOnlyUnsupportedDefinitionWarning('feature-1');
    }

    public function testFeatureFlagDefaultsComeIntoPlayOnlyWhenDecideErrorsOut()
    {
        $this->http_client = new MockedHttpClient('unused', flagsEndpointResponseCode: 500);
        $this->client = new Client(self::FAKE_API_KEY, [], $this->http_client);
        PostHog::init(null, null, $this->client);
        $this->assertNull(PostHog::getFeatureFlag('simple-flag', 'distinct-id'));
        $this->assertSame(['/flags/?v=4'], array_column($this->http_client->calls, 'path'));
    }


    public function testFlagExperienceContinuityNotEvaluatedLocally()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::EXPERIENCE_CONITNUITY_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertEquals(PostHog::getFeatureFlag('beta-feature', 'distinct-id', [], [], []), 'decide-fallback-value');
    }

    public function testGetAllFlagsWithFallback()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::MULTIPLE_FLAGS_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $flags = PostHog::getAllFlags('distinct-id');

        $this->assertEquals($flags["variant-1"], "variant-1");
        $this->assertEquals($flags["variant-2"], false);
        $this->assertEquals($flags["variant-3"], "variant-3");
    }

    public function testGetAllFlagsWithFallbackEmptyLocalFlags()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: []);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $flags = PostHog::getAllFlags('distinct-id');

        $this->assertEquals($flags["variant-1"], "variant-1");
        $this->assertEquals($flags["variant-3"], "variant-3");
    }

    public function testGetAllFlagsWithNoFallback()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::MULTIPLE_FLAGS_LOCAL_EVALUATE_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $flags = PostHog::getAllFlags('distinct-id');

        $this->assertSame(['variant-1' => true, 'variant-2' => false], $flags);
        $this->assertSame(
            ['/flags/definitions?send_cohorts&token=random_key'],
            array_column($this->http_client->calls, 'path')
        );
    }

    public function testLoadFeatureFlags()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_GROUP_PROPERTIES_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertEquals(count($this->client->featureFlags), 1);
        $this->assertEquals($this->client->featureFlags[0]["key"], "group-flag");

        $this->assertEquals($this->client->groupTypeMapping, [
            "0" => "company",
            "1" => "project"
        ]);
    }

    public function testLoadFeatureFlagsWrongKey()
    {
        // Non-200 responses log and return gracefully (no exception).
        // Flags remain empty.
        $this->http_client = new MockedHttpClient(
            host: "app.posthog.com",
            flagEndpointResponse: ["detail" => "Invalid personal API key."],
            flagEndpointResponseCode: 401
        );
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
                "host" => "localhost:39876",
            ],
            $this->http_client,
            self::FAKE_API_KEY
        );
        PostHog::init(null, null, $this->client);

        $this->assertEmpty($this->client->featureFlags);
    }

    public function testSimpleFlag()
    {
        $this->executeAtFrozenDateTime(new \DateTime('2022-05-01'), function () {

            $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_SIMPLE_REQUEST);
            $this->client = new Client(
                self::FAKE_API_KEY,
                [
                    "debug" => true,
                ],
                $this->http_client,
                "test"
            );
            PostHog::init(null, null, $this->client);

            $this->assertTrue(PostHog::getFeatureFlag('simple-flag', 'some-distinct-id'));

            PostHog::flush();

            $this->assertHttpCallsEqual(
                array(
                    0 => array(
                        "path" => "/flags/definitions?send_cohorts&token=random_key",
                        "payload" => null,
                        "extraHeaders" => array(0 => 'User-Agent: posthog-php/' . PostHog::VERSION, 1 => 'Authorization: Bearer test'),
                        "requestOptions" => array("includeEtag" => true),
                    ),
                    1 => array(
                        "path" => "/batch/",
                        'payload' => '{"batch":[{"properties":{"$feature_flag":"simple-flag","$feature_flag_response":true,"$lib":"posthog-php","$lib_version":"' . PostHog::VERSION . '","$lib_consumer":"LibCurl","$is_server":true,"$groups":[]},"distinct_id":"some-distinct-id","event":"$feature_flag_called","$groups":[],"groups":[],"timestamp":"2022-05-01T00:00:00+00:00"}],"api_key":"random_key"}',
                        "extraHeaders" => array(0 => 'User-Agent: posthog-php/' . PostHog::VERSION),
                        "requestOptions" => array('shouldVerify' => true),
                    ),
                )
            );
        });
    }

    public function testFeatureFlagCalledEventIncludesHasExperimentFromLocalDefinition()
    {
        $localResponse = MockedResponses::LOCAL_EVALUATION_SIMPLE_REQUEST;
        $localResponse['flags'][0]['has_experiment'] = true;

        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: $localResponse);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertTrue(PostHog::getFeatureFlag('simple-flag', 'some-distinct-id'));
        PostHog::flush();

        $payload = json_decode($this->http_client->calls[1]['payload'], true);
        $properties = $payload['batch'][0]['properties'];
        $this->assertSame('simple-flag', $properties['$feature_flag']);
        $this->assertTrue($properties['$feature_flag_has_experiment']);
    }

    public function testMinimalFlagCalledEventFromLocalEvaluationGate()
    {
        $localResponse = MockedResponses::LOCAL_EVALUATION_SIMPLE_REQUEST;
        $localResponse['minimal_flag_called_events'] = true;
        $localResponse['flags'][0]['has_experiment'] = false;

        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: $localResponse);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertTrue(PostHog::getFeatureFlag('simple-flag', 'some-distinct-id'));
        PostHog::flush();

        $payload = json_decode($this->http_client->calls[1]['payload'], true);
        $properties = $payload['batch'][0]['properties'];
        ksort($properties);
        $expected = [
            '$feature_flag' => 'simple-flag',
            '$feature_flag_response' => true,
            '$feature_flag_has_experiment' => false,
            '$groups' => [],
            '$lib' => 'posthog-php',
            '$lib_version' => PostHog::VERSION,
            '$is_server' => true,
        ];
        ksort($expected);
        $this->assertSame($expected, $properties);
    }

    public function testLocalEvaluationGateWithoutHasExperimentKeepsFullEvent()
    {
        $localResponse = MockedResponses::LOCAL_EVALUATION_SIMPLE_REQUEST;
        $localResponse['minimal_flag_called_events'] = true;

        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: $localResponse);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertTrue(PostHog::getFeatureFlag('simple-flag', 'some-distinct-id'));
        PostHog::flush();

        $payload = json_decode($this->http_client->calls[1]['payload'], true);
        $properties = $payload['batch'][0]['properties'];
        // Without an explicit has_experiment=false signal the full shape is kept.
        $this->assertSame('LibCurl', $properties['$lib_consumer']);
    }

    public function testFeatureFlagsDontFallbackToDecideWhenOnlyLocalEvaluationIsTrue()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::FALLBACK_TO_FLAGS_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        foreach (['feature-1', 'feature-2', 'undefined-flag'] as $key) {
            $this->assertNull(PostHog::getFeatureFlag($key, 'some-distinct-id', [], [], [], true, false));
            $this->assertNull(PostHog::isFeatureEnabled($key, 'some-distinct-id', [], [], [], true, false));
        }
        $this->assertSame(
            ['/flags/definitions?send_cohorts&token=random_key'],
            array_column($this->http_client->calls, 'path')
        );
    }

    public function testComputingInactiveFlagLocally()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_WITH_INACTIVE_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $flags = PostHog::getAllFlags('distinct-id');

        $this->assertEquals($flags, [
            "enabled-flag" => true,
            "disabled-flag" => false
        ]);

        $this->assertEquals(
            $this->http_client->calls,
            array(
                0 => array(
                    "path" => "/flags/definitions?send_cohorts&token=random_key",
                    "payload" => null,
                    "extraHeaders" => array(0 => 'User-Agent: posthog-php/' . PostHog::VERSION, 1 => 'Authorization: Bearer test'),
                    "requestOptions" => array("includeEtag" => true),
                ),
                // no decide or capture calls
            )
        );
    }

    public function testFeatureFlagsLocalEvaluationForCohorts()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_WITH_COHORTS_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $feature_flag_match = PostHog::getFeatureFlag(
            "beta-feature",
            "some-distinct-id",
            [],
            ["region" => "UK"]
        );

        $this->assertEquals($feature_flag_match, false);
        $this->assertEquals(
            $this->http_client->calls,
            array(
                0 => array(
                    "path" => "/flags/definitions?send_cohorts&token=random_key",
                    "payload" => null,
                    "extraHeaders" => array(0 => 'User-Agent: posthog-php/' . PostHog::VERSION, 1 => 'Authorization: Bearer test'),
                    "requestOptions" => array("includeEtag" => true),
                ),
            )
        );

        PostHog::flush();
        // reset calls
        $this->http_client->calls = array();

        $feature_flag_match = PostHog::getFeatureFlag(
            "beta-feature",
            "some-distinct-id",
            [],
            ["region" => "USA", "nation" => "UK"]
        );

        $this->assertEquals($feature_flag_match, true);
        $this->assertEquals(
            $this->http_client->calls,
            // no decide calls
            array()
        );

        PostHog::flush();

        // reset calls
        $this->http_client->calls = array();

        $feature_flag_match = PostHog::getFeatureFlag(
            "beta-feature",
            "some-distinct-id",
            [],
            ["region" => "USA", "other" => "thing"]
        );

        $this->assertEquals($feature_flag_match, true);
        $this->assertEquals(
            $this->http_client->calls,
            // no decide calls
            array()
        );
    }

    public function testFeatureFlagsLocalEvaluationForNegatedCohorts()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_FOR_NEGATED_COHORTS_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $feature_flag_match = PostHog::getFeatureFlag(
            "beta-feature",
            "some-distinct-id",
            [],
            ["region" => "UK"]
        );

        $this->assertEquals($feature_flag_match, false);
        $this->assertEquals(
            $this->http_client->calls,
            array(
                0 => array(
                    "path" => "/flags/definitions?send_cohorts&token=random_key",
                    "payload" => null,
                    "extraHeaders" => array(0 => 'User-Agent: posthog-php/' . PostHog::VERSION, 1 => 'Authorization: Bearer test'),
                    "requestOptions" => array("includeEtag" => true),
                ),
            )
        );

        PostHog::flush();
        // reset calls
        $this->http_client->calls = array();

        $feature_flag_match = PostHog::getFeatureFlag(
            "beta-feature",
            "some-distinct-id",
            [],
            ["region" => "USA", "nation" => "UK"]
        );

        // even though 'other' property is not present, the cohort should still match since it's an OR condition
        $this->assertEquals($feature_flag_match, true);
        $this->assertEquals(
            $this->http_client->calls,
            // no decide calls
            array()
        );

        PostHog::flush();
        // reset calls
        $this->http_client->calls = array();

        $feature_flag_match = PostHog::getFeatureFlag(
            "beta-feature",
            "some-distinct-id",
            [],
            ["region" => "USA", "other" => "thing"]
        );
        # since 'other' is negated, we return False. Since 'nation' is not present, we can't tell whether the flag should be true or false, so go to decide
        $this->assertEquals($feature_flag_match, 'decide-fallback-value');
        $this->assertHttpCallsEqual(
            array(
                0 => array(
                    "path" => "/flags/?v=4",
                    'payload' => '{"api_key":"random_key","distinct_id":"some-distinct-id","groups":{},"person_properties":{"region":"USA","other":"thing"},"group_properties":{},"geoip_disable":false,"flag_keys_to_evaluate":["beta-feature"]}',
                    "extraHeaders" => array(0 => 'User-Agent: posthog-php/' . PostHog::VERSION),
                    "requestOptions" => array("timeout" => 3000, "shouldRetry" => false),
                ),
            )
        );

        PostHog::flush();
        // reset calls
        $this->http_client->calls = array();

        $feature_flag_match = PostHog::getFeatureFlag(
            "beta-feature",
            "some-distinct-id",
            [],
            ["region" => "USA", "other" => "thing2"]
        );

        $this->assertEquals($feature_flag_match, true);
        $this->assertEquals(
            $this->http_client->calls,
            // no decide calls
            array()
        );
    }

    public function testComputingFlagWithoutRolloutLocally()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_WITH_NO_ROLLOUT_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $flags = PostHog::getAllFlags('distinct-id');

        $this->assertEquals($flags, [
            "enabled-flag" => true,
        ]);
    }

    public function testFlagWithVariantOverrides()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_VARIANT_OVERRIDES_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertSame("second-variant", PostHog::getFeatureFlag('beta-feature', 'test_id', [], ["email" => "test@posthog.com"]));
        $this->assertSame("first-variant", PostHog::getFeatureFlag('beta-feature', 'example_id'));
    }

    public function testFlagWithClashingVariantOverrides()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_CLASHING_VARIANT_OVERRIDES_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertSame("second-variant", PostHog::getFeatureFlag('beta-feature', 'test_id', [], ["email" => "test@posthog.com"]));
        $this->assertSame("second-variant", PostHog::getFeatureFlag('beta-feature', 'example_id', [], ["email" => "test@posthog.com"]));
        $this->assertSame("first-variant", PostHog::getFeatureFlag('beta-feature', 'example_id'));
    }

    public function testFlagWithInvalidVariantOverrides()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_INVALID_VARIANT_OVERRIDES_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $this->assertSame("third-variant", PostHog::getFeatureFlag('beta-feature', 'test_id', [], ["email" => "test@posthog.com"]));
        $this->assertSame("second-variant", PostHog::getFeatureFlag('beta-feature', 'example_id'));
    }

    public function testConditionsEvaluatedInOrder()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_CONDITIONS_ORDER_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        // VIP users now match the first condition (100% rollout) instead of their specific variant override
        // because conditions are evaluated in order
        $result = PostHog::getFeatureFlag('test-flag', 'vip_user', [], ["email" => "user@vip.com"]);
        $this->assertTrue(in_array($result, ['control', 'test'], true)); // Should get one of the regular variants, not vip-variant
    }

    public function testEventCalled()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_SIMPLE_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );

        $this->client->distinctIdsFeatureFlagsReported = new SizeLimitedHash(1);
        PostHog::init(null, null, $this->client);

        PostHog::getFeatureFlag('simple-flag', 'some-distinct-id');
        $this->assertEquals($this->client->distinctIdsFeatureFlagsReported->count(), 1);

        PostHog::getFeatureFlag('simple-flag', 'some-distinct-id2');
        $this->assertEquals($this->client->distinctIdsFeatureFlagsReported->count(), 1);
    }

    public function testFlagConsistency()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::SIMPLE_PARTIAL_REQUEST);
        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $result = [
            false,
            true,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            true,
            true,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            false,
            true,
            true,
            false,
            true,
            true,
            false,
            true,
            true,
            true,
            true,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            true,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            true,
            true,
            true,
            false,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            true,
            true,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            true,
            true,
            true,
            false,
            true,
            true,
            true,
            false,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            true,
            true,
            false,
            true,
            true,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            false,
            false,
            true,
            true,
            false,
            true,
            true,
            true,
            false,
            false,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            false,
            false,
            false,
            true,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            true,
            true,
            true,
            false,
            true,
            false,
            false,
            true,
            true,
            false,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            false,
            true,
            true,
            true,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            false,
            true,
            false,
            false,
            true,
            false,
            false,
            true,
            false,
            true,
            true,
        ];
        foreach (range(0, 999) as $number) {
            $testResult = PostHog::getFeatureFlag('simple-flag', sprintf('distinct_id_%s', $number));
            $this->assertSame($result[$number], $testResult);
        }
    }

    public function testMultivariateFlagConsistency()
    {
        $this->http_client = new MockedHttpClient(host: "app.posthog.com", flagEndpointResponse: MockedResponses::MULTIVARIATE_REQUEST);

        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );
        PostHog::init(null, null, $this->client);

        $result = [
            "second-variant",
            "second-variant",
            "first-variant",
            false,
            false,
            "second-variant",
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            "third-variant",
            false,
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            false,
            "fourth-variant",
            "first-variant",
            false,
            "third-variant",
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "third-variant",
            false,
            "third-variant",
            "second-variant",
            "first-variant",
            false,
            "third-variant",
            false,
            false,
            "first-variant",
            "second-variant",
            false,
            "first-variant",
            "first-variant",
            "second-variant",
            false,
            "first-variant",
            false,
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            "second-variant",
            "second-variant",
            "third-variant",
            "second-variant",
            "first-variant",
            false,
            "first-variant",
            "second-variant",
            "fourth-variant",
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            "second-variant",
            false,
            "third-variant",
            false,
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            "fifth-variant",
            false,
            "second-variant",
            "first-variant",
            "second-variant",
            false,
            "third-variant",
            "third-variant",
            false,
            false,
            false,
            false,
            "third-variant",
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            "third-variant",
            "third-variant",
            false,
            "third-variant",
            "second-variant",
            "third-variant",
            false,
            false,
            "second-variant",
            "first-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "second-variant",
            false,
            "second-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            "second-variant",
            "second-variant",
            false,
            "first-variant",
            false,
            false,
            false,
            "third-variant",
            "first-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            "fifth-variant",
            "second-variant",
            false,
            "second-variant",
            false,
            "first-variant",
            "third-variant",
            "first-variant",
            "fifth-variant",
            "third-variant",
            false,
            false,
            "fourth-variant",
            false,
            false,
            false,
            false,
            "third-variant",
            false,
            false,
            "third-variant",
            false,
            "first-variant",
            "second-variant",
            "second-variant",
            "second-variant",
            false,
            "first-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            "second-variant",
            false,
            false,
            false,
            "second-variant",
            false,
            false,
            "first-variant",
            false,
            "first-variant",
            false,
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "third-variant",
            "first-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            "second-variant",
            "third-variant",
            "third-variant",
            false,
            "second-variant",
            "first-variant",
            false,
            "second-variant",
            "first-variant",
            false,
            "first-variant",
            false,
            false,
            "first-variant",
            "fifth-variant",
            "first-variant",
            false,
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "second-variant",
            false,
            "second-variant",
            "third-variant",
            "third-variant",
            false,
            "first-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            false,
            "third-variant",
            "first-variant",
            false,
            "third-variant",
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            "second-variant",
            "second-variant",
            "first-variant",
            false,
            false,
            false,
            "second-variant",
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            "third-variant",
            false,
            "first-variant",
            false,
            "third-variant",
            false,
            "third-variant",
            "second-variant",
            "first-variant",
            false,
            false,
            "first-variant",
            "third-variant",
            "first-variant",
            "second-variant",
            "fifth-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            "third-variant",
            false,
            "second-variant",
            "first-variant",
            false,
            false,
            false,
            false,
            "third-variant",
            false,
            false,
            "third-variant",
            false,
            false,
            "first-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            "fourth-variant",
            "fourth-variant",
            "third-variant",
            "second-variant",
            "first-variant",
            "third-variant",
            "fifth-variant",
            false,
            "first-variant",
            "fifth-variant",
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            "second-variant",
            "fifth-variant",
            "second-variant",
            "first-variant",
            "first-variant",
            "second-variant",
            false,
            false,
            "third-variant",
            false,
            "second-variant",
            "fifth-variant",
            false,
            "third-variant",
            "first-variant",
            false,
            false,
            "fourth-variant",
            false,
            false,
            "second-variant",
            false,
            false,
            "first-variant",
            "fourth-variant",
            "first-variant",
            "second-variant",
            false,
            false,
            false,
            "first-variant",
            "third-variant",
            "third-variant",
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            false,
            "first-variant",
            "third-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            "second-variant",
            "second-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            "fifth-variant",
            "first-variant",
            false,
            false,
            false,
            "second-variant",
            "third-variant",
            "first-variant",
            "fourth-variant",
            "first-variant",
            "third-variant",
            false,
            "first-variant",
            "first-variant",
            false,
            "third-variant",
            "first-variant",
            "first-variant",
            "third-variant",
            false,
            "fourth-variant",
            "fifth-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            "first-variant",
            "second-variant",
            false,
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            false,
            "first-variant",
            false,
            "first-variant",
            false,
            false,
            false,
            "third-variant",
            "third-variant",
            "first-variant",
            false,
            false,
            "second-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            "second-variant",
            "first-variant",
            false,
            "first-variant",
            "third-variant",
            false,
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            "third-variant",
            "third-variant",
            false,
            false,
            false,
            false,
            "third-variant",
            "fourth-variant",
            "fourth-variant",
            "first-variant",
            "second-variant",
            false,
            "first-variant",
            false,
            "second-variant",
            "first-variant",
            "third-variant",
            false,
            "third-variant",
            false,
            "first-variant",
            "first-variant",
            "third-variant",
            false,
            false,
            false,
            "fourth-variant",
            "second-variant",
            "first-variant",
            false,
            false,
            "first-variant",
            "fourth-variant",
            false,
            "first-variant",
            "third-variant",
            "first-variant",
            false,
            false,
            "third-variant",
            false,
            "first-variant",
            false,
            "first-variant",
            "first-variant",
            "third-variant",
            "second-variant",
            "fourth-variant",
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            "second-variant",
            "first-variant",
            "second-variant",
            false,
            "first-variant",
            false,
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            "first-variant",
            "second-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            "third-variant",
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            "fifth-variant",
            "fourth-variant",
            "first-variant",
            "second-variant",
            false,
            "fourth-variant",
            false,
            false,
            false,
            "fourth-variant",
            false,
            false,
            "third-variant",
            false,
            false,
            false,
            "first-variant",
            "third-variant",
            "third-variant",
            "second-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            "second-variant",
            false,
            false,
            "first-variant",
            false,
            "second-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "third-variant",
            "second-variant",
            false,
            false,
            "fifth-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            "second-variant",
            "third-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            false,
            "third-variant",
            "first-variant",
            false,
            false,
            false,
            false,
            "fourth-variant",
            "first-variant",
            false,
            false,
            false,
            "third-variant",
            false,
            false,
            "second-variant",
            "first-variant",
            false,
            false,
            "second-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            "first-variant",
            false,
            false,
            "second-variant",
            "third-variant",
            "second-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            "first-variant",
            false,
            "second-variant",
            false,
            false,
            false,
            false,
            "first-variant",
            false,
            "third-variant",
            false,
            "first-variant",
            false,
            false,
            "second-variant",
            "third-variant",
            "second-variant",
            "fourth-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            false,
            "second-variant",
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            false,
            "second-variant",
            false,
            false,
            false,
            false,
            "second-variant",
            false,
            "first-variant",
            false,
            "third-variant",
            false,
            false,
            "first-variant",
            "third-variant",
            false,
            "third-variant",
            false,
            false,
            "second-variant",
            false,
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            "second-variant",
            false,
            false,
            "first-variant",
            "third-variant",
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            "second-variant",
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "fifth-variant",
            false,
            false,
            false,
            "first-variant",
            false,
            "third-variant",
            false,
            false,
            "second-variant",
            false,
            false,
            false,
            false,
            false,
            "fourth-variant",
            "second-variant",
            "first-variant",
            "second-variant",
            false,
            "second-variant",
            false,
            "second-variant",
            false,
            "first-variant",
            false,
            "first-variant",
            "first-variant",
            false,
            "second-variant",
            false,
            "first-variant",
            false,
            "fifth-variant",
            false,
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            false,
            "first-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            false,
            "fifth-variant",
            false,
            false,
            "third-variant",
            false,
            "third-variant",
            "first-variant",
            "first-variant",
            "third-variant",
            "third-variant",
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            "second-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            "fifth-variant",
            "first-variant",
            false,
            false,
            "fourth-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            "fourth-variant",
            "first-variant",
            false,
            "second-variant",
            "third-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            "third-variant",
            "third-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            "second-variant",
            false,
            false,
            "second-variant",
            false,
            "third-variant",
            "first-variant",
            "second-variant",
            "fifth-variant",
            "first-variant",
            "first-variant",
            false,
            "first-variant",
            "fifth-variant",
            false,
            false,
            false,
            "third-variant",
            "first-variant",
            "first-variant",
            "second-variant",
            "fourth-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            false,
            false,
            false,
            "second-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            "third-variant",
            false,
            "first-variant",
            false,
            "third-variant",
            "third-variant",
            "first-variant",
            "first-variant",
            false,
            "second-variant",
            false,
            "second-variant",
            "first-variant",
            false,
            false,
            false,
            "second-variant",
            false,
            "third-variant",
            false,
            "first-variant",
            "fifth-variant",
            "first-variant",
            "first-variant",
            false,
            false,
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            "fourth-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "fifth-variant",
            false,
            false,
            false,
            "second-variant",
            false,
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            false,
            "first-variant",
            "first-variant",
            "second-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            "third-variant",
            "first-variant",
            false,
            "second-variant",
            false,
            false,
            "third-variant",
            "second-variant",
            "third-variant",
            false,
            "first-variant",
            "third-variant",
            "second-variant",
            "first-variant",
            "third-variant",
            false,
            false,
            "first-variant",
            "first-variant",
            false,
            false,
            false,
            "first-variant",
            "third-variant",
            "second-variant",
            "first-variant",
            "first-variant",
            "first-variant",
            false,
            "third-variant",
            "second-variant",
            "third-variant",
            false,
            false,
            "third-variant",
            "first-variant",
            false,
            "first-variant",
        ];
        foreach (range(0, 999) as $number) {
            $testResult = PostHog::getFeatureFlag('multivariate-flag', sprintf('distinct_id_%s', $number));
            $this->assertSame($result[$number], $testResult);
        }
    }

    public function testFeatureFlagsWithFlagDependencies(): void
    {
        // Test flag dependency evaluation without required context throws exception
        $propertyGroup = [
            "type" => "AND",
            "values" => [
                ["type" => "flag", "key" => "parent-flag", "value" => true],
                ["key" => "email", "value" => "test@example.com", "operator" => "exact"]
            ]
        ];
        
        $properties = ["email" => "test@example.com"];
        
        // Should throw InconclusiveMatchException because flag dependencies cannot be evaluated without flags_by_key
        $threwException = false;
        try {
            FeatureFlag::matchPropertyGroup($propertyGroup, $properties, []);
        } catch (InconclusiveMatchException $e) {
            $this->assertSame(UnresolvedFlagReason::UNSUPPORTED_DEFINITION, $e->getReason());
            $threwException = true;
        }
        $this->assertTrue($threwException, "Expected InconclusiveMatchException was not thrown");
        
        // Test flag dependency via matchFeatureFlagProperties
        $flag = [
            "key" => "test-flag",
            "filters" => [
                "groups" => [
                    [
                        "properties" => [
                            ["type" => "flag", "key" => "dependency-flag", "value" => true],
                            ["key" => "name", "value" => "test", "operator" => "exact"]
                        ],
                        "rollout_percentage" => 100
                    ]
                ]
            ]
        ];
        
        $properties = ["name" => "test"];
        
        // Should also throw InconclusiveMatchException because flag dependencies need context
        $threwException = false;
        try {
            FeatureFlag::matchFeatureFlagProperties($flag, "test-user", $properties);
        } catch (InconclusiveMatchException $e) {
            $this->assertSame(UnresolvedFlagReason::UNSUPPORTED_DEFINITION, $e->getReason());
            $threwException = true;
        }
        $this->assertTrue($threwException, "Expected InconclusiveMatchException was not thrown");
    }

    public function testFallsBackToAPIWhenFlagHasStaticCohort()
    {
        $this->http_client = new MockedHttpClient(
            host: "app.posthog.com",
            flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_WITH_STATIC_COHORT,
            flagsEndpointResponse: MockedResponses::FLAGS_WITH_STATIC_COHORT_RESPONSE
        );

        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );

        $result = $this->client->getFeatureFlag(
            'multi-condition-flag',
            'test-user',
            [],
            ['$geoip_country_code' => 'DE']
        );

        // Should return 'set-1' from API, not 'set-8' from local evaluation
        $this->assertEquals('set-1', $result);

        $this->checkOnlyUnsupportedDefinitionWarning('multi-condition-flag');
    }

    public function testFallsBackToAPIInGetAllFlagsWhenFlagHasStaticCohort()
    {
        $this->http_client = new MockedHttpClient(
            host: "app.posthog.com",
            flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_WITH_STATIC_COHORT,
            flagsEndpointResponse: MockedResponses::FLAGS_WITH_STATIC_COHORT_RESPONSE
        );

        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );

        $result = $this->client->getAllFlags(
            'test-user',
            [],
            ['$geoip_country_code' => 'DE']
        );

        // Should return flags from API
        $this->assertEquals([
            'multi-condition-flag' => 'set-1'
        ], $result);

        $this->checkOnlyUnsupportedDefinitionWarning('multi-condition-flag');
    }

    public function testFallsBackToAPIInGetFeatureFlagPayloadWhenFlagHasStaticCohort()
    {
        $this->http_client = new MockedHttpClient(
            host: "app.posthog.com",
            flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_WITH_STATIC_COHORT_FOR_PAYLOAD,
            flagsEndpointResponse: MockedResponses::FLAGS_WITH_STATIC_COHORT_PAYLOAD_RESPONSE
        );

        $this->client = new Client(
            self::FAKE_API_KEY,
            [
                "debug" => true,
            ],
            $this->http_client,
            "test"
        );

        $result = $this->client->getFeatureFlagPayload(
            'flag-with-payload',
            'test-user'
        );

        // Should return payload from API, not local evaluation
        $this->assertEquals([
            'message' => 'from-api'
        ], $result);

        $this->checkOnlyUnsupportedDefinitionWarning('flag-with-payload');
    }

    // ==================== Semver Operator Tests ====================

    public function testParseSemverBasic(): void
    {
        // Basic parsing
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3"));
        self::assertEquals([0, 0, 0], FeatureFlag::parseSemver("0.0.0"));
        self::assertEquals([10, 20, 30], FeatureFlag::parseSemver("10.20.30"));
    }

    public function testParseSemverVPrefix(): void
    {
        // v prefix handling
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("v1.2.3"));
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("V1.2.3"));
    }

    public function testParseSemverWhitespace(): void
    {
        // Whitespace handling
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("  1.2.3  "));
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver(" v1.2.3 "));
    }

    public function testParseSemverPreRelease(): void
    {
        // Pre-release suffixes are stripped
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3-alpha"));
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3-alpha.1"));
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3-beta.2"));
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3-rc.1"));
    }

    public function testParseSemverBuildMetadata(): void
    {
        // Build metadata is stripped
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3+build"));
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3+build.123"));
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3-alpha+build"));
    }

    public function testParseSemverPartialVersions(): void
    {
        // Partial versions default missing parts to 0
        self::assertEquals([1, 2, 0], FeatureFlag::parseSemver("1.2"));
        self::assertEquals([1, 0, 0], FeatureFlag::parseSemver("1"));
    }

    public function testParseSemverExtraParts(): void
    {
        // Extra parts beyond 3 are ignored
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3.4"));
        self::assertEquals([1, 2, 3], FeatureFlag::parseSemver("1.2.3.4.5"));
    }

    public function testParseSemverRejectsLeadingZeros(): void
    {
        // Semver 2.0.0 §2: numeric identifiers MUST NOT include leading zeros.
        foreach (["01.2.3", "1.02.3", "1.2.03", "01.02.03", "1.07.3", "001.2.3", "00.00.01"] as $bad) {
            try {
                FeatureFlag::parseSemver($bad);
                self::fail("Expected InconclusiveMatchException for value: {$bad}");
            } catch (InconclusiveMatchException $e) {
                // expected
            }
        }

        // Literal "0" components remain valid.
        self::assertEquals([0, 1, 0], FeatureFlag::parseSemver("0.1.0"));
        self::assertEquals([1, 0, 0], FeatureFlag::parseSemver("1.0.0"));
        self::assertEquals([0, 0, 0], FeatureFlag::parseSemver("0.0.0"));
    }

    public function testParseSemverInvalidEmpty(): void
    {
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::parseSemver("");
    }

    public function testParseSemverInvalidNull(): void
    {
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::parseSemver(null);
    }

    public function testParseSemverInvalidLeadingDot(): void
    {
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::parseSemver(".1.2.3");
    }

    public function testParseSemverInvalidNonNumeric(): void
    {
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::parseSemver("abc.def.ghi");
    }

    public function testParseSemverInvalidMixedNonNumeric(): void
    {
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::parseSemver("1.2.abc");
    }

    public function testParseSemverInvalidOnlyV(): void
    {
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::parseSemver("v");
    }

    public function testMatchPropertySemverEq(): void
    {
        // Basic equality
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.4"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.2"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.3.3"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.2.3"]));

        // With v prefix
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "v1.2.3"]));

        // With pre-release (stripped, so equals base version)
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3-alpha"]));

        // Partial version comparison
        $prop2 = ["key" => "version", "value" => "1.2", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop2, ["version" => "1.2.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop2, ["version" => "1.2.1"]));
    }

    public function testMatchPropertySemverNeq(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_neq"];
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.4"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.2"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
    }

    public function testMatchPropertySemverGt(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_gt"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.4"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.3.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.2"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.1.9"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.9.9"]));
    }

    public function testMatchPropertySemverGte(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_gte"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.4"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.3.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.2"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.1.9"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.9.9"]));
    }

    public function testMatchPropertySemverLt(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_lt"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.2"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.1.9"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "0.9.9"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.4"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
    }

    public function testMatchPropertySemverLte(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_lte"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.2"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.1.9"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "0.9.9"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.4"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
    }

    public function testMatchPropertySemverTilde(): void
    {
        // ~1.2.3 means >=1.2.3 <1.3.0
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_tilde"];

        // Within range
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.4"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.99"]));

        // Below range
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.2"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.1.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.9.9"]));

        // Above range (>=1.3.0)
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.3.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.3.1"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
    }

    public function testMatchPropertySemverTildeEdgeCases(): void
    {
        // ~0.0.3 means >=0.0.3 <0.1.0
        $prop1 = ["key" => "version", "value" => "0.0.3", "operator" => "semver_tilde"];
        self::assertTrue(FeatureFlag::matchProperty($prop1, ["version" => "0.0.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop1, ["version" => "0.0.99"]));
        self::assertFalse(FeatureFlag::matchProperty($prop1, ["version" => "0.0.2"]));
        self::assertFalse(FeatureFlag::matchProperty($prop1, ["version" => "0.1.0"]));

        // ~1.0.0 means >=1.0.0 <1.1.0
        $prop2 = ["key" => "version", "value" => "1.0.0", "operator" => "semver_tilde"];
        self::assertTrue(FeatureFlag::matchProperty($prop2, ["version" => "1.0.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop2, ["version" => "1.0.99"]));
        self::assertFalse(FeatureFlag::matchProperty($prop2, ["version" => "1.1.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop2, ["version" => "0.9.9"]));
    }

    public function testMatchPropertySemverCaret(): void
    {
        // ^1.2.3 means >=1.2.3 <2.0.0 (major > 0)
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_caret"];

        // Within range
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.4"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.3.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.99.99"]));

        // Below range
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.2"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.1.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.9.9"]));

        // Above range (>=2.0.0)
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.1"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "3.0.0"]));
    }

    public function testMatchPropertySemverCaretMajorZeroMinorNonZero(): void
    {
        // ^0.2.3 means >=0.2.3 <0.3.0 (major == 0, minor > 0)
        $prop = ["key" => "version", "value" => "0.2.3", "operator" => "semver_caret"];

        // Within range
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "0.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "0.2.4"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "0.2.99"]));

        // Below range
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.2.2"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.1.0"]));

        // Above range (>=0.3.0)
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.3.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.0.0"]));
    }

    public function testMatchPropertySemverCaretMajorZeroMinorZero(): void
    {
        // ^0.0.3 means >=0.0.3 <0.0.4 (major == 0, minor == 0)
        $prop = ["key" => "version", "value" => "0.0.3", "operator" => "semver_caret"];

        // Within range (only 0.0.3)
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "0.0.3"]));

        // Below range
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.0.2"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.0.1"]));

        // Above range (>=0.0.4)
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.0.4"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.1.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.0.0"]));
    }

    public function testMatchPropertySemverWildcardMinor(): void
    {
        // 1.2.* means >=1.2.0 <1.3.0
        $prop = ["key" => "version", "value" => "1.2.*", "operator" => "semver_wildcard"];

        // Within range
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.1"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.99"]));

        // Below range
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.1.9"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.1.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.9.9"]));

        // Above range (>=1.3.0)
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.3.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.3.1"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
    }

    public function testMatchPropertySemverWildcardMajor(): void
    {
        // 1.* means >=1.0.0 <2.0.0
        $prop = ["key" => "version", "value" => "1.*", "operator" => "semver_wildcard"];

        // Within range
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.0.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.99.99"]));

        // Below range
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.9.9"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.0.1"]));

        // Above range (>=2.0.0)
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.1"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "3.0.0"]));
    }

    public function testMatchPropertySemverWildcardXFormat(): void
    {
        // Test x and X wildcards
        $prop1 = ["key" => "version", "value" => "1.2.x", "operator" => "semver_wildcard"];
        self::assertTrue(FeatureFlag::matchProperty($prop1, ["version" => "1.2.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop1, ["version" => "1.2.99"]));
        self::assertFalse(FeatureFlag::matchProperty($prop1, ["version" => "1.3.0"]));

        $prop2 = ["key" => "version", "value" => "1.X", "operator" => "semver_wildcard"];
        self::assertTrue(FeatureFlag::matchProperty($prop2, ["version" => "1.0.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop2, ["version" => "1.99.99"]));
        self::assertFalse(FeatureFlag::matchProperty($prop2, ["version" => "2.0.0"]));
    }

    public function testMatchPropertySemverWithVPrefix(): void
    {
        $prop = ["key" => "version", "value" => "v1.2.3", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "v1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "V1.2.3"]));
    }

    public function testMatchPropertySemverWithWhitespace(): void
    {
        $prop = ["key" => "version", "value" => "  1.2.3  ", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "  1.2.3  "]));
    }

    public function testMatchPropertySemverPreReleaseSuffixesStripped(): void
    {
        // Pre-release suffixes are stripped before comparison
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3-alpha"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3-beta.1"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3-rc.2"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3+build.456"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3-alpha+build"]));
    }

    public function testMatchPropertySemverRejectsLeadingZeros(): void
    {
        // Semver 2.0.0 §2: numeric identifiers MUST NOT include leading zeros.
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_eq"];

        foreach (["01.2.3", "1.02.3", "1.2.03", "01.02.03", "1.07.3", "001.2.3"] as $bad) {
            try {
                FeatureFlag::matchProperty($prop, ["version" => $bad]);
                self::fail("Expected InconclusiveMatchException for override value: {$bad}");
            } catch (InconclusiveMatchException $e) {
                // expected
            }
        }

        // Literal "0" components still match.
        $propZeroMinor = ["key" => "version", "value" => "0.1.0", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($propZeroMinor, ["version" => "0.1.0"]));

        $propZeroPatch = ["key" => "version", "value" => "1.0.0", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($propZeroPatch, ["version" => "1.0.0"]));

        // Flag values with leading zeros are also rejected across range operators.
        $propGt = ["key" => "version", "value" => "01.2.3", "operator" => "semver_gt"];
        try {
            FeatureFlag::matchProperty($propGt, ["version" => "2.0.0"]);
            self::fail("Expected InconclusiveMatchException for semver_gt flag value");
        } catch (InconclusiveMatchException $e) {
            // expected
        }

        $propCaret = ["key" => "version", "value" => "1.07.0", "operator" => "semver_caret"];
        try {
            FeatureFlag::matchProperty($propCaret, ["version" => "1.2.0"]);
            self::fail("Expected InconclusiveMatchException for semver_caret flag value");
        } catch (InconclusiveMatchException $e) {
            // expected
        }

        $propTilde = ["key" => "version", "value" => "1.07.0", "operator" => "semver_tilde"];
        try {
            FeatureFlag::matchProperty($propTilde, ["version" => "1.2.0"]);
            self::fail("Expected InconclusiveMatchException for semver_tilde flag value");
        } catch (InconclusiveMatchException $e) {
            // expected
        }

        $propWild = ["key" => "version", "value" => "01.*", "operator" => "semver_wildcard"];
        try {
            FeatureFlag::matchProperty($propWild, ["version" => "1.2.0"]);
            self::fail("Expected InconclusiveMatchException for semver_wildcard flag value");
        } catch (InconclusiveMatchException $e) {
            // expected
        }
    }

    public function testMatchPropertySemverPartialVersions(): void
    {
        // Partial versions default missing parts to 0
        $prop = ["key" => "version", "value" => "1.2", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "1.2.1"]));

        $prop2 = ["key" => "version", "value" => "1", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop2, ["version" => "1.0.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop2, ["version" => "1.0.1"]));
    }

    public function testMatchPropertySemverFourPartVersions(): void
    {
        // Extra parts beyond 3 are ignored
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3.4"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.2.3.4.5"]));

        $prop2 = ["key" => "version", "value" => "1.2.3.4", "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop2, ["version" => "1.2.3"]));
    }

    public function testMatchPropertySemverInvalidOverrideValue(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_eq"];
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, ["version" => "not-a-version"]);
    }

    public function testMatchPropertySemverInvalidFlagValue(): void
    {
        $prop = ["key" => "version", "value" => "not-a-version", "operator" => "semver_eq"];
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]);
    }

    public function testMatchPropertySemverMissingKey(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_eq"];
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, ["other_key" => "1.2.3"]);
    }

    public function testMatchPropertySemverNullOverrideValue(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_eq"];
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, ["version" => null]);
    }

    public function testMatchPropertySemverEmptyOverrideValue(): void
    {
        $prop = ["key" => "version", "value" => "1.2.3", "operator" => "semver_eq"];
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, ["version" => ""]);
    }

    public function testMatchPropertySemverComparisonOrder(): void
    {
        // Verify correct ordering of versions
        $prop_gt = ["key" => "version", "value" => "1.0.0", "operator" => "semver_gt"];

        // Major version comparison
        self::assertTrue(FeatureFlag::matchProperty($prop_gt, ["version" => "2.0.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop_gt, ["version" => "10.0.0"]));

        // Minor version comparison
        self::assertTrue(FeatureFlag::matchProperty($prop_gt, ["version" => "1.1.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop_gt, ["version" => "1.10.0"]));

        // Patch version comparison
        self::assertTrue(FeatureFlag::matchProperty($prop_gt, ["version" => "1.0.1"]));
        self::assertTrue(FeatureFlag::matchProperty($prop_gt, ["version" => "1.0.10"]));

        foreach ([['2.0.0', '10.0.0'], ['1.2.0', '1.10.0'], ['1.0.2', '1.0.10']] as [$lower, $higher]) {
            $prop = ['key' => 'version', 'value' => $lower, 'operator' => 'semver_gt'];
            self::assertTrue(FeatureFlag::matchProperty($prop, ['version' => $higher]));
            $prop['value'] = $higher;
            self::assertFalse(FeatureFlag::matchProperty($prop, ['version' => $lower]));
        }
    }

    public function testMatchPropertySemverZeroVersions(): void
    {
        // Test 0.0.0 edge cases
        $prop = ["key" => "version", "value" => "0.0.0", "operator" => "semver_gt"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "0.0.1"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "0.1.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.0.0"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "0.0.0"]));
    }

    public function testMatchPropertySemverRangeEdgeCases(): void
    {
        // Test exact boundary conditions for tilde
        $prop_tilde = ["key" => "version", "value" => "1.2.3", "operator" => "semver_tilde"];
        // Lower bound is inclusive
        self::assertTrue(FeatureFlag::matchProperty($prop_tilde, ["version" => "1.2.3"]));
        // Just below lower bound
        self::assertFalse(FeatureFlag::matchProperty($prop_tilde, ["version" => "1.2.2"]));
        // Just above lower bound
        self::assertTrue(FeatureFlag::matchProperty($prop_tilde, ["version" => "1.2.4"]));
        // Upper bound is exclusive
        self::assertFalse(FeatureFlag::matchProperty($prop_tilde, ["version" => "1.3.0"]));
        // Just below upper bound
        self::assertTrue(FeatureFlag::matchProperty($prop_tilde, ["version" => "1.2.999"]));
    }

    public function testMatchPropertySemverWildcardInvalidPattern(): void
    {
        $prop = ["key" => "version", "value" => "*", "operator" => "semver_wildcard"];
        self::expectException(InconclusiveMatchException::class);
        FeatureFlag::matchProperty($prop, ["version" => "1.2.3"]);
    }

    public function testMatchPropertySemverWildcardWithVPrefix(): void
    {
        $prop = ["key" => "version", "value" => "v1.*", "operator" => "semver_wildcard"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.0.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.99.99"]));
        self::assertFalse(FeatureFlag::matchProperty($prop, ["version" => "2.0.0"]));
    }

    public function testMatchPropertySemverNumericValues(): void
    {
        // Test that numeric values are converted to strings properly
        $prop = ["key" => "version", "value" => 1, "operator" => "semver_eq"];
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => "1.0.0"]));
        self::assertTrue(FeatureFlag::matchProperty($prop, ["version" => 1]));
    }

    // A flag whose first condition group matches on properties but excludes the user via
    // rollout 0, and a later group that would match (properties + rollout 100). Without
    // early_exit, evaluation falls through to the second group and returns true.
    private static function earlyExitFlag($earlyExit): array
    {
        $filters = [
            "groups" => [
                [
                    "properties" => [["key" => "name", "value" => "test", "operator" => "exact"]],
                    "rollout_percentage" => 0,
                ],
                [
                    "properties" => [["key" => "name", "value" => "test", "operator" => "exact"]],
                    "rollout_percentage" => 100,
                ],
            ],
        ];
        if (!is_null($earlyExit)) {
            $filters["early_exit"] = $earlyExit;
        }
        return ["key" => "early-exit-flag", "filters" => $filters];
    }

    #[DataProvider('earlyExitRolloutExclusionProvider')]
    public function testEarlyExitRolloutExclusion($earlyExit, bool $expected): void
    {
        $flag = self::earlyExitFlag($earlyExit);
        self::assertSame($expected, FeatureFlag::matchFeatureFlagProperties($flag, "test-user", ["name" => "test"]));
        $this->checkEmptyErrorLogs();
    }

    public static function earlyExitRolloutExclusionProvider(): array
    {
        return [
            'enabled short-circuits to false' => [true, false],
            'unset falls through to matching group' => [null, true],
            'explicitly false falls through' => [false, true],
        ];
    }

    public function testEarlyExitOnRolloutOnlyGroupWithNoPropertyFilters(): void
    {
        // Exercises the path where the properties block is skipped entirely and evaluation
        // falls straight to the rollout check, returning OutOfRolloutBound.
        $flag = [
            "key" => "early-exit-flag",
            "filters" => [
                "early_exit" => true,
                "groups" => [
                    ["rollout_percentage" => 0],
                    ["rollout_percentage" => 100],
                ],
            ],
        ];
        self::assertFalse(FeatureFlag::matchFeatureFlagProperties($flag, "test-user", []));
        $this->checkEmptyErrorLogs();
    }

    public function testEarlyExitDoesNotTriggerOnPropertyMismatch(): void
    {
        // First group: property filter fails (NO_MATCH, not a rollout exclusion), so even with
        // early_exit enabled evaluation must fall through to the second matching group.
        $flag = [
            "key" => "early-exit-flag",
            "filters" => [
                "early_exit" => true,
                "groups" => [
                    [
                        "properties" => [["key" => "name", "value" => "other", "operator" => "exact"]],
                        "rollout_percentage" => 0,
                    ],
                    [
                        "properties" => [["key" => "name", "value" => "test", "operator" => "exact"]],
                        "rollout_percentage" => 100,
                    ],
                ],
            ],
        ];
        self::assertTrue(FeatureFlag::matchFeatureFlagProperties($flag, "test-user", ["name" => "test"]));
        $this->checkEmptyErrorLogs();
    }

    public function testEarlyExitInconclusiveThenMatchingConditionReturnsTrue(): void
    {
        // An inconclusive condition must not poison later groups: a subsequent conclusive
        // match still decides the flag locally, even with early_exit enabled.
        $flag = [
            "key" => "early-exit-flag",
            "filters" => [
                "early_exit" => true,
                "groups" => [
                    // Group 1: requires "missing_prop" which is absent → InconclusiveMatchException.
                    [
                        "properties" => [["key" => "missing_prop", "value" => "x", "operator" => "exact"]],
                        "rollout_percentage" => 100,
                    ],
                    // Group 2: conclusive match.
                    [
                        "properties" => [["key" => "region", "value" => "us", "operator" => "exact"]],
                        "rollout_percentage" => 100,
                    ],
                ],
            ],
        ];
        self::assertTrue(FeatureFlag::matchFeatureFlagProperties($flag, "test-user", ["region" => "us"]));
        $this->checkEmptyErrorLogs();
    }

    public function testEarlyExitOutOfRolloutBoundAfterInconclusiveConditionThrows(): void
    {
        // Repro: first condition is inconclusive (property missing from person properties),
        // second is OutOfRolloutBound. With early_exit=true, the OutOfRolloutBound branch must
        // NOT return false — but it must still stop evaluation (the matching third group must
        // not be reached) and propagate the inconclusive state so callers fall back to server
        // evaluation.
        $flag = [
            "key" => "early-exit-flag",
            "filters" => [
                "early_exit" => true,
                "groups" => [
                    // Group 1: requires "missing_prop" which is absent → InconclusiveMatchException.
                    [
                        "properties" => [["key" => "missing_prop", "value" => "x", "operator" => "exact"]],
                        "rollout_percentage" => 100,
                    ],
                    // Group 2: properties match but rollout 0 → OutOfRolloutBound.
                    [
                        "properties" => [["key" => "region", "value" => "us", "operator" => "exact"]],
                        "rollout_percentage" => 0,
                    ],
                    // Group 3: would match, but early exit at group 2 must prevent reaching it.
                    [
                        "properties" => [["key" => "region", "value" => "us", "operator" => "exact"]],
                        "rollout_percentage" => 100,
                    ],
                ],
            ],
        ];
        $this->expectException(InconclusiveMatchException::class);
        FeatureFlag::matchFeatureFlagProperties($flag, "test-user", ["region" => "us"]);
    }

    // ==================== Unresolved Reason Tests ====================

    private static function reasonOf(callable $evaluate): ?string
    {
        try {
            $evaluate();
        } catch (InconclusiveMatchException | RequiresServerEvaluationException $e) {
            return $e->getReason();
        }
        return null;
    }

    private static function filter(string $operator, mixed $value, string $key = 'key'): array
    {
        return ['key' => $key, 'operator' => $operator, 'value' => $value];
    }

    private static function flagWithConditions(array ...$conditions): array
    {
        return [
            'key' => 'reason-flag',
            'active' => true,
            'filters' => [
                'groups' => array_map(
                    fn($properties) => ['properties' => $properties, 'rollout_percentage' => 100],
                    $conditions
                ),
            ],
        ];
    }

    private static function staticCohortFilter(): array
    {
        return ['key' => 'id', 'type' => 'cohort', 'value' => 999];
    }

    private static function staticCohortFlag(): array
    {
        return [
            'key' => 'static-cohort-flag',
            'active' => true,
            'filters' => ['groups' => [['properties' => [self::staticCohortFilter()], 'rollout_percentage' => 100]]],
        ];
    }

    private static function indexLessGroupFilter(): array
    {
        return ['key' => 'tier', 'type' => 'group', 'operator' => 'exact', 'value' => 'enterprise'];
    }

    public function testInconclusiveExceptionsDefaultToUnsupportedDefinition(): void
    {
        $this->assertSame(
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
            (new InconclusiveMatchException('message'))->getReason()
        );
        $this->assertSame(
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
            (new RequiresServerEvaluationException('message'))->getReason()
        );
        $this->assertSame(
            UnresolvedFlagReason::MISSING_CONTEXT,
            (new InconclusiveMatchException('message', reason: UnresolvedFlagReason::MISSING_CONTEXT))->getReason()
        );
    }

    #[DataProvider('matchPropertyReasonProvider')]
    public function testMatchPropertyReportsUnresolvedReason(array $property, array $propertyValues, string $reason): void
    {
        $this->assertSame($reason, self::reasonOf(fn() => FeatureFlag::matchProperty($property, $propertyValues)));
    }

    public static function matchPropertyReasonProvider(): iterable
    {
        yield 'a missing property' => [self::filter('exact', 'x'), [], UnresolvedFlagReason::MISSING_CONTEXT];
        yield 'an unknown operator and a missing property' => [
            self::filter('unknown', 'x'),
            [],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid semver filter and a missing property' => [
            self::filter('semver_gt', 'x.y'),
            [],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid numeric filter and a missing property' => [
            self::filter('gt', 'ten'),
            [],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid date filter and a missing property' => [
            self::filter('is_date_after', 'not-a-date'),
            [],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an unsupported regex and a missing property' => [
            self::filter('regex', '(?<name>a)'),
            [],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an unknown operator' => [
            self::filter('unknown', 'x'),
            ['key' => 'x'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid date filter' => [
            self::filter('is_date_after', 'not-a-date'),
            ['key' => '2025-01-01'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'a numeric date filter' => [
            self::filter('is_date_after', 1234),
            ['key' => '2025-01-01'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid context date' => [
            self::filter('is_date_after', '2025-01-01'),
            ['key' => 'not-a-date'],
            UnresolvedFlagReason::MISSING_CONTEXT,
        ];
        yield 'a numeric context date' => [
            self::filter('is_date_after', '2025-01-01'),
            ['key' => 1],
            UnresolvedFlagReason::MISSING_CONTEXT,
        ];
        yield 'an invalid date filter and context' => [
            self::filter('is_date_after', 'not-a-date'),
            ['key' => 'also-not-a-date'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid semver filter' => [
            self::filter('semver_gt', 'x.y'),
            ['key' => '1.2.3'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid tilde filter' => [
            self::filter('semver_tilde', 'x.y'),
            ['key' => '1.2.3'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid caret filter' => [
            self::filter('semver_caret', 'x.y'),
            ['key' => '1.2.3'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid wildcard filter' => [
            self::filter('semver_wildcard', '1x.*'),
            ['key' => '1.8.0'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid context semver' => [
            self::filter('semver_gt', '1.2.3'),
            ['key' => 'x.y'],
            UnresolvedFlagReason::MISSING_CONTEXT,
        ];
        yield 'an invalid context semver for a range' => [
            self::filter('semver_wildcard', '1.*'),
            ['key' => 'x.y'],
            UnresolvedFlagReason::MISSING_CONTEXT,
        ];
        yield 'an invalid semver filter and context' => [
            self::filter('semver_gt', 'x.y'),
            ['key' => 'a.b'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an invalid wildcard filter and context' => [
            self::filter('semver_wildcard', '1x.*'),
            ['key' => 'a.b'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'an unsupported regex' => [
            self::filter('regex', '(?<name>a)'),
            ['key' => 'a'],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
    }

    public function testConditionWithNonMatchingFilterResolvesDespiteInconclusiveFilter(): void
    {
        $missing = self::filter('exact', 'pro', 'plan');
        $nonMatching = self::filter('exact', 'other@example.com', 'email');
        $properties = ['email' => 'test@example.com'];

        foreach ([[$missing, $nonMatching], [$nonMatching, $missing]] as $filters) {
            $this->assertFalse(
                FeatureFlag::matchFeatureFlagProperties(self::flagWithConditions($filters), 'user', $properties)
            );
        }
    }

    public function testUnexpectedErrorAfterInconclusiveFilterLeavesTheConditionInconclusive(): void
    {
        $missing = self::filter('exact', 'pro', 'plan');
        $throwing = self::filter('exact', 'a', 'email');
        // A value that cannot be encoded as JSON makes the exact match throw a plain error.
        $properties = ['email' => ["\xB1"]];

        $this->assertTrue(FeatureFlag::matchFeatureFlagProperties(
            self::flagWithConditions([$missing, $throwing], []),
            'user',
            $properties
        ));
        $this->assertSame(
            UnresolvedFlagReason::MISSING_CONTEXT,
            self::reasonOf(fn() => FeatureFlag::matchFeatureFlagProperties(
                self::flagWithConditions([$missing, $throwing]),
                'user',
                $properties
            ))
        );
    }

    public function testConditionWithStaticCohortAndNonMatchingFilterResolvesLocally(): void
    {
        $flag = self::flagWithConditions([self::staticCohortFilter(), self::filter('exact', 'other', 'email')]);

        $this->assertFalse(FeatureFlag::matchFeatureFlagProperties($flag, 'user', ['email' => 'test']));
    }

    public function testConditionWithInconclusiveAndMatchingFiltersIsInconclusive(): void
    {
        $flag = self::flagWithConditions([self::filter('exact', 'pro', 'plan'), self::filter('exact', 'a', 'email')]);

        $this->assertSame(
            UnresolvedFlagReason::MISSING_CONTEXT,
            self::reasonOf(fn() => FeatureFlag::matchFeatureFlagProperties($flag, 'user', ['email' => 'a']))
        );
    }

    #[DataProvider('conditionReasonPrecedenceProvider')]
    public function testUnresolvedReasonFollowsSpecPrecedence(array $conditions, string $reason): void
    {
        $flag = self::flagWithConditions(...$conditions);
        $flagsByKey = [
            'continuity-flag' => [
                'key' => 'continuity-flag',
                'active' => true,
                'ensure_experience_continuity' => true,
            ],
            'static-cohort-flag' => self::staticCohortFlag(),
        ];

        $this->assertSame(
            $reason,
            self::reasonOf(fn() => FeatureFlag::matchFeatureFlagProperties(
                $flag,
                'user',
                ['email' => 'a'],
                [],
                $flagsByKey,
                []
            ))
        );
    }

    public static function conditionReasonPrecedenceProvider(): iterable
    {
        $missing = self::filter('exact', 'pro', 'plan');
        $unknownOperator = self::filter('unknown', 'a', 'email');
        $dependsOn = fn(array $chain) => [
            'key' => end($chain), 'type' => 'flag', 'operator' => 'flag_evaluates_to', 'value' => true,
            'dependency_chain' => $chain,
        ];
        $unresolvedDependency = $dependsOn(['continuity-flag']);
        $missingDependency = $dependsOn(['gone']);
        $dependsOnStaticCohortFlag = $dependsOn(['static-cohort-flag']);

        yield 'missing property then unknown operator' => [
            [[$missing, $unknownOperator]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'unknown operator then missing property' => [
            [[$unknownOperator, $missing]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'missing property condition then unknown operator condition' => [
            [[$missing], [$unknownOperator]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'unknown operator condition then missing property condition' => [
            [[$unknownOperator], [$missing]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'missing property then unresolved dependency' => [
            [[$missing, $unresolvedDependency]],
            UnresolvedFlagReason::UNRESOLVED_DEPENDENCY,
        ];
        yield 'unresolved dependency condition then missing property condition' => [
            [[$unresolvedDependency], [$missing]],
            UnresolvedFlagReason::UNRESOLVED_DEPENDENCY,
        ];
        yield 'unresolved dependency then unknown operator' => [
            [[$unresolvedDependency, $unknownOperator]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'unresolved dependency then missing dependency' => [
            [[$unresolvedDependency, $missingDependency]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'missing property then static cohort' => [
            [[$missing, self::staticCohortFilter()]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'static cohort then missing property' => [
            [[self::staticCohortFilter(), $missing]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'index-less group filter then dependency on a static cohort flag' => [
            [[self::indexLessGroupFilter()], [$dependsOnStaticCohortFlag]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'dependency on a static cohort flag then index-less group filter' => [
            [[$dependsOnStaticCohortFlag], [self::indexLessGroupFilter()]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'index-less group filter after a non-matching filter then dependency on a static cohort flag' => [
            [[self::filter('exact', 'other', 'email'), self::indexLessGroupFilter()], [$dependsOnStaticCohortFlag]],
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
    }

    public function testIndexLessGroupFilterInGroupConditionKeepsStaticCohortDependencyReason(): void
    {
        $flag = self::flagWithConditions([[
            'key' => 'static-cohort-flag', 'type' => 'flag', 'operator' => 'flag_evaluates_to', 'value' => true,
            'dependency_chain' => ['static-cohort-flag'],
        ]], [self::indexLessGroupFilter()]);
        $flag['filters']['groups'][1]['aggregation_group_type_index'] = 0;
        $flagsByKey = ['static-cohort-flag' => self::staticCohortFlag()];

        $this->assertSame(
            UnresolvedFlagReason::UNRESOLVED_DEPENDENCY,
            self::reasonOf(fn() => FeatureFlag::matchFeatureFlagProperties(
                $flag,
                'user',
                ['email' => 'a'],
                [],
                $flagsByKey,
                [],
                ['company' => 'acme'],
                ['company' => ['tier' => 'enterprise']],
                ['0' => 'company']
            ))
        );
    }

    public function testCohortGroupKeepsHighestPrecedenceReason(): void
    {
        $flag = self::flagWithConditions([['key' => 'id', 'type' => 'cohort', 'value' => 1]]);
        $cohorts = [
            '1' => [
                'type' => 'OR',
                'values' => [
                    self::filter('unknown', 'a', 'email'),
                    self::filter('exact', 'pro', 'plan'),
                ],
            ],
        ];

        $this->assertSame(
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
            self::reasonOf(fn() => FeatureFlag::matchFeatureFlagProperties($flag, 'user', ['email' => 'a'], $cohorts))
        );
    }

    public function testStaticCohortRequiresServerOnlyWhenFirstUncheckableFilter(): void
    {
        $missing = self::filter('exact', 'pro', 'plan');
        $matching = [self::filter('exact', 'a', 'email')];

        // The static cohort is the first filter local evaluation cannot check: fall back to the server.
        $flag = self::flagWithConditions([self::staticCohortFilter(), $missing], $matching);
        try {
            FeatureFlag::matchFeatureFlagProperties($flag, 'user', ['email' => 'a']);
            $this->fail('Expected RequiresServerEvaluationException');
        } catch (RequiresServerEvaluationException $e) {
            $this->assertSame(UnresolvedFlagReason::UNSUPPORTED_DEFINITION, $e->getReason());
        }

        // After another uncheckable filter, a later condition can still resolve the flag locally.
        $flag = self::flagWithConditions([$missing, self::staticCohortFilter()], $matching);
        $this->assertTrue(FeatureFlag::matchFeatureFlagProperties($flag, 'user', ['email' => 'a']));
    }

    public function testMissingGroupPropertiesReportMissingContext(): void
    {
        $flag = [
            'key' => 'mixed-flag',
            'active' => true,
            'filters' => [
                'groups' => [
                    ['aggregation_group_type_index' => 0, 'properties' => [], 'rollout_percentage' => 100],
                ],
            ],
        ];

        $this->assertSame(
            UnresolvedFlagReason::MISSING_CONTEXT,
            self::reasonOf(fn() => FeatureFlag::matchFeatureFlagProperties(
                $flag,
                'user',
                [],
                [],
                [],
                [],
                ['company' => 'acme'],
                [],
                ['0' => 'company']
            ))
        );
    }

    #[DataProvider('definitionUnresolvedReasonProvider')]
    public function testDefinitionUnresolvedReason(array $flag, ?string $reason): void
    {
        $flagsByKey = [
            'continuity-flag' => ['key' => 'continuity-flag', 'active' => true, 'ensure_experience_continuity' => true],
            'loaded-flag' => ['key' => 'loaded-flag', 'active' => true],
        ];
        $cohorts = ['1' => ['type' => 'AND', 'values' => [self::filter('unknown', 'a', 'email')]]];

        $this->assertSame(
            $reason,
            FeatureFlag::getDefinitionUnresolvedReason($flag, $flagsByKey, $cohorts, ['0' => 'company'])
        );
    }

    public static function definitionUnresolvedReasonProvider(): iterable
    {
        $dependency = fn(array $chain) => [
            'key' => end($chain), 'type' => 'flag', 'operator' => 'flag_evaluates_to', 'value' => true,
            'dependency_chain' => $chain,
        ];
        $continuity = self::flagWithConditions([]);
        $continuity['ensure_experience_continuity'] = true;
        $inactive = $continuity;
        $inactive['active'] = false;
        $unknownGroupType = self::flagWithConditions([]);
        $unknownGroupType['filters']['aggregation_group_type_index'] = 5;
        $indexLessInGroupFlag = self::flagWithConditions([self::indexLessGroupFilter()]);
        $indexLessInGroupFlag['filters']['aggregation_group_type_index'] = 0;
        $indexLessInPersonConditionOfGroupFlag = $indexLessInGroupFlag;
        $indexLessInPersonConditionOfGroupFlag['filters']['groups'][0]['aggregation_group_type_index'] = null;
        $indexLessInGroupConditionOfPersonFlag = self::flagWithConditions([self::indexLessGroupFilter()]);
        $indexLessInGroupConditionOfPersonFlag['filters']['groups'][0]['aggregation_group_type_index'] = 0;

        yield 'experience continuity' => [$continuity, UnresolvedFlagReason::EXPERIENCE_CONTINUITY];
        yield 'inactive with experience continuity' => [$inactive, null];
        yield 'unknown group type' => [$unknownGroupType, UnresolvedFlagReason::UNSUPPORTED_DEFINITION];
        yield 'static cohort' => [self::flagWithConditions([self::staticCohortFilter()]), UnresolvedFlagReason::UNSUPPORTED_DEFINITION];
        yield 'unknown operator' => [self::flagWithConditions([self::filter('unknown', 'a')]), UnresolvedFlagReason::UNSUPPORTED_DEFINITION];
        yield 'malformed semver' => [self::flagWithConditions([self::filter('semver_gt', 'x.y')]), UnresolvedFlagReason::UNSUPPORTED_DEFINITION];
        yield 'unknown operator in a cohort' => [
            self::flagWithConditions([['key' => 'id', 'type' => 'cohort', 'value' => 1]]),
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'missing dependency' => [self::flagWithConditions([$dependency(['gone'])]), UnresolvedFlagReason::UNSUPPORTED_DEFINITION];
        yield 'missing dependency in the chain' => [
            self::flagWithConditions([$dependency(['gone', 'loaded-flag'])]),
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'circular dependency' => [self::flagWithConditions([$dependency([])]), UnresolvedFlagReason::UNSUPPORTED_DEFINITION];
        yield 'dependency on an experience continuity flag' => [self::flagWithConditions([$dependency(['continuity-flag'])]), null];
        yield 'loaded dependency' => [self::flagWithConditions([$dependency(['loaded-flag'])]), null];
        yield 'person property' => [self::flagWithConditions([self::filter('exact', 'pro', 'plan')]), null];
        yield 'index-less group filter in a person flag' => [
            self::flagWithConditions([self::indexLessGroupFilter()]),
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'index-less group filter in a person condition of a group flag' => [
            $indexLessInPersonConditionOfGroupFlag,
            UnresolvedFlagReason::UNSUPPORTED_DEFINITION,
        ];
        yield 'index-less group filter in a group flag' => [$indexLessInGroupFlag, null];
        yield 'index-less group filter in a group condition of a person flag' => [$indexLessInGroupConditionOfPersonFlag, null];
    }

    // ==================== Unresolvable Flag Warning Tests ====================

    private static function definitionsResponse(array ...$flags): array
    {
        return ['flags' => $flags, 'group_type_mapping' => [], 'cohorts' => []];
    }

    private static function continuityFlag(string $key = 'checkout', int $version = 1): array
    {
        return [
            'id' => 1,
            'key' => $key,
            'version' => $version,
            'active' => true,
            'ensure_experience_continuity' => true,
            'filters' => ['groups' => [['properties' => [], 'rollout_percentage' => 100]]],
        ];
    }

    private function loadDefinitionsInOrder(array $responses): Client
    {
        $this->http_client = new MockedHttpClient(host: 'app.posthog.com');
        $this->http_client->setFlagEndpointResponseQueue($responses);
        $this->client = new Client(self::FAKE_API_KEY, [], $this->http_client, 'test');
        for ($i = 1; $i < count($responses); $i++) {
            $this->client->loadFlags();
        }
        return $this->client;
    }

    /** @return list<string> */
    private static function warningsNaming(string $flagKey, string $reason): array
    {
        global $errorMessages;
        return array_values(array_filter(
            $errorMessages,
            fn($message) => str_contains($message, "(reason: {$reason}):")
                && preg_match('/\): (.*)\. /U', $message, $matches) === 1
                && in_array($flagKey, explode(', ', $matches[1]), true)
        ));
    }

    #[DataProvider('unchangedRefreshProvider')]
    public function testLoadingNeverResolvableDefinitionLogsOneWarning(array $refresh): void
    {
        $this->loadDefinitionsInOrder([
            ['response' => self::definitionsResponse(self::continuityFlag()), 'etag' => '"v1"'],
            $refresh,
        ]);

        $this->assertCount(1, self::warningsNaming('checkout', UnresolvedFlagReason::EXPERIENCE_CONTINUITY));
        $this->assertSame(
            ['/flags/definitions?send_cohorts&token=random_key', '/flags/definitions?send_cohorts&token=random_key'],
            array_column($this->http_client->calls, 'path')
        );
    }

    public static function unchangedRefreshProvider(): iterable
    {
        yield 'unchanged definitions' => [
            ['response' => self::definitionsResponse(self::continuityFlag()), 'etag' => '"v1-again"'],
        ];
        yield '304 not modified' => [['responseCode' => 304, 'etag' => '"v1"']];
    }

    public function testChangedNeverResolvableDefinitionLogsWarningAgain(): void
    {
        $this->loadDefinitionsInOrder([
            ['response' => self::definitionsResponse(self::continuityFlag(version: 1))],
            ['response' => self::definitionsResponse(self::continuityFlag(version: 2))],
        ]);

        $this->assertCount(2, self::warningsNaming('checkout', UnresolvedFlagReason::EXPERIENCE_CONTINUITY));
    }

    public function testWarningIsLoggedWithoutDebugAndNamesEveryUnsupportedDefinition(): void
    {
        $flag = fn(string $key, array $properties) => [
            'id' => 1,
            'key' => $key,
            'active' => true,
            'filters' => ['groups' => [['properties' => $properties, 'rollout_percentage' => 100]]],
        ];
        $dependsOn = fn(string $key, array $chain) => [
            'key' => $key, 'type' => 'flag', 'operator' => 'flag_evaluates_to', 'value' => true,
            'dependency_chain' => $chain,
        ];
        $inactiveContinuity = self::continuityFlag('inactive-continuity');
        $inactiveContinuity['active'] = false;

        $this->loadDefinitionsInOrder([[
            'response' => self::definitionsResponse(
                self::continuityFlag(),
                $flag('static-cohort', [self::staticCohortFilter()]),
                $flag('unknown-operator', [self::filter('unknown', 'a')]),
                $flag('malformed-value', [self::filter('semver_gt', 'x.y')]),
                $flag('missing-dependency', [$dependsOn('gone', ['gone'])]),
                $flag('circular-dependency', [$dependsOn('checkout', [])]),
                $flag('missing-context', [self::filter('exact', 'pro', 'plan')]),
                $flag('unresolved-dependency', [$dependsOn('checkout', ['checkout'])]),
                $inactiveContinuity,
            ),
        ]]);

        global $errorMessages;
        $this->assertCount(2, $errorMessages);
        $this->assertStringContainsString(
            '1 flag(s) have experience continuity enabled and cannot be resolved locally '
            . '(reason: experience_continuity): checkout.',
            $errorMessages[0]
        );
        $this->assertStringContainsString(
            '(reason: unsupported_definition): static-cohort, unknown-operator, malformed-value, '
            . 'missing-dependency, circular-dependency.',
            $errorMessages[1]
        );
    }

    public function testIndexLessGroupFilterInPersonConditionLogsUnsupportedDefinitionWarning(): void
    {
        $flag = fn(string $key, ?int $aggregation) => [
            'id' => 1,
            'key' => $key,
            'active' => true,
            'filters' => ['groups' => [[
                'aggregation_group_type_index' => $aggregation,
                'properties' => [self::indexLessGroupFilter()],
                'rollout_percentage' => 100,
            ]]],
        ];
        $definitions = self::definitionsResponse($flag('index-less-person', null), $flag('index-less-group', 0));
        $definitions['group_type_mapping'] = ['0' => 'company'];

        $this->loadDefinitionsInOrder([['response' => $definitions]]);

        $this->assertCount(1, self::warningsNaming('index-less-person', UnresolvedFlagReason::UNSUPPORTED_DEFINITION));
        $this->assertSame([], self::warningsNaming('index-less-group', UnresolvedFlagReason::UNSUPPORTED_DEFINITION));
    }

    public function testFlagThatReturnsAfterRemovalLogsWarningAgain(): void
    {
        $this->loadDefinitionsInOrder([
            ['response' => self::definitionsResponse(self::continuityFlag())],
            ['response' => self::definitionsResponse()],
            ['response' => self::definitionsResponse(self::continuityFlag())],
        ]);

        $this->assertCount(2, self::warningsNaming('checkout', UnresolvedFlagReason::EXPERIENCE_CONTINUITY));
    }

    public function testDependencyLoadedThenRemovedLogsWarningAgain(): void
    {
        $dependent = [
            'id' => 2,
            'key' => 'dependent',
            'active' => true,
            'filters' => ['groups' => [[
                'properties' => [[
                    'key' => 'checkout', 'type' => 'flag', 'operator' => 'flag_evaluates_to', 'value' => true,
                    'dependency_chain' => ['checkout'],
                ]],
                'rollout_percentage' => 100,
            ]]],
        ];

        $this->loadDefinitionsInOrder([
            ['response' => self::definitionsResponse($dependent)],
            ['response' => self::definitionsResponse($dependent, self::continuityFlag())],
            ['response' => self::definitionsResponse($dependent)],
        ]);

        $this->assertCount(2, self::warningsNaming('dependent', UnresolvedFlagReason::UNSUPPORTED_DEFINITION));
    }
}
