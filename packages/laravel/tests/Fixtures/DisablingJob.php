<?php

namespace PostHog\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use PostHog\Laravel\PostHog;

class DisablingJob implements ShouldQueue
{
    use Dispatchable;
    use \Illuminate\Bus\Queueable;

    public function handle(PostHog $posthog): void
    {
        $posthog->setDisabled(true);
    }
}
