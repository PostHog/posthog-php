<?php

namespace PostHog\Test;

/** Assertions on the messages `test/error_log_mock.php` captures. */
trait ErrorLogAssertionsTrait
{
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
}
