<?php

namespace PostHog\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Orchestra\Testbench\TestCase;
use PostHog\Client;
use PostHog\FeatureFlagEvaluations;
use PostHog\HttpClient;
use PostHog\HttpResponse;
use PostHog\Laravel\Facades\PostHog as Facade;
use PostHog\Laravel\PostHog;
use PostHog\Laravel\Context;
use PostHog\Laravel\PostHogServiceProvider;
use PostHog\Laravel\Tests\Fixtures\CaptureJob;
use PostHog\Laravel\Tests\Fixtures\DisablingFailingJob;
use PostHog\Laravel\Tests\Fixtures\DisablingJob;

class RuntimeDisabledTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PostHogServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('posthog.api_key', 'project-key');
        $app['config']->set('posthog.sdk.consumer', 'noop');
    }

    private function managerWithHttp(HttpClient $http): PostHog
    {
        $manager = $this->app->make(PostHog::class);
        $sdk = new Client('project-key', ['consumer' => 'noop'], $http, loadFeatureFlags: false);
        (new \ReflectionProperty(PostHog::class, 'client'))->setValue($manager, $sdk);
        return $manager;
    }

    public function testSetDisabledStopsCaptureAndFlagsUntilReEnabled(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects($this->once())->method('sendRequest')->willReturn(new HttpResponse(
            json_encode(['flags' => ['checkout' => ['enabled' => true, 'variant' => null]]]),
            200,
        ));
        $manager = $this->managerWithHttp($http);

        Facade::setDisabled(true);
        $this->assertTrue(Facade::isDisabled());
        $this->assertFalse($manager->enabled());
        $this->assertTrue($manager->client()->isDisabled());
        $this->assertFalse($manager->capture('ignored', [], 'user'));
        $this->assertFalse($manager->identify(['distinctId' => 'user']));
        $this->assertFalse($manager->captureException('ignored', 'user'));
        $this->assertSame([], $manager->evaluateFlags('user')->getKeys());

        Facade::setDisabled(false);
        $this->assertFalse(Facade::isDisabled());
        $this->assertTrue($manager->evaluateFlags('user')->isEnabled('checkout'));
    }

    public function testSetDisabledBeforeTheClientIsBuiltCarriesOver(): void
    {
        $manager = $this->app->make(PostHog::class);

        $manager->setDisabled(true);
        $this->assertTrue($manager->isDisabled());
        $this->assertTrue($manager->client()->isDisabled());

        $manager->setDisabled(false);
        $this->assertFalse($manager->isDisabled());
        $this->assertFalse($manager->client()->isDisabled());
    }

    public function testDisabledSdkOptionStartsDisabledAndCanBeReEnabled(): void
    {
        $this->app['config']->set('posthog.sdk.disabled', true);
        $manager = $this->app->make(PostHog::class);

        $this->assertTrue($manager->isDisabled());
        $this->assertTrue($manager->client()->isDisabled());

        $manager->setDisabled(false);
        $this->assertFalse($manager->isDisabled());
    }

    public function testConfigDisabledCannotBeReEnabledAtRuntime(): void
    {
        $this->app['config']->set('posthog.enabled', false);
        $manager = $this->app->make(PostHog::class);

        $manager->setDisabled(false);
        $this->assertTrue($manager->isDisabled());
        $this->assertTrue($manager->client()->isDisabled());
    }

    public function testFakeRecordsNothingWhileDisabled(): void
    {
        $fake = Facade::fake();
        $snapshot = new FeatureFlagEvaluations('user', [], [], $fake->client());
        $fake->flags($snapshot);

        Facade::setDisabled(true);
        $this->assertFalse(Facade::capture('ignored', [], 'user'));
        $this->assertNotSame($snapshot, Facade::evaluateFlags('user'));
        $fake->assertNothingCaptured();

        Facade::setDisabled(false);
        $this->assertTrue(Facade::capture('recorded', [], 'user'));
        $this->assertSame($snapshot, Facade::evaluateFlags('user'));
        $fake->assertCaptured('recorded');
    }

    public function testFakeStartsFromTheSdkDisabledOption(): void
    {
        $this->app['config']->set('posthog.sdk.disabled', true);
        $fake = Facade::fake();

        $this->assertTrue(Facade::isDisabled());
        $this->assertFalse(Facade::capture('ignored', [], 'user'));
        $fake->assertNothingCaptured();
    }

    public function testCalledCommandDoesNotLeaveTheCallerDisabled(): void
    {
        $observed = null;
        Artisan::command('posthog:off', function (PostHog $posthog) use (&$observed) {
            $posthog->setDisabled(true);
            $observed = $posthog->isDisabled();
        });
        $manager = $this->app->make(PostHog::class);
        $manager->client();

        Artisan::call('posthog:off');

        $this->assertTrue($observed);
        $this->assertFalse($manager->isDisabled());
        $this->assertFalse($manager->client()->isDisabled());
    }

    public function testCalledCommandDoesNotReEnableADisabledCaller(): void
    {
        Artisan::command('posthog:on', fn (PostHog $posthog) => $posthog->setDisabled(false));
        $manager = $this->app->make(PostHog::class);
        $manager->setDisabled(true);

        Artisan::call('posthog:on');

        $this->assertTrue($manager->isDisabled());
        $this->assertTrue($manager->client()->isDisabled());
    }

    public function testSyncJobDoesNotLeaveTheCallerDisabled(): void
    {
        $this->app['config']->set('queue.default', 'sync');
        $manager = $this->app->make(PostHog::class);
        $manager->client();

        Bus::dispatchSync(new DisablingJob());

        $this->assertFalse($manager->isDisabled());
        $this->assertFalse($manager->client()->isDisabled());
    }

    public function testFakeRestoresTheCallersStateAfterACalledCommand(): void
    {
        Artisan::command('posthog:off', fn () => Facade::setDisabled(true));
        $fake = Facade::fake();

        Artisan::call('posthog:off');

        $this->assertTrue(Facade::capture('recorded', [], 'user'));
        $fake->assertCaptured('recorded');
    }

    public function testCalledCommandKeepsAClientDisabledDirectly(): void
    {
        Artisan::command('posthog:noop', fn () => 0);
        $client = $this->app->make(Client::class);
        $client->setDisabled(true);

        Artisan::call('posthog:noop');

        $this->assertTrue($client->isDisabled());
        $this->assertTrue($this->app->make(PostHog::class)->isDisabled());
    }

    public function testSyncJobKeepsAClientDisabledDirectly(): void
    {
        $this->app['config']->set('queue.default', 'sync');
        $client = $this->app->make(Client::class);
        $client->setDisabled(true);

        Bus::dispatchSync(new CaptureJob('job-owner'));

        $this->assertTrue($client->isDisabled());
    }

    public function testFailureOfAQueuedJobThatDisabledPostHogIsNotCaptured(): void
    {
        $fake = Facade::fake();
        $job = $this->createStub(\Illuminate\Contracts\Queue\Job::class);
        $this->app['events']->dispatch(new JobProcessing('redis', $job));
        $this->app->make(Context::class)->begin(['distinctId' => 'opted-out-user']);
        Facade::setDisabled(true);

        $exception = new \RuntimeException('job failed while PostHog was disabled');
        $this->app['events']->dispatch(new JobExceptionOccurred('redis', $job, $exception));
        $this->app->make(ExceptionHandler::class)->report($exception);

        $fake->assertNothingCaptured();
    }

    public function testFailureOfAQueuedJobIsCapturedWhenNotDisabled(): void
    {
        $fake = Facade::fake();
        $job = $this->createStub(\Illuminate\Contracts\Queue\Job::class);
        $this->app['events']->dispatch(new JobProcessing('redis', $job));
        $this->app->make(Context::class)->begin(['distinctId' => 'user']);

        $exception = new \RuntimeException('job failed');
        $this->app['events']->dispatch(new JobExceptionOccurred('redis', $job, $exception));
        $this->app->make(ExceptionHandler::class)->report($exception);

        $fake->assertExceptionCaptured(fn ($message) => $message['distinctId'] === 'user');
    }

    public function testFailureOfASyncJobThatDisabledPostHogIsNotCaptured(): void
    {
        $this->app['config']->set('queue.default', 'sync');
        $fake = Facade::fake();

        try {
            Bus::dispatchSync(new DisablingFailingJob());
            $this->fail('The job must fail.');
        } catch (\RuntimeException $exception) {
            $this->assertFalse(Facade::isDisabled());
            $this->app->make(ExceptionHandler::class)->report($exception);
        }

        $fake->assertNothingCaptured();
    }

    public function testFailureOfACalledCommandThatDisabledPostHogIsNotCaptured(): void
    {
        $fake = Facade::fake();
        Artisan::command('posthog:off-fail', function (PostHog $posthog) {
            $posthog->setDisabled(true);
            throw new \RuntimeException('command failed while disabled');
        });

        try {
            Artisan::call('posthog:off-fail');
            $this->fail('The command must fail.');
        } catch (\RuntimeException $exception) {
            $this->app->make(ExceptionHandler::class)->report($exception);
        }

        $fake->assertNothingCaptured();
    }

    public function testDisabledManagerSnapshotDoesNotReportAfterReEnabling(): void
    {
        $events = [];
        $this->app['config']->set('posthog.sdk.before_send', null);
        $manager = $this->app->make(PostHog::class);
        $sdk = new Client('project-key', [
            'consumer' => 'noop',
            'before_send' => function ($event) use (&$events) {
                $events[] = $event['event'];
                return null;
            },
        ], loadFeatureFlags: false);
        (new \ReflectionProperty(PostHog::class, 'client'))->setValue($manager, $sdk);

        $manager->setDisabled(true);
        $snapshot = $manager->evaluateFlags('user');
        $manager->setDisabled(false);
        $this->assertFalse($snapshot->isEnabled('checkout'));

        $this->assertSame([], $events);
    }

    public function testDoctorStillValidatesAnAppThatStartsDisabled(): void
    {
        $this->app['config']->set('posthog.sdk.disabled', true);

        $this->assertSame(0, Artisan::call('posthog:doctor'));
        $this->assertStringContainsString('sdk.disabled', Artisan::output());
    }

    public function testTestCommandExplainsWhyADisabledAppSentNothing(): void
    {
        $this->app['config']->set('posthog.sdk.disabled', true);

        $this->assertSame(1, Artisan::call('posthog:test', ['--send' => true]));
        $this->assertStringContainsString('disabled', Artisan::output());
    }
}
