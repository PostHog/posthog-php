<?php

// phpcs:disable PSR1.Files.SideEffects
namespace PostHog\Test;

// comment out below to print all logs instead of failing tests
require_once 'test/error_log_mock.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PostHog\Client;
use PostHog\EmailError;
use PostHog\PostHog;
use PostHog\Test\Assets\MockedResponses;

class DisabledClientTest extends TestCase
{
    private const FAKE_API_KEY = 'random_key';

    private MockedHttpClient $http_client;
    private Client $client;

    public function setUp(): void
    {
        date_default_timezone_set('UTC');
        global $errorMessages;
        $errorMessages = [];

        $this->makeClient();
    }

    private function makeClient(?string $apiKey = self::FAKE_API_KEY, array $options = []): void
    {
        $this->http_client = new MockedHttpClient(
            'app.posthog.com',
            flagEndpointResponse: MockedResponses::LOCAL_EVALUATION_REQUEST,
            flagsEndpointResponse: MockedResponses::FLAGS_V2_RESPONSE
        );
        $this->client = new Client($apiKey, $options, $this->http_client, secretKey: 'phs_test');
        PostHog::init(null, null, $this->client);
    }

    private function deliveredEvents(): array
    {
        $events = [];
        foreach ($this->http_client->calls ?? [] as $call) {
            if (str_starts_with($call['path'], '/batch/')) {
                array_push($events, ...json_decode($call['payload'], true)['batch']);
            }
        }

        return $events;
    }

    public static function captureCalls(): array
    {
        return [
            'capture' => [fn (Client $client) => $client->capture(['event' => 'ignored', 'distinctId' => 'john'])],
            'captureException' => [fn (Client $client) => $client->captureException(new \Exception('nope'), 'john')],
            'identify' => [fn (Client $client) => $client->identify(['distinctId' => 'john'])],
            'groupIdentify' => [
                fn (Client $client) => $client->groupIdentify(['groupType' => 'company', 'groupKey' => 'acme']),
            ],
            'alias' => [fn (Client $client) => $client->alias(['distinctId' => 'john', 'alias' => 'johnny'])],
            'raw' => [fn (Client $client) => $client->raw(['event' => 'ignored', 'distinct_id' => 'john'])],
        ];
    }

    public function testClientStartsEnabled(): void
    {
        self::assertFalse($this->client->isDisabled());
        self::assertTrue($this->client->capture(['event' => 'allowed', 'distinctId' => 'john']));
    }

    #[DataProvider('captureCalls')]
    public function testDisabledClientDropsCalls(callable $call): void
    {
        $this->client->setDisabled(true);
        $this->http_client->calls = [];

        self::assertTrue($this->client->isDisabled());
        self::assertFalse($call($this->client));

        $this->client->flush();
        self::assertSame([], $this->http_client->calls);
    }

    public function testDisabledOptionBuildsAClientThatSendsNothing(): void
    {
        $this->makeClient(options: ['disabled' => true]);

        self::assertTrue($this->client->isDisabled());
        self::assertFalse($this->client->capture(['event' => 'ignored', 'distinctId' => 'john']));
        self::assertNull($this->client->getRemoteConfigPayload('test-flag'));
        $this->client->flush();

        self::assertSame([], $this->http_client->calls ?? []);
    }

    public function testClientStartedDisabledSendsOnceEnabled(): void
    {
        $this->makeClient(options: ['disabled' => true]);

        $this->client->setDisabled(false);
        self::assertTrue($this->client->capture(['event' => 'resumed', 'distinctId' => 'john']));
        $this->client->flush();

        self::assertSame(['resumed'], array_column($this->deliveredEvents(), 'event'));
    }

    public function testClientStartedDisabledLoadsFlagDefinitionsOnceWhenEnabled(): void
    {
        $this->makeClient(options: ['disabled' => true]);
        self::assertSame([], $this->http_client->calls ?? []);

        $this->client->setDisabled(false);
        $this->client->setDisabled(true);
        $this->client->setDisabled(false);

        $paths = array_column($this->http_client->calls ?? [], 'path');
        self::assertCount(1, $paths);
        self::assertStringStartsWith('/flags/definitions', $paths[0]);
        self::assertTrue(
            $this->client->evaluateFlags('user-1', personProperties: ['region' => 'USA'], onlyEvaluateLocally: true)
                ->isEnabled('person-flag')
        );
    }

    public function testReEnablingResumesCapture(): void
    {
        $this->client->setDisabled(true);
        $this->client->capture(['event' => 'dropped', 'distinctId' => 'john']);
        $this->client->setDisabled(false);

        self::assertTrue($this->client->capture(['event' => 'resumed', 'distinctId' => 'john']));
        $this->client->flush();

        self::assertSame(['resumed'], array_column($this->deliveredEvents(), 'event'));
    }

    public function testEventsAcceptedBeforeDisablingStayDeliverable(): void
    {
        self::assertTrue($this->client->capture(['event' => 'accepted', 'distinctId' => 'john']));
        $this->client->setDisabled(true);
        $this->client->flush();

        self::assertSame(['accepted'], array_column($this->deliveredEvents(), 'event'));
    }

    public function testDisabledClientReturnsFlagDefaultsWithoutRequests(): void
    {
        $this->client->setDisabled(true);
        $this->http_client->calls = [];

        $snapshot = $this->client->evaluateFlags('user-1');
        self::assertFalse($snapshot->isEnabled('simple-test'));
        self::assertSame([], $snapshot->getKeys());
        self::assertSame([], $this->client->getAllFlags('user-1'));
        self::assertSame([], $this->client->flags('user-1')['featureFlags']);
        $this->client->loadFlags();
        $this->client->flush();

        self::assertSame([], $this->http_client->calls);
    }

    public function testSnapshotReadWhileDisabledReportsAfterReEnabling(): void
    {
        $snapshot = $this->client->evaluateFlags('user-1', personProperties: ['region' => 'USA']);

        $this->client->setDisabled(true);
        self::assertTrue($snapshot->isEnabled('person-flag'));
        $this->client->setDisabled(false);
        self::assertTrue($snapshot->isEnabled('person-flag'));
        $this->client->flush();

        self::assertSame(['$feature_flag_called'], array_column($this->deliveredEvents(), 'event'));
    }

    public function testSnapshotTakenWhileDisabledDoesNotReportAfterReEnabling(): void
    {
        $this->client->setDisabled(true);
        $snapshot = $this->client->evaluateFlags('user-1');
        $this->client->setDisabled(false);

        self::assertFalse($snapshot->isEnabled('simple-test'));
        $this->client->flush();

        self::assertSame([], array_column($this->deliveredEvents(), 'event'));
    }

    public function testDisabledClientSendsNoEmail(): void
    {
        $this->client->setDisabled(true);

        try {
            $this->client->emails()->send([
                'to' => 'user@example.com',
                'template_id' => '0190f6d2-7c1e-7b3a-9f5e-1c2d3e4f5a6b',
            ]);
            $this->fail('send() did not throw');
        } catch (EmailError $error) {
            self::assertSame('client_disabled', $error->getErrorCode());
        }
    }

    public function testClientWithoutApiKeyStaysDisabled(): void
    {
        $this->makeClient(apiKey: null);

        self::assertTrue($this->client->isDisabled());

        $this->client->setDisabled(false);
        self::assertTrue($this->client->isDisabled());
    }

    public function testFacadeTogglesTheDefaultClient(): void
    {
        self::assertFalse(PostHog::isDisabled());

        PostHog::setDisabled(true);
        self::assertTrue(PostHog::isDisabled());
        self::assertFalse(PostHog::capture(['event' => 'ignored', 'distinctId' => 'john']));

        PostHog::setDisabled(false);
        self::assertFalse(PostHog::isDisabled());
        self::assertTrue(PostHog::capture(['event' => 'allowed', 'distinctId' => 'john']));
        PostHog::flush();

        self::assertSame(['allowed'], array_column($this->deliveredEvents(), 'event'));
    }
}
