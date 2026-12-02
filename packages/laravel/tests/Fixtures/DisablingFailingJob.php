<?php

namespace PostHog\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use PostHog\Laravel\PostHog;
use RuntimeException;

class DisablingFailingJob implements ShouldQueue
{
    use Dispatchable;
    use \Illuminate\Bus\Queueable;

    public function handle(PostHog $posthog): void
    {
        $posthog->setDisabled(true);
        throw new RuntimeException('failed while PostHog was disabled');
    }
}
