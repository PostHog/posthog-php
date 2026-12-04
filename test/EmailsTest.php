<?php

namespace PostHog\Test;

use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use PostHog\EmailError;
use PostHog\Emails;
use PostHog\SendEmailResult;
use RuntimeException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

class EmailsTest extends TestCase
{
    private const TEMPLATE_ID = '0190f6d2-7c1e-7b3a-9f5e-1c2d3e4f5a6b';
    private const MESSAGE_ID = '01a18356-c56c-0001-e494-7666bc915188';
    private const SEND_URL = 'https://us.posthog.com/api/messaging/send/email/';
    private const INVITE = "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n";
    private const SECRET_CONTENT = 'secret-file-content';

    /**
     * @var list<array{method: string, url: string, headers: list<string>, body: ?string, timeoutMs: int,
     *     at: DateTimeImmutable}>
     */
    private array $requests = [];
    /** @var list<array{int, string, list<string>}|EmailError|string> */
    private array $replies = [];
    /** @var array<string, array<string, string>> the headers storage signed for each upload URL */
    private array $signedUploads = [];
    /** @var array<string, ?string> the files storage holds, by SHA-256; null for one PostHog already had */
    private array $stored = [];
    /** @var array<string, int> how many times storage took each file, by SHA-256 */
    private array $storageWrites = [];
    /** @var array<string, array<string, mixed>> the emails PostHog queued, one per idempotency key */
    private array $queued = [];
    private string $secretKey = 'phs_secret';
    private ClockInterface $previousClock;
    private MockClock $clock;

    protected function setUp(): void
    {
        require_once __DIR__ . '/error_log_mock.php';
        global $errorMessages;
        $errorMessages = [];
        $this->previousClock = Clock::get();
        $this->clock = new MockClock('2026-11-02 12:00:00');
        Clock::set($this->clock);
    }

    protected function tearDown(): void
    {
        Clock::set($this->previousClock);
    }

    private function emails(array $config = []): Emails
    {
        $this->secretKey = $config['secretKey'] ?? 'phs_secret';

        return new Emails(
            $this->secretKey,
            $config['host'] ?? 'us.i.posthog.com',
            appHost: $config['appHost'] ?? null,
            maxRetries: $config['maxRetries'] ?? Emails::DEFAULT_MAX_RETRIES,
            migratedFrom: $config['migratedFrom'] ?? null,
            userAgent: 'posthog-php/9.9.9',
            isDisabled: $config['isDisabled'] ?? null,
            isClosed: $config['isClosed'] ?? null,
            transport: Closure::fromCallable([$this, 'transport'])
        );
    }

    /**
     * @param list<string> $headers
     * @return array{int, string, list<string>}
     */
    public function transport(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutMs,
        int $connectTimeoutMs
    ): array {
        $at = Clock::get()->now();
        $this->requests[] = compact('method', 'url', 'headers', 'body', 'timeoutMs', 'at');
        if ($method === 'PUT' && preg_grep('/^authorization:/i', $headers) !== []) {
            return [400, self::BUCKET_AUTH_ERROR, []];
        }
        if ($method === 'PUT' && !$this->storageSigned($url, $headers)) {
            return [403, '<Error><Code>SignatureDoesNotMatch</Code><Message>Not as signed</Message></Error>', []];
        }
        if ($method === 'PUT' && !self::storageAccepts($headers, (string) $body)) {
            return [400, self::BUCKET_DIGEST_ERROR, []];
        }
        if ($method !== 'PUT' && self::headerIn($headers, 'Authorization') !== "Bearer {$this->secretKey}") {
            return [401, '{"type":"authentication_error","code":"authentication_failed","detail":"Bad key."}', []];
        }
        $missing = $method === 'POST' && str_ends_with($url, '/send/email/') ? $this->notStored((string) $body) : null;
        if ($missing !== null) {
            return [400, json_encode([
                'type' => 'validation_error',
                'code' => 'attachment_not_uploaded',
                'detail' => 'This file was never uploaded.',
                'attr' => $missing,
            ]), []];
        }
        $reply = array_shift($this->replies) ?? [202, '{"message_id":"msg_1"}', []];
        if ($reply === self::NEGOTIATE) {
            $reply = $this->negotiate((string) $body);
        }
        if ($reply instanceof EmailError) {
            throw $reply;
        }
        $accepted = $reply[0] >= 200 && $reply[0] < 300;
        if ($method === 'PUT' && $accepted) {
            $sha256 = hash('sha256', (string) $body);
            $this->stored[$sha256] = $body;
            $this->storageWrites[$sha256] = ($this->storageWrites[$sha256] ?? 0) + 1;
        }
        if ($method === 'POST' && str_ends_with($url, '/send/email/') && $accepted) {
            $key = self::headerIn($headers, 'Idempotency-Key') ?? (string) count($this->queued);
            $this->queued[$key] ??= json_decode((string) $body, true);
        }
        $answer = json_decode($reply[1], true);
        foreach (is_array($answer) && is_array($answer['files'] ?? null) ? $answer['files'] : [] as $slot) {
            if (is_array($slot) && is_string($slot['url'] ?? null) && is_array($slot['headers'] ?? null)) {
                $this->signedUploads[$slot['url']] = $slot['headers'];
            }
            if (is_array($slot) && ($slot['status'] ?? null) === 'present' && is_string($slot['sha256'] ?? null)) {
                $this->stored[$slot['sha256']] ??= null;
            }
        }

        return $reply;
    }

    /** PostHog's answer to the upload route: present for each file it holds, a slot signed for each other file. */
    private function negotiate(string $body): array
    {
        $slots = [];
        foreach (json_decode($body, true)['files'] ?? [] as $file) {
            $slots[] = array_key_exists($file['sha256'], $this->stored)
                ? self::presentSlot($file['sha256'])
                : self::signedSlot($file['sha256'], $file['size']);
        }

        return self::slots(...$slots);
    }

    /** @param list<string> $headers */
    private static function headerIn(array $headers, string $name): ?string
    {
        foreach ($headers as $header) {
            if (stripos($header, $name . ':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }

        return null;
    }

    /** The reference of the first attachment storage doesn't hold, as PostHog names it, or null. */
    private function notStored(string $body): ?string
    {
        $attachments = json_decode($body, true)['attachments'] ?? [];
        foreach (is_array($attachments) ? $attachments : [] as $index => $attachment) {
            if (!array_key_exists($attachment['sha256'] ?? '', $this->stored)) {
                return "attachments__{$index}__sha256";
            }
        }

        return null;
    }

    /** @param list<string> $headers */
    private function storageSigned(string $url, array $headers): bool
    {
        if (!isset($this->signedUploads[$url])) {
            return false;
        }
        $sent = [];
        foreach ($headers as $header) {
            [$name, $value] = array_map('trim', explode(':', $header, 2));
            $sent[strtolower($name)] = $value;
        }
        foreach ($this->signedUploads[$url] as $name => $value) {
            if (($sent[strtolower($name)] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $headers */
    private static function storageAccepts(array $headers, string $body): bool
    {
        foreach ($headers as $header) {
            [$name, $value] = array_map('trim', explode(':', $header, 2));
            $matches = match (strtolower($name)) {
                'content-length' => $value === (string) strlen($body),
                'x-amz-checksum-sha256' => $value === base64_encode(hash('sha256', $body, true)),
                default => true,
            };
            if (!$matches) {
                return false;
            }
        }

        return true;
    }

    /** @param array{int, string, list<string>}|EmailError|string ...$replies */
    private function reply(...$replies): void
    {
        $this->replies = $replies;
    }

    private function body(int $index = 0): array
    {
        return json_decode($this->requests[$index]['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    private function header(string $name, int $index = 0): ?string
    {
        foreach ($this->requests[$index]['headers'] as $header) {
            if (stripos($header, $name . ':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }

        return null;
    }

    private static function msBetween(DateTimeImmutable $start, DateTimeImmutable $end): int
    {
        return (int) round(((float) $end->format('U.u') - (float) $start->format('U.u')) * 1000);
    }

    private function sendError(array $email, ?Emails $emails = null): EmailError
    {
        try {
            ($emails ?? $this->emails())->send($email);
        } catch (EmailError $error) {
            return $error;
        }
        $this->fail('send() did not throw EmailError');
    }

    private function getError(string $messageId, ?Emails $emails = null): EmailError
    {
        try {
            ($emails ?? $this->emails())->get($messageId);
        } catch (EmailError $error) {
            return $error;
        }
        $this->fail('get() did not throw EmailError');
    }

    public function testTemplateSendPostsTheFlatBody(): void
    {
        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => strtoupper(self::TEMPLATE_ID),
            'template_data' => ['name' => 'Ada'],
            'distinct_id' => 'user_123',
            'idempotency_key' => 'welcome:user_123',
        ]);

        $this->assertSame('msg_1', $result->getId());
        $this->assertFalse($result->isReplayed());
        $this->assertSame([], $result->getWarnings());
        $this->assertCount(1, $this->requests);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame(self::SEND_URL, $this->requests[0]['url']);
        $this->assertSame(
            '{"template_id":"' . self::TEMPLATE_ID . '","message_data":{"name":"Ada"},'
            . '"to":"user@example.com","distinct_id":"user_123"}',
            $this->requests[0]['body']
        );
        $this->assertSame('Bearer phs_secret', $this->header('Authorization'));
        $this->assertSame('application/json', $this->header('Content-Type'));
        $this->assertSame('application/json', $this->header('Accept'));
        $this->assertSame('posthog-php/9.9.9', $this->header('User-Agent'));
        $this->assertSame('welcome:user_123', $this->header('Idempotency-Key'));
        $this->assertNull($this->header('X-PostHog-Migrated-From'));
        $this->assertSame(15000, $this->requests[0]['timeoutMs']);
    }

    public function testTemplateSendWithoutDataSendsAnEmptyObject(): void
    {
        $this->emails()->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame(
            '{"template_id":"' . self::TEMPLATE_ID . '","message_data":{},"to":"user@example.com"}',
            $this->requests[0]['body']
        );
    }

    public function testCodeSendPostsRenderedContent(): void
    {
        $this->emails()->send([
            'to' => 'user@example.com',
            'template_key' => 'password-reset',
            'subject' => 'Reset your password',
            'html' => '<p>Reset it <a href="https://example.com/r">here</a></p>',
            'text' => 'Reset it here: https://example.com/r',
            'from' => 'Acme <security@example.com>',
            'reply_to' => 'help@example.com',
            'distinct_id' => 'user_123',
        ]);

        $this->assertSame([
            'template_key' => 'password-reset',
            'subject' => 'Reset your password',
            'html' => '<p>Reset it <a href="https://example.com/r">here</a></p>',
            'text' => 'Reset it here: https://example.com/r',
            'from' => 'Acme <security@example.com>',
            'reply_to' => ['help@example.com'],
            'to' => 'user@example.com',
            'distinct_id' => 'user_123',
        ], $this->body());
    }

    public function testCodeSendKeepsAReplyToListAndCaptureEngagementOff(): void
    {
        $this->emails()->send([
            'to' => 'user@example.com',
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'text' => 'Thanks!',
            'reply_to' => ['a@example.com', 'b@example.com'],
            'capture_engagement' => false,
        ]);

        $this->assertSame([
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'text' => 'Thanks!',
            'reply_to' => ['a@example.com', 'b@example.com'],
            'capture_engagement' => false,
            'to' => 'user@example.com',
        ], $this->body());
    }

    #[DataProvider('trackingCases')]
    public function testCodeSendPassesSensitiveAndTrackingOnlyWhenSet(array $options, string $expected): void
    {
        $this->emails()->send([
            'to' => 'user@example.com',
            'template_key' => 'welcome',
            'subject' => 'Welcome',
            'html' => '<p>Hi</p>',
        ] + $options);

        $this->assertSame(
            '{"template_key":"welcome","subject":"Welcome","html":"<p>Hi</p>",' . $expected
                . '"to":"user@example.com"}',
            $this->requests[0]['body']
        );
    }

    public static function trackingCases(): array
    {
        return [
            'unset' => [['tracking' => null], ''],
            'true' => [['tracking' => true], '"tracking":true,'],
            'false' => [['tracking' => false], '"tracking":false,'],
            'clicks on' => [['tracking' => ['clicks' => true]], '"tracking":{"clicks":true},'],
            'null kinds left out' => [
                ['tracking' => ['opens' => false, 'clicks' => null, 'engagement' => false]],
                '"tracking":{"opens":false,"engagement":false},',
            ],
            'empty array' => [['tracking' => []], '"tracking":{},'],
            'with capture_engagement' => [
                ['tracking' => true, 'capture_engagement' => false],
                '"capture_engagement":false,"tracking":true,',
            ],
            'sensitive unset' => [['sensitive' => null], ''],
            'sensitive' => [['sensitive' => true], '"sensitive":true,'],
            'not sensitive' => [['sensitive' => false], '"sensitive":false,'],
            'not sensitive with clicks off' => [
                ['sensitive' => false, 'tracking' => ['clicks' => false]],
                '"sensitive":false,"tracking":{"clicks":false},',
            ],
        ];
    }

    public function testNullOptionsAndAnEmptyReplyToCountAsLeftOut(): void
    {
        $this->emails()->send([
            'to' => 'user@example.com',
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'html' => '<p>Thanks!</p>',
            'text' => null,
            'from' => null,
            'reply_to' => [],
            'cc' => null,
            'bcc' => null,
            'attachments' => null,
            'capture_engagement' => null,
            'sensitive' => null,
            'distinct_id' => null,
            'idempotency_key' => null,
            'template_id' => null,
        ]);

        $this->assertSame([
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'html' => '<p>Thanks!</p>',
            'to' => 'user@example.com',
        ], $this->body());
    }

    private const UPLOAD_URL = 'https://us.posthog.com/api/messaging/attachments/uploads/';
    private const INVITE_SHA256 = '215efae54e34ac5657da47b49c8d1bd8ea12649ee1efa838c9a47d7233f18afb';
    private const PNG = "\x89PNG\r\n\x1a\n\x00";
    private const PNG_SHA256 = '843ac23b1736b4487ec81cf7c07ddd9bb46ae5b7818c2c3843d99d62fa75f3c9';
    private const BUCKET = 'https://attachments.example/team/2/';
    private const SIGNATURE = '?X-Amz-Signature=signature-secret';
    private const NEGOTIATE = 'answer the upload route from what PostHog holds';
    private const BUCKET_AUTH_ERROR = '<Error><Code>InvalidArgument</Code>'
        . '<Message>Only one auth mechanism allowed</Message></Error>';
    private const BUCKET_DIGEST_ERROR = '<?xml version="1.0" encoding="UTF-8"?><Error><Code>BadDigest</Code>'
        . '<Message>The SHA256 you specified did not match the calculated checksum.</Message></Error>';

    private static function uploadSlot(string $content): array
    {
        return self::signedSlot(hash('sha256', $content), strlen($content));
    }

    private static function signedSlot(string $sha256, int $size): array
    {
        return [
            'sha256' => $sha256,
            'status' => 'upload',
            'url' => self::BUCKET . $sha256 . self::SIGNATURE,
            'method' => 'PUT',
            'headers' => [
                'Content-Length' => (string) $size,
                'x-amz-checksum-sha256' => base64_encode((string) hex2bin($sha256)),
            ],
            'url_expires_at' => '2026-11-02T12:15:00Z',
        ];
    }

    private static function presentSlot(string $sha256): array
    {
        return ['sha256' => $sha256, 'status' => 'present', 'expires_at' => '2026-12-09T12:00:00Z'];
    }

    /** @return array{int, string, list<string>} */
    private static function slots(array ...$slots): array
    {
        return [200, json_encode(['files' => $slots]), []];
    }

    private static function sendWithFiles(array $attachments, array $email = []): array
    {
        return $email + [
            'to' => 'user@example.com',
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'text' => 'Thanks!',
            'attachments' => $attachments,
        ];
    }

    private static function invite(array $file = []): array
    {
        return $file + ['filename' => 'invite.ics', 'content' => self::INVITE];
    }

    public function testFilesAreHashedUploadedThenSentByReferenceWithCopies(): void
    {
        $this->stored[self::PNG_SHA256] = null;
        $this->reply(self::NEGOTIATE, [200, '', []], [202, '{"message_id":"msg_1"}', []]);

        $result = $this->emails(['migratedFrom' => 'resend'])->send([
            'to' => 'user@example.com',
            'template_key' => 'invite',
            'subject' => 'You are invited',
            'html' => '<img src="cid:logo">',
            'cc' => 'manager@example.com',
            'bcc' => ['audit@example.com', 'archive@example.com'],
            'attachments' => [
                self::invite(['content_type' => 'text/calendar']),
                ['filename' => 'logo.png', 'content' => self::PNG, 'content_id' => 'logo'],
            ],
        ]);

        $this->assertSame('msg_1', $result->getId());
        $this->assertSame(self::INVITE, $this->stored[self::INVITE_SHA256], 'storage holds the new file');
        $this->assertSame([self::INVITE_SHA256 => 1], $this->storageWrites, 'the file PostHog held went nowhere');
        $this->assertSame([[
            'template_key' => 'invite',
            'subject' => 'You are invited',
            'html' => '<img src="cid:logo">',
            'cc' => ['manager@example.com'],
            'bcc' => ['audit@example.com', 'archive@example.com'],
            'attachments' => [
                ['sha256' => self::INVITE_SHA256, 'filename' => 'invite.ics', 'content_type' => 'text/calendar'],
                ['sha256' => self::PNG_SHA256, 'filename' => 'logo.png', 'content_id' => 'logo'],
            ],
            'to' => 'user@example.com',
        ]], array_values($this->queued));
    }

    public function testTheSameFileTwiceIsUploadedOnceAndAttachedTwice(): void
    {
        $this->reply(self::slots(self::uploadSlot(self::INVITE)), [200, '', []]);

        $this->emails()->send(self::sendWithFiles([self::invite(), self::invite(['filename' => 'copy.ics'])]));

        $this->assertSame([self::INVITE_SHA256 => 1], $this->storageWrites);
        $this->assertSame(
            [
                ['sha256' => self::INVITE_SHA256, 'filename' => 'invite.ics'],
                ['sha256' => self::INVITE_SHA256, 'filename' => 'copy.ics'],
            ],
            array_values($this->queued)[0]['attachments']
        );
    }

    public function testARetriedSendDoesNotUploadAgain(): void
    {
        $this->reply(
            self::slots(self::uploadSlot(self::INVITE)),
            [200, '', []],
            [503, '{"code":"unavailable"}', []],
            [202, '{"message_id":"msg_1"}', []]
        );

        $result = $this->emails()->send(self::sendWithFiles([self::invite()]));

        $this->assertSame('msg_1', $result->getId());
        $this->assertSame([self::INVITE_SHA256 => 1], $this->storageWrites);
        $this->assertCount(1, $this->queued);
    }

    public function testANullContentTypeOrContentIdCountsAsLeftOut(): void
    {
        $this->reply(self::slots(self::presentSlot(self::INVITE_SHA256)));

        $this->emails()->send(self::sendWithFiles([self::invite(['content_type' => null, 'content_id' => null])]));

        $this->assertSame(
            [['sha256' => self::INVITE_SHA256, 'filename' => 'invite.ics']],
            array_values($this->queued)[0]['attachments']
        );
    }

    public static function bucketFailures(): array
    {
        return [
            'refused' => [
                [400, self::BUCKET_DIGEST_ERROR, []],
                400,
                'BadDigest: The SHA256 you specified did not match',
                'application_error',
            ],
            'expired' => [[403, '<Error><Code>AccessDenied</Code><Message>Request has expired</Message></Error>', []],
                403, 'AccessDenied: Request has expired', 'application_error'],
            'not XML' => [[501, 'not implemented', []], 501, 'HTTP 501', 'service_unavailable'],
            'unauthorized' => [[401, '<Error><Code>Unauthorized</Code><Message>No access</Message></Error>', []],
                401, 'Unauthorized: No access', 'application_error'],
        ];
    }

    /** @param array{int, string, list<string>} $failure */
    #[DataProvider('bucketFailures')]
    public function testAFailedUploadSendsNothingAndSaysWhatTheBucketAnswered(
        array $failure,
        int $status,
        string $answer,
        string $name
    ): void {
        $this->reply(
            self::slots(self::presentSlot(self::PNG_SHA256), self::uploadSlot(self::INVITE)),
            $failure
        );

        $error = $this->sendError(self::sendWithFiles([
            ['filename' => 'logo.png', 'content' => self::PNG],
            self::invite(),
        ]));

        $this->assertSame('attachment_upload_failed', $error->getErrorCode());
        $this->assertSame($name, $error->getErrorName());
        $this->assertSame($status, $error->getStatusCode());
        $this->assertSame('attachments__1__content', $error->getField());
        $this->assertStringContainsString($answer, $error->getMessage());
        $this->assertStringContainsString('invite.ics', $error->getMessage());
        $this->assertStringEndsNotWith('..', $error->getMessage());
        $this->assertStringNotContainsString('signature-secret', $error->getMessage() . $error->getFix());
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public static function retriedUploadFailures(): array
    {
        return [
            'network error' => [new EmailError('network_error', 'The request failed.')],
            'bucket slowing down' => [[503, '<Error><Code>SlowDown</Code><Message>Slow down</Message></Error>', []]],
            'storage internal error' => [
                [500, '<Error><Code>InternalError</Code><Message>Please try again.</Message></Error>', []],
            ],
            'bad gateway' => [[502, 'Bad Gateway', []]],
            'gateway timeout' => [[504, 'Gateway Timeout', []]],
            'storage throttling' => [
                [429, '<Error><Code>SlowDown</Code><Message>Reduce your rate</Message></Error>', []],
            ],
        ];
    }

    /** @param array{int, string, list<string>}|EmailError $failure */
    #[DataProvider('retriedUploadFailures')]
    public function testAnUploadThatFailsOnTheWayIsRetried($failure): void
    {
        $this->reply(self::slots(self::uploadSlot(self::INVITE)), $failure, [200, '', []]);

        $result = $this->emails()->send(self::sendWithFiles([self::invite()]));

        $this->assertSame('msg_1', $result->getId());
        $this->assertSame(self::INVITE, $this->stored[self::INVITE_SHA256]);
        $this->assertCount(1, $this->queued);
    }

    public function testStorageThrottlingThatOutlastsTheRetriesIsARateLimit(): void
    {
        $slowDown = [429, '<Error><Code>SlowDown</Code><Message>Reduce your rate</Message></Error>', []];
        $this->reply(self::slots(self::uploadSlot(self::INVITE)), $slowDown);

        $error = $this->sendError(self::sendWithFiles([self::invite()]), $this->emails(['maxRetries' => 0]));

        $this->assertSame('attachment_upload_failed', $error->getErrorCode());
        $this->assertSame('rate_limit_exceeded', $error->getErrorName());
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public function testAStorageRetryAfterOverThirtySecondsFailsAtOnce(): void
    {
        $slowDown = '<Error><Code>SlowDown</Code><Message>Slow down</Message></Error>';
        $this->reply(self::slots(self::uploadSlot(self::INVITE)), [503, $slowDown, ['Retry-After: 60']]);

        $error = $this->sendError(self::sendWithFiles([self::invite()]));

        $this->assertSame('attachment_upload_failed', $error->getErrorCode());
        $this->assertSame(60_000, $error->getRetryAfterMs());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued);
    }

    public static function shutdownsDuringTheUploads(): array
    {
        return ['after the upload request' => [1, 0], 'after an upload' => [2, 1], 'after the last upload' => [3, 2]];
    }

    #[DataProvider('shutdownsDuringTheUploads')]
    public function testAClientShutDownDuringTheUploadsSendsNothingMore(
        int $requestsBeforeTheShutdown,
        int $filesStored
    ): void {
        $emails = $this->emails(['isClosed' => fn(): bool => count($this->requests) >= $requestsBeforeTheShutdown]);
        $this->reply(
            self::slots(self::uploadSlot(self::INVITE), self::uploadSlot(self::PNG)),
            [200, '', []],
            [200, '', []]
        );

        $error = $this->sendError(
            self::sendWithFiles([self::invite(), ['filename' => 'logo.png', 'content' => self::PNG]]),
            $emails
        );

        $this->assertSame('client_closed', $error->getErrorCode());
        $this->assertCount($filesStored, $this->storageWrites);
        $this->assertSame([], $this->queued);
    }

    public function testAnUploadRefusalNamesTheAttachmentAndSendsNothing(): void
    {
        $this->reply([400, json_encode([
            'type' => 'invalid_request',
            'code' => 'message_too_large',
            'detail' => 'These files are too large for one email, so PostHog didn\'t prepare the uploads.',
            'attr' => 'files__1__size',
            'why' => 'An email can be at most 40 MB after Base64 encoding, about 29 MB of files.',
            'fix' => 'Send fewer or smaller files, or link to large files from the email body.',
        ]), []]);

        $error = $this->sendError(self::sendWithFiles([
            self::invite(),
            self::invite(['filename' => 'copy.ics']),
            ['filename' => 'logo.png', 'content' => self::PNG],
        ]));

        $this->assertSame('message_too_large', $error->getErrorCode());
        $this->assertSame('validation_error', $error->getErrorName());
        $this->assertSame('attachments__2__content', $error->getField());
        $this->assertSame('Send fewer or smaller files, or link to large files from the email body.', $error->getFix());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public function testBytesThatDoNotMatchTheSignedChecksumAreRefusedByStorageAndNothingIsSent(): void
    {
        $slot = self::uploadSlot(self::INVITE);
        $slot['headers']['x-amz-checksum-sha256'] = base64_encode(hash('sha256', self::PNG, true));
        $this->reply(self::slots($slot));

        $error = $this->sendError(self::sendWithFiles([self::invite()]));

        $this->assertSame('attachment_upload_failed', $error->getErrorCode());
        $this->assertSame(400, $error->getStatusCode());
        $this->assertStringContainsString('BadDigest', $error->getMessage());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued);
    }

    public function testTheDailyUploadLimitIsNotRetried(): void
    {
        $this->reply([429, '{"code":"upload_quota_exceeded","detail":"No more uploads today."}', []]);

        $error = $this->sendError(self::sendWithFiles([self::invite()]));

        $this->assertSame('upload_quota_exceeded', $error->getErrorCode());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public static function uploadRouteNotFound(): array
    {
        return [
            "PostHog's answer" => [
                '{"type":"invalid_request","code":"not_found","detail":"Endpoint not found.","attr":null}',
                'Endpoint not found.',
            ],
            'an answer without JSON' => ['<html>Not Found</html>', 'PostHog answered HTTP 404.'],
        ];
    }

    #[DataProvider('uploadRouteNotFound')]
    public function testAnUploadRouteNotFoundReportsPostHogsAnswerAndSendsNothing(string $answer, string $message): void
    {
        $this->reply([404, $answer, []]);

        $error = $this->sendError(self::sendWithFiles([self::invite()]));

        $this->assertSame('not_found', $error->getErrorCode());
        $this->assertSame('not_found', $error->getErrorName());
        $this->assertSame(404, $error->getStatusCode());
        $this->assertSame('attachments', $error->getField());
        $this->assertSame($message, $error->getMessage());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public function testAnUnavailableUploadRouteIsRetried(): void
    {
        $this->reply([503, '{"code":"delivery_unavailable"}', []], self::slots(self::presentSlot(self::INVITE_SHA256)));

        $result = $this->emails()->send(self::sendWithFiles([self::invite()]));

        $this->assertSame('msg_1', $result->getId());
        $this->assertCount(1, $this->queued);
    }

    public static function unusableUploadAnswers(): array
    {
        $slot = self::uploadSlot(self::INVITE);

        return [
            'no slot for the file' => [['files' => [self::presentSlot(self::PNG_SHA256)]]],
            'no files' => [[]],
            'no status' => [['files' => [['sha256' => self::INVITE_SHA256]]]],
            'an unknown status' => [['files' => [['status' => 'later'] + $slot]]],
            'a file URL' => [['files' => [['url' => 'file:///etc/passwd'] + $slot]]],
            'another method' => [['files' => [['method' => 'POST'] + $slot]]],
            'a header with a line break' => [['files' => [['headers' => ['X-A' => "a\r\nAuthorization: b"]] + $slot]]],
            'headers as a list' => [['files' => [['headers' => ['Content-Length: 32']] + $slot]]],
        ];
    }

    #[DataProvider('unusableUploadAnswers')]
    public function testAnUploadAnswerTheClientCannotFollowSendsNothing(array $answer): void
    {
        $this->reply([200, json_encode($answer), []]);
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $error = $this->sendError(self::sendWithFiles([self::invite()]));
        } finally {
            restore_error_handler();
        }

        $this->assertSame('api_error', $error->getErrorCode());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public function testAPlainHttpUploadUrlIsRefusedBeforeAnyUpload(): void
    {
        $plainUrl = 'http://attachments.example/team/2/' . self::INVITE_SHA256 . self::SIGNATURE;
        $this->reply(self::slots(['url' => $plainUrl] + self::uploadSlot(self::INVITE)));

        $error = $this->sendError(self::sendWithFiles([self::invite()]));

        $this->assertSame('api_error', $error->getErrorCode());
        $this->assertSame('attachments__0__content', $error->getField());
        $this->assertStringContainsString('invite.ics', $error->getMessage());
        $this->assertStringContainsString("Fix the file storage's URL", $error->getFix());
        $this->assertStringNotContainsString('attachments.example', $error->getMessage() . $error->getFix());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public function testAPlainHttpAppHostForLocalDevelopmentUploadsOverPlainHttp(): void
    {
        $plainUrl = 'http://localhost:8333/team/2/' . self::INVITE_SHA256 . self::SIGNATURE;
        $this->reply(self::slots(['url' => $plainUrl] + self::uploadSlot(self::INVITE)), [200, '', []]);

        $result = $this->emails(['appHost' => 'http://localhost:8010'])->send(self::sendWithFiles([self::invite()]));

        $this->assertSame('msg_1', $result->getId());
        $this->assertSame(self::INVITE, $this->stored[self::INVITE_SHA256]);
    }

    public static function subjectsAndTheLargestFileThatFits(): array
    {
        return [
            'a 12-byte subject adds 75' => ['Your receipt', 29_182_812],
            '42 ASCII bytes add 75' => [str_repeat('s', 42), 29_182_812],
            '43 ASCII bytes add 150' => [str_repeat('s', 43), 29_182_758],
            '21 two-byte characters add 75' => [str_repeat('é', 21), 29_182_812],
            '22 two-byte characters add 150' => [str_repeat('é', 22), 29_182_758],
        ];
    }

    #[DataProvider('subjectsAndTheLargestFileThatFits')]
    public function testTheLargestFileThatFitsBesideTheSubjectIsUploaded(string $subject, int $largest): void
    {
        $file = str_repeat('a', $largest);
        $this->reply(self::slots(self::presentSlot(hash('sha256', $file))));

        $result = $this->emails()->send(
            self::sendWithFiles([['filename' => 'big.pdf', 'content' => $file]], ['subject' => $subject])
        );

        $this->assertSame('msg_1', $result->getId());
    }

    #[DataProvider('subjectsAndTheLargestFileThatFits')]
    public function testOneByteMoreThanFitsBesideTheSubjectIsRefused(string $subject, int $largest): void
    {
        $file = str_repeat('a', $largest + 1);

        $error = $this->sendError(
            self::sendWithFiles([['filename' => 'big.pdf', 'content' => $file]], ['subject' => $subject])
        );

        $this->assertSame('message_too_large', $error->getErrorCode());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public static function messagesTooLarge(): array
    {
        return [
            'a body that leaves no room' => [[str_repeat('a', 29_000_000)], ['text' => str_repeat('b', 200_000)]],
            'files that only fit alone' => [[str_repeat('a', 15_000_000), str_repeat('b', 15_000_000)], []],
            'an HTML body that fits once but not again as its derived text' => [
                [str_repeat('a', 29_000_000)],
                ['html' => str_repeat('h', 100_000), 'text' => ''],
            ],
        ];
    }

    #[DataProvider('messagesTooLarge')]
    public function testAMessageOverFortyMegabytesIsRefusedBeforeAnyRequest(array $contents, array $email): void
    {
        $files = array_map(
            static fn(string $content): array => ['filename' => 'f.pdf', 'content' => $content],
            $contents
        );

        $error = $this->sendError(self::sendWithFiles($files, $email));

        $this->assertSame('message_too_large', $error->getErrorCode());
        $this->assertSame('validation_error', $error->getErrorName());
        $this->assertSame('attachments', $error->getField());
        $this->assertNull($error->getStatusCode());
        $this->assertStringContainsString('40 MB', $error->getMessage());
        $this->assertStringContainsString('about 29 MB of files', $error->getWhy());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public function testMoreThanTenFilesAreRefusedBeforeAnyRequest(): void
    {
        $error = $this->sendError(self::sendWithFiles(array_fill(0, 11, self::invite())));

        $this->assertSame('too_many_attachments', $error->getErrorCode());
        $this->assertSame('validation_error', $error->getErrorName());
        $this->assertSame('attachments', $error->getField());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued, 'no email was sent');
    }

    public function testCodeSendPassesHeadersAndTagsAsJsonObjects(): void
    {
        $this->emails()->send([
            'to' => 'user@example.com',
            'template_key' => 'order-shipped',
            'subject' => 'Your order shipped',
            'text' => 'On its way',
            'headers' => ['X-Entity-Ref-ID' => 'order-1234'],
            'tags' => ['plan' => 'pro', 'flow' => 'order-shipped'],
        ]);

        $this->assertSame(
            '{"template_key":"order-shipped","subject":"Your order shipped","text":"On its way",'
                . '"headers":{"X-Entity-Ref-ID":"order-1234"},"tags":{"plan":"pro","flow":"order-shipped"},'
                . '"to":"user@example.com"}',
            $this->requests[0]['body']
        );
    }

    public function testEmptyCopyAttachmentHeaderAndTagListsAreLeftOut(): void
    {
        $this->emails()->send([
            'to' => 'user@example.com',
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'text' => 'Thanks!',
            'cc' => [],
            'bcc' => [],
            'attachments' => [],
            'headers' => [],
            'tags' => [],
        ]);

        $this->assertSame([
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'text' => 'Thanks!',
            'to' => 'user@example.com',
        ], $this->body());
    }

    public function testAGeneratedIdempotencyKeyIsAUuidV4ReusedOnEveryAttempt(): void
    {
        $this->reply([503, '{"code":"unavailable"}', []], [202, '{"message_id":"msg_1"}', []]);

        $this->emails()->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertCount(2, $this->requests);
        $key = $this->header('Idempotency-Key');
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $key
        );
        $this->assertSame($key, $this->header('Idempotency-Key', 1));
        $this->assertSame($this->requests[0]['body'], $this->requests[1]['body']);
    }

    public function testMigratedFromIsSentOnEveryRequest(): void
    {
        $emails = $this->emails(['migratedFrom' => 'resend']);
        $this->reply([202, '{"message_id":"msg_1"}', []], [404, '{"code":"not_found"}', []]);

        $emails->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);
        $this->getError(self::MESSAGE_ID, $emails);

        $this->assertSame('resend', $this->header('X-PostHog-Migrated-From'));
        $this->assertSame('resend', $this->header('X-PostHog-Migrated-From', 1));
    }

    public function testAReplayAndWarningsComeBackAndWarningsAreLogged(): void
    {
        global $errorMessages;
        $this->reply([202, json_encode([
            'message_id' => 'msg_1',
            'replayed' => true,
            'warnings' => [
                ['code' => 'unverified_link', 'detail' => 'A link points to an unknown domain.', 'fix' => 'Check it.'],
                'not a warning',
                ['code' => "odd\ncode", 'detail' => "Two\nlines\\"],
            ],
        ]), []]);

        $result = $this->emails()->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertTrue($result->isReplayed());
        $this->assertCount(2, $result->getWarnings());
        $warning = $result->getWarnings()[0];
        $this->assertSame('unverified_link', $warning->getCode());
        $this->assertSame('A link points to an unknown domain.', $warning->getMessage());
        $this->assertSame('Check it.', $warning->getFix());
        $this->assertSame(
            [
                '[PostHog][Emails] Email warning unverified_link: A link points to an unknown domain.',
                '[PostHog][Emails] Email warning odd\\ncode: Two\\nlines\\\\',
            ],
            $errorMessages
        );
    }

    public static function argumentErrors(): array
    {
        $template = ['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID];
        $code = ['to' => 'user@example.com', 'template_key' => 'welcome', 'subject' => 'Hi', 'html' => '<p>Hi</p>'];

        return [
            'no form' => [['to' => 'user@example.com'], 'invalid_form', null],
            'both forms' => [$template + ['template_key' => 'welcome'], 'invalid_form', null],
            'no recipient' => [['template_id' => self::TEMPLATE_ID], 'invalid_recipient', 'to'],
            'blank recipient' => [['to' => ' '] + $template, 'invalid_recipient', 'to'],
            'list of recipients' => [['to' => ['a@example.com']] + $template, 'invalid_recipient', 'to'],
            'empty distinct ID' => [$template + ['distinct_id' => ''], 'invalid_distinct_id', 'distinct_id'],
            'integer distinct ID' => [$template + ['distinct_id' => 42], 'invalid_distinct_id', 'distinct_id'],
            'template ID not a UUID' => [
                ['template_id' => 'welcome'] + $template,
                'invalid_template_id',
                'template_id',
            ],
            'UUID with a trailing newline' => [
                ['template_id' => self::TEMPLATE_ID . "\n"] + $template,
                'invalid_template_id',
                'template_id',
            ],
            'template data as a list' => [
                $template + ['template_data' => ['Ada']],
                'invalid_template_data',
                'template_data',
            ],
            'template data as a string' => [
                $template + ['template_data' => 'Ada'],
                'invalid_template_data',
                'template_data',
            ],
            'subject with a template' => [$template + ['subject' => 'Hi'], 'invalid_form', 'subject'],
            'capture_engagement with a template' => [
                $template + ['capture_engagement' => false],
                'invalid_form',
                'capture_engagement',
            ],
            'tracking with a template' => [$template + ['tracking' => false], 'invalid_form', 'tracking'],
            'sensitive with a template' => [$template + ['sensitive' => true], 'invalid_form', 'sensitive'],
            'unknown option' => [$template + ['metadata' => ['a' => 'b']], 'invalid_form', 'metadata'],
            'headers with a template' => [
                $template + ['headers' => ['X-Entity-Ref-ID' => 'order-1234']],
                'invalid_form',
                'headers',
            ],
            'tags with a template' => [$template + ['tags' => ['plan' => 'pro']], 'invalid_form', 'tags'],
            'cc with a template' => [$template + ['cc' => 'boss@example.com'], 'invalid_form', 'cc'],
            'bcc with a template' => [$template + ['bcc' => ['boss@example.com']], 'invalid_form', 'bcc'],
            'attachments with a template' => [
                $template + ['attachments' => [['filename' => 'a.txt', 'content' => 'hi']]],
                'invalid_form',
                'attachments',
            ],
            'template_data with code' => [$code + ['template_data' => ['a' => 1]], 'invalid_form', 'template_data'],
            'bad template key' => [['template_key' => 'pass word'] + $code, 'invalid_template_key', 'template_key'],
            'template key too long' => [
                ['template_key' => str_repeat('a', 401)] + $code,
                'invalid_template_key',
                'template_key',
            ],
            'no subject' => [array_diff_key($code, ['subject' => 0]), 'invalid_form', 'subject'],
            'empty subject' => [['subject' => ''] + $code, 'invalid_form', 'subject'],
            'no html or text' => [array_diff_key($code, ['html' => 0]), 'invalid_form', 'html'],
            'empty html and text' => [['html' => ''] + $code + ['text' => ''], 'invalid_form', 'html'],
            'html not a string' => [['html' => ['<p>']] + $code, 'invalid_form', 'html'],
            'empty from' => [$code + ['from' => ''], 'invalid_form', 'from'],
            'blank reply_to' => [$code + ['reply_to' => ['a@example.com', ' ']], 'invalid_form', 'reply_to'],
            'blank cc' => [$code + ['cc' => ' '], 'invalid_form', 'cc'],
            'bcc not text' => [$code + ['bcc' => [123]], 'invalid_form', 'bcc'],
            'cc as a map' => [$code + ['cc' => ['boss' => 'boss@example.com']], 'invalid_form', 'cc'],
            'capture_engagement not a bool' => [
                $code + ['capture_engagement' => 'no'],
                'invalid_form',
                'capture_engagement',
            ],
            'tracking not a bool or an array' => [$code + ['tracking' => 'no'], 'invalid_form', 'tracking'],
            'tracking a list' => [$code + ['tracking' => [true]], 'invalid_form', 'tracking'],
            'tracking kind not a bool' => [$code + ['tracking' => ['clicks' => 'yes']], 'invalid_form', 'tracking'],
            'sensitive not a bool' => [$code + ['sensitive' => 'yes'], 'invalid_form', 'sensitive'],
            'headers as a string' => [$code + ['headers' => 'X-Entity-Ref-ID: order-1234'], 'invalid_form', 'headers'],
            'headers as a list' => [$code + ['headers' => ['X-Entity-Ref-ID: order-1234']], 'invalid_form', 'headers'],
            'tags as a string' => [$code + ['tags' => 'plan=pro'], 'invalid_form', 'tags'],
            'tags as a list' => [$code + ['tags' => ['plan=pro']], 'invalid_form', 'tags'],
            'idempotency key with a space' => [
                $template + ['idempotency_key' => 'welcome user'],
                'invalid_idempotency_key',
                'idempotency_key',
            ],
            'idempotency key too long' => [
                $template + ['idempotency_key' => str_repeat('k', 256)],
                'invalid_idempotency_key',
                'idempotency_key',
            ],
            'negative max_retries' => [$template + ['max_retries' => -1], 'invalid_max_retries', 'max_retries'],
            'max_retries as a string' => [$template + ['max_retries' => '1'], 'invalid_max_retries', 'max_retries'],
            'html with invalid UTF-8' => [['html' => "\xB1\x31"] + $code, 'invalid_form', null],
        ];
    }

    #[DataProvider('argumentErrors')]
    public function testAFailedArgumentCheckSendsNothing(array $email, string $code, ?string $field): void
    {
        $error = $this->sendError($email);

        $this->assertSame($code, $error->getErrorCode());
        $this->assertSame('validation_error', $error->getErrorName());
        $this->assertSame($field, $error->getField());
        $this->assertNull($error->getStatusCode());
        $this->assertSame([], $this->requests);
    }

    public static function attachmentErrors(): array
    {
        $file = ['filename' => 'a.txt', 'content' => self::SECRET_CONTENT];

        return [
            'one file, not a list' => [$file, 'attachments'],
            'content, not a list' => [self::SECRET_CONTENT, 'attachments'],
            'file not an array' => [[self::SECRET_CONTENT], 'attachments__0'],
            'file as a list' => [[['a.txt', self::SECRET_CONTENT]], 'attachments__0'],
            'no content' => [[['filename' => 'a.txt']], 'attachments__0__content'],
            'content as a list of bytes' => [
                [['filename' => 'a.txt', 'content' => array_map('ord', str_split(self::SECRET_CONTENT))]],
                'attachments__0__content',
            ],
            'no filename' => [[['content' => self::SECRET_CONTENT]], 'attachments__0__filename'],
            'empty content' => [[['filename' => 'a.txt', 'content' => '']], 'attachments__0__content'],
            'filename not text' => [[['filename' => 1] + $file], 'attachments__0__filename'],
            'path' => [[$file + ['path' => '/tmp/a.txt']], 'attachments__0__path'],
            'unknown field' => [[$file + ['contentType' => 'text/plain']], 'attachments__0__contentType'],
            'second file with content_type not text' => [
                [$file, $file + ['content_type' => 1]],
                'attachments__1__content_type',
            ],
            'content_id not text' => [[$file + ['content_id' => ['logo']]], 'attachments__0__content_id'],
            'filename not UTF-8' => [[['filename' => "Rechnung_M\xE4rz.pdf"] + $file], 'attachments__0__filename'],
            'content_type not UTF-8' => [[$file + ['content_type' => "text/pl\xE4in"]], 'attachments__0__content_type'],
            'content_id not UTF-8' => [[$file + ['content_id' => "l\xF6go"]], 'attachments__0__content_id'],
        ];
    }

    public static function invalidOptionsBesideFiles(): array
    {
        return [
            'sensitive not a bool' => [['sensitive' => 'yes'], 'sensitive'],
            'tracking not a bool or array' => [['tracking' => 'off'], 'tracking'],
        ];
    }

    #[DataProvider('invalidOptionsBesideFiles')]
    public function testAnInvalidOptionOnASendWithFilesUploadsNothing(array $option, string $field): void
    {
        $this->reply(self::NEGOTIATE, [200, '', []], [202, '{"message_id":"msg_1"}', []]);

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_key' => 'invite',
            'subject' => 'You are invited',
            'text' => 'See you there',
            'attachments' => [['filename' => 'invite.ics', 'content' => self::INVITE]],
        ] + $option);

        $this->assertSame('invalid_form', $error->getErrorCode());
        $this->assertSame($field, $error->getField());
        $this->assertSame([], $this->storageWrites, 'no file was uploaded');
        $this->assertSame([], $this->queued, 'nothing was sent');
    }

    #[DataProvider('attachmentErrors')]
    public function testAnAttachmentTheClientCannotSendIsRefusedWithoutRepeatingItsContent(
        mixed $attachments,
        string $field
    ): void {
        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'text' => 'Thanks!',
            'attachments' => $attachments,
        ]);

        $this->assertSame('invalid_attachment', $error->getErrorCode());
        $this->assertSame('validation_error', $error->getErrorName());
        $this->assertSame($field, $error->getField());
        $this->assertStringNotContainsString(self::SECRET_CONTENT, $error->getMessage() . $error->getFix());
        $this->assertSame([], $this->storageWrites);
        $this->assertSame([], $this->queued);
    }

    public function testAnOptionOfTheOtherFormSaysHowToSendIt(): void
    {
        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'html' => '<p>Hi</p>',
        ]);

        $this->assertSame("A send with template_id doesn't take html, so no email was sent.", $error->getMessage());
        $this->assertSame('Remove html, or send content from your code with template_key.', $error->getFix());
        $this->assertNotNull($error->getWhy());
    }

    public static function setupErrors(): array
    {
        return [
            'disabled client' => [['isDisabled' => static fn(): bool => true], 'client_disabled', 'application_error'],
            'shut down client' => [['isClosed' => static fn(): bool => true], 'client_closed', 'application_error'],
            'no secret key' => [['secretKey' => ' '], 'missing_secret_key', 'missing_api_key'],
            'custom host' => [['host' => 'https://proxy.example.com'], 'missing_app_host', 'application_error'],
        ];
    }

    #[DataProvider('setupErrors')]
    public function testASetupErrorSendsAndReadsNothing(array $config, string $code, string $name): void
    {
        $emails = $this->emails($config);

        $sendError = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID], $emails);
        $getError = $this->getError(self::MESSAGE_ID, $emails);

        $this->assertSame($code, $sendError->getErrorCode());
        $this->assertSame($name, $sendError->getErrorName());
        $this->assertSame($code, $getError->getErrorCode());
        $this->assertSame([], $this->requests);
    }

    public function testTheSecretKeyNeverReachesAnErrorMessage(): void
    {
        $this->reply([401, '{"code":"authentication_failed","detail":"Invalid key."}', []]);

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame('missing_api_key', $error->getErrorName());
        $this->assertStringNotContainsString('phs_secret', $error->getMessage());
    }

    public static function hosts(): array
    {
        return [
            'US ingestion host' => ['us.i.posthog.com', null, 'https://us.posthog.com'],
            'EU ingestion host with scheme' => ['https://eu.i.posthog.com/', null, 'https://eu.posthog.com'],
            'EU app host' => ['eu.posthog.com', null, 'https://eu.posthog.com'],
            'legacy app host' => ['https://app.posthog.com', null, 'https://us.posthog.com'],
            'app host wins over a custom host' => [
                'proxy.example.com',
                'https://posthog.example.com/',
                'https://posthog.example.com',
            ],
            'app host without a scheme' => ['proxy.example.com', 'posthog.example.com', 'https://posthog.example.com'],
            'http app host' => ['proxy.example.com', 'http://localhost:8010', 'http://localhost:8010'],
            'cloud ingestion host as app host' => [
                'proxy.example.com',
                'https://eu.i.posthog.com',
                'https://eu.posthog.com',
            ],
        ];
    }

    #[DataProvider('hosts')]
    public function testRequestsGoToTheAppHost(string $host, ?string $appHost, string $expected): void
    {
        $this->emails(['host' => $host, 'appHost' => $appHost])
            ->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame($expected . '/api/messaging/send/email/', $this->requests[0]['url']);
    }

    public static function responseErrors(): array
    {
        return [
            '400' => [400, 'invalid_recipient', 'validation_error'],
            '401' => [401, 'authentication_failed', 'missing_api_key'],
            '403' => [403, 'permission_denied', 'invalid_permission'],
            '404' => [404, 'not_found', 'not_found'],
            '409 template outdated' => [409, 'template_outdated', 'validation_error'],
            '409 in flight' => [409, 'idempotency_key_in_flight', 'concurrent_idempotent_requests'],
            '422 suppressed' => [422, 'recipient_suppressed', 'validation_error'],
            '422 key reused' => [422, 'idempotency_key_reused', 'invalid_idempotent_request'],
            '429 throttled' => [429, 'throttled', 'rate_limit_exceeded'],
            '429 quota' => [429, 'quota_limited', 'monthly_quota_exceeded'],
            '503' => [503, 'unavailable', 'service_unavailable'],
            '500' => [500, 'server_error', 'application_error'],
        ];
    }

    #[DataProvider('responseErrors')]
    public function testAnErrorKeepsPostHogsCodeAndFields(int $status, string $code, string $name): void
    {
        $body = json_encode([
            'type' => 'validation_error',
            'code' => $code,
            'detail' => 'Nope.',
            'attr' => 'to',
            'why' => 'Because.',
            'fix' => 'Do this.',
            'docs_url' => 'https://posthog.com/docs/x',
        ]);
        $this->reply(...array_fill(0, 3, [$status, $body, ['HTTP/1.1 ' . $status . ' X', 'Retry-After: 2']]));

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID, 'max_retries' => 0]);

        $this->assertSame($code, $error->getErrorCode());
        $this->assertSame($name, $error->getErrorName());
        $this->assertSame('Nope.', $error->getMessage());
        $this->assertSame($status, $error->getStatusCode());
        $this->assertSame('to', $error->getField());
        $this->assertSame('Because.', $error->getWhy());
        $this->assertSame('Do this.', $error->getFix());
        $this->assertSame('https://posthog.com/docs/x', $error->getDocsUrl());
        $this->assertSame(2000, $error->getRetryAfterMs());
    }

    public function testAnAnswerWithoutACodeTakesTheNameOfItsStatus(): void
    {
        $this->reply(...array_fill(0, 3, [503, '<html>Service Unavailable</html>', []]));

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame('api_error', $error->getErrorCode());
        $this->assertSame('service_unavailable', $error->getErrorName());
        $this->assertSame('PostHog answered HTTP 503.', $error->getMessage());
        $this->assertCount(3, $this->requests, 'a 503 without a code is retried');
    }

    public function testAnAcceptanceWithoutAMessageIdIsAnErrorAndNotRetried(): void
    {
        $this->reply([202, '{}', []]);

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame('api_error', $error->getErrorCode());
        $this->assertSame(202, $error->getStatusCode());
        $this->assertCount(1, $this->requests);
    }

    public static function retriedFailures(): array
    {
        return [
            'network error' => [new EmailError('network_error', 'The request to PostHog failed.')],
            '409 in flight' => [[409, '{"code":"idempotency_key_in_flight"}', []]],
            '429 throttled' => [[429, '{"code":"throttled"}', []]],
            '503' => [[503, '{"code":"unavailable"}', []]],
        ];
    }

    /** @param array{int, string, list<string>}|EmailError $failure */
    #[DataProvider('retriedFailures')]
    public function testATransientFailureIsRetriedTwiceByDefault($failure): void
    {
        $this->reply($failure, $failure, $failure);
        $start = $this->clock->now();

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertCount(3, $this->requests);
        $waitedMs = self::msBetween($start, $this->clock->now());
        $this->assertGreaterThanOrEqual(800 + 1600, $waitedMs);
        $this->assertLessThanOrEqual(1200 + 2400, $waitedMs);
        $this->assertSame(
            $failure instanceof EmailError ? 'network_error' : json_decode($failure[1], true)['code'],
            $error->getErrorCode()
        );
    }

    public static function failuresNotRetried(): array
    {
        return [
            '400' => [400, 'invalid_recipient'],
            '404' => [404, 'not_found'],
            '409 other' => [409, 'template_outdated'],
            '422' => [422, 'recipient_suppressed'],
            '429 quota' => [429, 'quota_limited'],
            '500' => [500, 'server_error'],
        ];
    }

    #[DataProvider('failuresNotRetried')]
    public function testAFailureThatWaitingDoesNotFixIsNotRetried(int $status, string $code): void
    {
        $this->reply([$status, json_encode(['code' => $code]), []]);

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame($code, $error->getErrorCode());
        $this->assertCount(1, $this->requests);
    }

    public function testASendCanTurnRetriesOff(): void
    {
        $this->reply([503, '{"code":"unavailable"}', []], [202, '{"message_id":"msg_1"}', []]);

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID, 'max_retries' => 0]);

        $this->assertSame('unavailable', $error->getErrorCode());
        $this->assertCount(1, $this->requests);
    }

    public function testTheClientRetryLimitApplies(): void
    {
        $this->reply(...array_fill(0, 5, [503, '{"code":"unavailable"}', []]));

        $emails = $this->emails(['maxRetries' => 4]);

        $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID], $emails);

        $this->assertCount(5, $this->requests);
    }

    public function testAClientShutDownDuringTheRequestDoesNotWaitToRetry(): void
    {
        $closedOnceTheFirstAttemptIsInFlight = fn(): bool => $this->requests !== [];
        $emails = $this->emails(['isClosed' => $closedOnceTheFirstAttemptIsInFlight]);
        $this->reply([429, '{"code":"throttled"}', ['Retry-After: 30']], [202, '{"message_id":"msg_1"}', []]);
        $start = $this->clock->now();

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID], $emails);

        $this->assertSame('throttled', $error->getErrorCode());
        $this->assertCount(1, $this->requests);
        $this->assertSame(0, self::msBetween($start, $this->clock->now()));
    }

    public function testAClientShutDownByASignalDuringTheRetryWaitSendsNothingMore(): void
    {
        $closed = false;
        $emails = $this->emails(['isClosed' => function () use (&$closed): bool {
            return $closed;
        }]);
        $shutDownBySignal = function () use (&$closed): void {
            $closed = true;
        };

        Clock::set(new InterruptedClock($this->clock, 0.5, $shutDownBySignal));
        $this->reply([503, '{"code":"unavailable"}', ['Retry-After: 2']], [202, '{"message_id":"msg_1"}', []]);
        $sendError = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID], $emails);
        $sendRequests = count($this->requests);

        $closed = false;
        Clock::set(new InterruptedClock($this->clock, 0.5, $shutDownBySignal));
        $this->reply([503, '{"code":"unavailable"}', ['Retry-After: 2']], [200, '{}', []]);
        $this->requests = [];
        $getError = $this->getError(self::MESSAGE_ID, $emails);

        $this->assertSame('unavailable', $sendError->getErrorCode());
        $this->assertSame(1, $sendRequests);
        $this->assertSame('unavailable', $getError->getErrorCode());
        $this->assertCount(1, $this->requests);
    }

    public function testASignalDoesNotCutTheRetryWaitShort(): void
    {
        Clock::set(new InterruptedClock($this->clock, 1, static function (): void {
        }));
        $this->reply([429, '{"code":"throttled"}', ['Retry-After: 3']], [202, '{"message_id":"msg_1"}', []]);

        $result = $this->emails()->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame('msg_1', $result->getId());
        $this->assertCount(2, $this->requests);
        $this->assertSame(3000, self::msBetween($this->requests[0]['at'], $this->requests[1]['at']));
    }

    public function testALongerRetryAfterIsWaitedFor(): void
    {
        $this->reply([429, '{"code":"throttled"}', ['Retry-After: 7']], [202, '{"message_id":"msg_1"}', []]);
        $start = $this->clock->now();

        $this->emails()->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame(7000, self::msBetween($start, $this->clock->now()));
        $this->assertCount(2, $this->requests);
    }

    public static function defaultTimezones(): array
    {
        return [['UTC'], ['Asia/Tokyo'], ['America/Los_Angeles']];
    }

    #[DataProvider('defaultTimezones')]
    public function testARetryAfterAsAnHttpDateIsWaitedForInAnyDefaultTimezone(string $timezone): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set($timezone);
        try {
            $at = gmdate('D, d M Y H:i:s \G\M\T', $this->clock->now()->getTimestamp() + 10);
            $this->reply([503, '{"code":"unavailable"}', ['retry-after: ' . $at]], [202, '{"message_id":"msg_1"}', []]);
            $start = $this->clock->now();

            $this->emails()->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

            $this->assertSame(10000, self::msBetween($start, $this->clock->now()));
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function testARetryAfterOverThirtySecondsFailsAtOnce(): void
    {
        $this->reply([429, '{"code":"throttled"}', ['Retry-After: 60']]);
        $start = $this->clock->now();

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame('throttled', $error->getErrorCode());
        $this->assertSame(60000, $error->getRetryAfterMs());
        $this->assertCount(1, $this->requests);
        $this->assertEquals($start, $this->clock->now());
    }

    public static function hugeRetryAfters(): array
    {
        return [
            'seconds' => ['9223372036854776'],
            'seconds past the float range' => [str_repeat('9', 309)],
            'an HTTP date' => ['Fri, 31 Dec 9999 23:59:59 GMT'],
        ];
    }

    #[DataProvider('hugeRetryAfters')]
    public function testAHugeRetryAfterFailsAtOnceWithoutOverflowing(string $retryAfter): void
    {
        $this->reply([429, '{"code":"throttled"}', ["Retry-After: $retryAfter"]]);

        $error = $this->sendError(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame('throttled', $error->getErrorCode());
        $aYearOrWhatA32BitIntHoldsInMs = PHP_INT_SIZE === 8 ? 31_536_000_000 : 2_147_483_000;
        $this->assertSame($aYearOrWhatA32BitIntHoldsInMs, $error->getRetryAfterMs());
        $this->assertCount(1, $this->requests);
    }

    public function testGetReadsTheStatus(): void
    {
        $this->reply([200, json_encode([
            'id' => self::MESSAGE_ID,
            'status' => 'bounced',
            'created_at' => '2026-10-28T16:27:44.364000Z',
            'status_at' => '2026-10-28T16:30:02.100000Z',
            'reason' => 'hard',
        ]), []]);

        $status = $this->emails()->get(strtoupper(self::MESSAGE_ID));

        $this->assertSame('GET', $this->requests[0]['method']);
        $this->assertSame(
            'https://us.posthog.com/api/messaging/emails/' . self::MESSAGE_ID . '/',
            $this->requests[0]['url']
        );
        $this->assertNull($this->requests[0]['body']);
        $this->assertNull($this->header('Idempotency-Key'));
        $this->assertNull($this->header('Content-Type'));
        $this->assertSame('Bearer phs_secret', $this->header('Authorization'));
        $this->assertSame(self::MESSAGE_ID, $status->getId());
        $this->assertSame('bounced', $status->getStatus());
        $this->assertSame('hard', $status->getReason());
        $this->assertSame('2026-10-28T16:27:44.364+00:00', $status->getCreatedAt()->format('Y-m-d\TH:i:s.vP'));
        $this->assertSame('2026-10-28T16:30:02.100+00:00', $status->getStatusAt()->format('Y-m-d\TH:i:s.vP'));
    }

    public static function statusesPassedThrough(): array
    {
        return [
            'a scheduled email' => ['scheduled'],
            'a status this SDK does not know yet' => ['archived'],
        ];
    }

    #[DataProvider('statusesPassedThrough')]
    public function testGetPassesTheStatusThrough(string $deliveryStatus): void
    {
        $this->reply([200, json_encode([
            'id' => self::MESSAGE_ID,
            'status' => $deliveryStatus,
            'created_at' => '2026-10-28T16:27:44Z',
            'status_at' => '2026-10-28T16:27:44+00:00',
        ]), []]);

        $status = $this->emails()->get(self::MESSAGE_ID);

        $this->assertSame($deliveryStatus, $status->getStatus());
        $this->assertNull($status->getReason());
    }

    public static function incompleteStatuses(): array
    {
        $record = [
            'id' => self::MESSAGE_ID,
            'status' => 'sent',
            'created_at' => '2026-10-28T16:27:44Z',
            'status_at' => '2026-10-28T16:27:44Z',
        ];

        return [
            'no id' => [array_diff_key($record, ['id' => 0])],
            'no status' => [array_diff_key($record, ['status' => 0])],
            'no created_at' => [array_diff_key($record, ['created_at' => 0])],
            'status_at not a time' => [['status_at' => 'tomorrow'] + $record],
        ];
    }

    #[DataProvider('incompleteStatuses')]
    public function testGetRefusesAnIncompleteStatus(array $record): void
    {
        $this->reply([200, json_encode($record), []]);

        $error = $this->getError(self::MESSAGE_ID);

        $this->assertSame('api_error', $error->getErrorCode());
        $this->assertSame(200, $error->getStatusCode());
    }

    public function testGetDoesNotRetryAnUnknownId(): void
    {
        $this->reply([404, '{"code":"not_found","detail":"No email with this ID."}', []]);

        $error = $this->getError(self::MESSAGE_ID);

        $this->assertSame('not_found', $error->getErrorCode());
        $this->assertCount(1, $this->requests);
    }

    public function testGetRetriesAnUnavailableService(): void
    {
        $this->reply([503, '{"code":"unavailable"}', []], [200, json_encode([
            'id' => self::MESSAGE_ID,
            'status' => 'sent',
            'created_at' => '2026-10-28T16:27:44Z',
            'status_at' => '2026-10-28T16:27:44Z',
        ]), []]);

        $this->assertSame('sent', $this->emails()->get(self::MESSAGE_ID)->getStatus());
        $this->assertCount(2, $this->requests);
    }

    public function testGetRefusesAnIdThatIsNotAMessageId(): void
    {
        $error = $this->getError('msg_1');

        $this->assertSame('invalid_message_id', $error->getErrorCode());
        $this->assertSame('validation_error', $error->getErrorName());
        $this->assertSame([], $this->requests);
    }

    private static function scheduledReply(string $scheduledAt): array
    {
        return [202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'status' => 'scheduled',
            'scheduled_at' => $scheduledAt,
        ]), []];
    }

    public static function scheduledForms(): array
    {
        return [
            'template form' => [['template_id' => self::TEMPLATE_ID]],
            'code form' => [['template_key' => 'reminder', 'subject' => 'Soon', 'html' => '<p>Soon</p>']],
        ];
    }

    #[DataProvider('scheduledForms')]
    public function testAScheduledSendSendsTheTimeAndReturnsTheConfirmedSchedule(array $form): void
    {
        $this->reply(self::scheduledReply('2026-11-03T09:00:00.000Z'));

        $result = $this->emails()->send(['to' => 'user@example.com', 'scheduled_at' => '2026-11-03T09:00:00Z'] + $form);

        $this->assertSame('2026-11-03T09:00:00.000Z', $this->body()['scheduled_at']);
        $this->assertSame(self::MESSAGE_ID, $result->getId());
        $this->assertSame('scheduled', $result->getStatus());
        $this->assertSame('2026-11-03T09:00:00.000+00:00', $result->getScheduledAt()?->format('Y-m-d\TH:i:s.vP'));
    }

    public function testASendWithoutScheduledAtIsQueuedAndSendsNoTime(): void
    {
        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => null,
        ]);

        $this->assertArrayNotHasKey('scheduled_at', $this->body());
        $this->assertSame('queued', $result->getStatus());
        $this->assertNull($result->getScheduledAt());
    }

    public static function scheduledTimes(): array
    {
        return [
            'UTC string' => ['2026-11-03T09:00:00Z', '2026-11-03T09:00:00.000Z'],
            'string with another offset' => ['2026-11-03T10:30:00+01:30', '2026-11-03T09:00:00.000Z'],
            'string without seconds' => ['2026-11-03T09:00Z', '2026-11-03T09:00:00.000Z'],
            'string to the millisecond' => ['2026-11-03T09:00:00.123Z', '2026-11-03T09:00:00.123Z'],
            'string with zeros past the millisecond' => ['2026-11-03T09:00:00.123000Z', '2026-11-03T09:00:00.123Z'],
            'string with nanoseconds rounds up' => ['2026-11-03T09:00:00.123000001Z', '2026-11-03T09:00:00.124Z'],
            'string rounds up into the next day' => ['2026-11-02T23:59:59.9995Z', '2026-11-03T00:00:00.000Z'],
            'DateTimeImmutable in UTC' => [
                new DateTimeImmutable('2026-11-03T09:00:00', new DateTimeZone('UTC')),
                '2026-11-03T09:00:00.000Z',
            ],
            'DateTime in another zone' => [
                new DateTime('2026-11-03T10:00:00', new DateTimeZone('Europe/Berlin')),
                '2026-11-03T09:00:00.000Z',
            ],
            'DateTimeImmutable with microseconds rounds up' => [
                new DateTimeImmutable('2026-11-03T09:00:00.123456+00:00'),
                '2026-11-03T09:00:00.124Z',
            ],
            'DateTimeImmutable with whole milliseconds' => [
                new DateTimeImmutable('2026-11-03T09:00:00.123000+00:00'),
                '2026-11-03T09:00:00.123Z',
            ],
        ];
    }

    #[DataProvider('scheduledTimes')]
    public function testScheduledAtIsSentInUtcRoundedUpToTheMillisecond($scheduledAt, string $sent): void
    {
        $this->reply(self::scheduledReply($sent));

        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => $scheduledAt,
        ]);

        $this->assertSame($sent, $this->body()['scheduled_at']);
        $this->assertSame('scheduled', $result->getStatus());
    }

    public function testARetriedScheduledSendSendsTheSameTime(): void
    {
        $this->reply([503, '{"code":"unavailable"}', []], self::scheduledReply('2026-11-03T09:00:00.124Z'));

        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => new DateTimeImmutable('2026-11-03T09:00:00.123456Z'),
        ]);

        $this->assertCount(2, $this->requests);
        $this->assertSame($this->requests[0]['body'], $this->requests[1]['body']);
        $this->assertSame('2026-11-03T09:00:00.124Z', $this->body(1)['scheduled_at']);
        $this->assertSame('scheduled', $result->getStatus());
    }

    public static function unscheduledTimes(): array
    {
        return [
            'no offset' => ['2026-11-03T09:00:00'],
            'no offset with milliseconds' => ['2026-11-03T09:00:00.123'],
            'a date without a time' => ['2026-11-03'],
            'a space instead of T' => ['2026-11-03 09:00:00Z'],
            'a relative time' => ['+1 hour'],
            'a day the month does not have' => ['2026-02-30T09:00:00Z'],
            'hour 24' => ['2026-11-03T24:00:00Z'],
            'second 60' => ['2026-11-03T09:00:60Z'],
            'an offset past 59 minutes' => ['2026-11-03T09:00:00+01:60'],
            'an empty string' => [''],
            'a Unix timestamp' => [1793696400],
            'a list' => [['2026-11-03T09:00:00Z']],
        ];
    }

    #[DataProvider('unscheduledTimes')]
    public function testAScheduledAtWithoutAnOffsetIsRefusedBeforeAnyRequest($scheduledAt): void
    {
        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => $scheduledAt,
        ]);

        $this->assertSame('invalid_scheduled_at', $error->getErrorCode());
        $this->assertSame('validation_error', $error->getErrorName());
        $this->assertSame('scheduled_at', $error->getField());
        $this->assertSame([], $this->requests);
    }

    public static function hostsThatSchedule(): array
    {
        return [
            'US ingestion host' => ['us.i.posthog.com', null, 'https://us.posthog.com'],
            'EU app host' => ['https://eu.posthog.com', null, 'https://eu.posthog.com'],
            'proxy with the EU ingestion host as app host' => [
                'proxy.example.com',
                'https://eu.i.posthog.com',
                'https://eu.posthog.com',
            ],
            'proxy with the US app host over http as app host' => [
                'proxy.example.com',
                'http://us.posthog.com',
                'https://us.posthog.com',
            ],
        ];
    }

    #[DataProvider('hostsThatSchedule')]
    public function testPostHogCloudSchedules(string $host, ?string $appHost, string $expected): void
    {
        $this->reply(self::scheduledReply('2026-11-03T09:00:00.000Z'));

        $this->emails(['host' => $host, 'appHost' => $appHost])->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-03T09:00:00Z',
        ]);

        $this->assertSame($expected . '/api/messaging/send/email/', $this->requests[0]['url']);
    }

    public static function hostsThatDoNotSchedule(): array
    {
        return [
            'self-hosted app host' => [
                'https://posthog.example.com',
                'https://posthog.example.com',
                'posthog.example.com',
            ],
            'reverse proxy as app host' => ['proxy.example.com', 'https://proxy.example.com', 'proxy.example.com'],
            'local development' => ['proxy.example.com', 'http://localhost:8010', 'localhost:8010'],
            'app host with credentials' => [
                'proxy.example.com',
                'https://proxy-user:proxy-password@proxy.example.com',
                'proxy.example.com',
            ],
        ];
    }

    #[DataProvider('hostsThatDoNotSchedule')]
    public function testAScheduledSendToAnotherHostIsRefusedBeforeAnyRequest(
        string $host,
        string $appHost,
        string $named
    ): void {
        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'html' => '<p>Thanks</p>',
            'attachments' => [['filename' => 'receipt.pdf', 'content' => self::SECRET_CONTENT]],
            'scheduled_at' => '2026-11-03T09:00:00Z',
        ], $this->emails(['host' => $host, 'appHost' => $appHost]));

        $this->assertSame('scheduling_requires_cloud', $error->getErrorCode());
        $this->assertSame('application_error', $error->getErrorName());
        $this->assertSame('scheduled_at', $error->getField());
        $this->assertStringContainsString("sends email to $named,", $error->getMessage());
        $this->assertStringNotContainsString('proxy-password', $error->getMessage());
        $this->assertSame([], $this->requests);
    }

    public function testAnUnresolvedHostRefusesAScheduledSendBeforeAnyRequest(): void
    {
        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-03T09:00:00Z',
        ], $this->emails(['host' => 'https://proxy.example.com']));

        $this->assertSame('missing_app_host', $error->getErrorCode());
        $this->assertSame([], $this->requests);
    }

    public function testAScheduledSendWithFilesUploadsThemOnPostHogCloud(): void
    {
        $this->reply(self::NEGOTIATE, [200, '', []], self::scheduledReply('2026-11-03T09:00:00.000Z'));

        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_key' => 'receipt',
            'subject' => 'Your receipt',
            'html' => '<p>Thanks</p>',
            'attachments' => [['filename' => 'receipt.pdf', 'content' => self::SECRET_CONTENT]],
            'scheduled_at' => '2026-11-03T09:00:00Z',
        ]);

        $sha256 = hash('sha256', self::SECRET_CONTENT);
        $this->assertSame(self::SECRET_CONTENT, $this->stored[$sha256]);
        [$email] = array_values($this->queued);
        $this->assertSame('2026-11-03T09:00:00.000Z', $email['scheduled_at']);
        $this->assertSame($sha256, $email['attachments'][0]['sha256']);
        $this->assertSame('scheduled', $result->getStatus());
    }

    public static function confirmationsOfTheRequestedMillisecond(): array
    {
        return [
            'in another offset' => ['2026-11-03T10:00:00.123+01:00'],
            'finer than a millisecond within it' => ['2026-11-03T10:00:00.123456+01:00'],
        ];
    }

    #[DataProvider('confirmationsOfTheRequestedMillisecond')]
    public function testAConfirmationOfTheRequestedMillisecondIsAccepted(string $confirmed): void
    {
        $this->reply(self::scheduledReply($confirmed));

        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-03T09:00:00.123Z',
        ]);

        $this->assertSame('2026-11-03T09:00:00.123+00:00', $result->getScheduledAt()?->format('Y-m-d\TH:i:s.vP'));
    }

    public static function timesPostHogMaySendNow(): array
    {
        return [
            'a past time' => ['2026-11-01T09:00:00Z', '2026-11-01T09:00:00.000Z'],
            'a minute ahead of the clock' => ['2026-11-02T12:01:00Z', '2026-11-02T12:01:00.000Z'],
        ];
    }

    #[DataProvider('timesPostHogMaySendNow')]
    public function testATimeNoMoreThanAMinuteAheadQueuedNowIsAnAcceptance(string $requested, string $sent): void
    {
        $this->reply([202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'status' => 'queued',
            'scheduled_at' => null,
        ]), []]);

        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => $requested,
        ]);

        $this->assertSame($sent, $this->body()['scheduled_at']);
        $this->assertSame(self::MESSAGE_ID, $result->getId());
        $this->assertSame('queued', $result->getStatus());
        $this->assertNull($result->getScheduledAt());
    }

    public function testAQueuedAnswerWithoutTheScheduledAtKeyIsAnErrorEvenForAPastTime(): void
    {
        $this->reply([202, json_encode(['message_id' => self::MESSAGE_ID, 'status' => 'queued']), []]);

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-01T09:00:00Z',
        ]);

        $this->assertSame('schedule_not_confirmed', $error->getErrorCode());
        $this->assertSame(self::MESSAGE_ID, $error->getMessageId());
    }

    public static function timesTooFarAheadToSendNow(): array
    {
        return [
            'a millisecond more than a minute ahead' => ['2026-11-02T12:01:00.001Z'],
            'a day ahead' => ['2026-11-03T09:00:00Z'],
        ];
    }

    #[DataProvider('timesTooFarAheadToSendNow')]
    public function testATimeMoreThanAMinuteAheadQueuedNowIsAnErrorWithTheMessageId(string $requested): void
    {
        global $errorMessages;
        $this->reply([202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'status' => 'queued',
            'scheduled_at' => null,
            'warnings' => [['code' => 'unverified_link', 'detail' => 'A link points to an unknown domain.']],
        ]), []]);

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => $requested,
        ]);

        $this->assertSame('schedule_not_confirmed', $error->getErrorCode());
        $this->assertSame(202, $error->getStatusCode());
        $this->assertSame(self::MESSAGE_ID, $error->getMessageId());
        $this->assertCount(1, $this->requests, 'an accepted send is never sent again');
        $this->assertSame(
            ['[PostHog][Emails] Email warning unverified_link: A link points to an unknown domain.'],
            $errorMessages
        );
    }

    public static function errorLogsThatCannotLog(): array
    {
        return [
            'disabled' => [''],
            'replaced by one that throws' => ['function error_log(): never { throw new RuntimeException(); }'],
        ];
    }

    #[DataProvider('errorLogsThatCannotLog')]
    public function testAnUnconfirmedScheduleWithWarningsStillNamesTheEmailWhenErrorLogCannotLog(string $errorLog): void
    {
        $script = tempnam(sys_get_temp_dir(), 'posthog-emails-');
        file_put_contents($script, "<?php\n$errorLog\n" . <<<'PHP'
require $argv[1];
$emails = new PostHog\Emails('phs_secret', 'us.i.posthog.com', transport: static fn(): array => [202, json_encode([
    'message_id' => 'msg_1',
    'status' => 'queued',
    'scheduled_at' => null,
    'warnings' => [['code' => 'unverified_link', 'detail' => 'A link points to an unknown domain.']],
]), []]);
try {
    $emails->send([
        'to' => 'user@example.com',
        'template_id' => '0190f6d2-7c1e-7b3a-9f5e-1c2d3e4f5a6b',
        'scheduled_at' => new DateTimeImmutable('+1 day'),
    ]);
} catch (PostHog\EmailError $error) {
    echo json_encode([$error->getErrorCode(), $error->getMessageId()]);
}
PHP);
        try {
            $command = escapeshellarg(PHP_BINARY) . ' -d disable_functions=error_log ' . escapeshellarg($script) . ' '
                . escapeshellarg(__DIR__ . '/../vendor/autoload.php') . ' 2>&1';
            exec($command, $output);

            $this->assertSame('["schedule_not_confirmed","msg_1"]', implode("\n", $output));
        } finally {
            unlink($script);
        }
    }

    #[DataProvider('errorLogsThatCannotLog')]
    public function testASendWithWarningsStillReturnsItsResultWhenErrorLogCannotLog(string $errorLog): void
    {
        $script = tempnam(sys_get_temp_dir(), 'posthog-emails-');
        file_put_contents($script, "<?php\n$errorLog\n" . <<<'PHP'
require $argv[1];
$emails = new PostHog\Emails('phs_secret', 'us.i.posthog.com', transport: static fn(): array => [202, json_encode([
    'message_id' => 'msg_1',
    'status' => 'queued',
    'warnings' => [['code' => 'unverified_link', 'detail' => 'A link points to an unknown domain.']],
]), []]);
$result = $emails->send(['to' => 'user@example.com', 'template_id' => '0190f6d2-7c1e-7b3a-9f5e-1c2d3e4f5a6b']);
echo json_encode([$result->getStatus(), $result->getId()]);
PHP);
        try {
            $command = escapeshellarg(PHP_BINARY) . ' -d disable_functions=error_log ' . escapeshellarg($script) . ' '
                . escapeshellarg(__DIR__ . '/../vendor/autoload.php') . ' 2>&1';
            exec($command, $output);

            $this->assertSame('["queued","msg_1"]', implode("\n", $output));
        } finally {
            unlink($script);
        }
    }

    public function testAWarningIsStillLoggedAfterTheLoggerFailedOnAnEarlierOne(): void
    {
        $output = self::runPhp(<<<'PHP'
namespace PostHog;
function error_log(string $message): bool
{
    static $calls = 0;
    if ($calls++ === 0) {
        throw new \RuntimeException('The log is full.');
    }
    echo $message, "\n";
    return true;
}
require $argv[1];
$emails = new Emails('phs_secret', 'us.i.posthog.com', transport: static fn(): array => [202, json_encode([
    'message_id' => 'msg_1',
    'status' => 'queued',
    'warnings' => [
        ['code' => 'unverified_link', 'detail' => 'A link points to an unknown domain.'],
        ['code' => 'missing_text', 'detail' => 'The email has no plain-text part.'],
    ],
]), []]);
echo $emails->send(['to' => 'user@example.com', 'template_id' => '0190f6d2-7c1e-7b3a-9f5e-1c2d3e4f5a6b'])->getStatus();
PHP, '-d disable_functions=error_log');

        $this->assertSame(
            "[PostHog][Emails] Email warning missing_text: The email has no plain-text part.\nqueued",
            $output
        );
    }

    public function testAWarningReachesAnErrorLogInThePostHogNamespaceWhenTheGlobalOneIsDisabled(): void
    {
        $output = self::runPhp(<<<'PHP'
namespace PostHog;
function error_log(string $message): bool
{
    echo $message, "\n";
    return true;
}
require $argv[1];
$emails = new Emails('phs_secret', 'us.i.posthog.com', transport: static fn(): array => [202, json_encode([
    'message_id' => 'msg_1',
    'status' => 'queued',
    'warnings' => [['code' => 'unverified_link', 'detail' => 'A link points to an unknown domain.']],
]), []]);
echo $emails->send(['to' => 'user@example.com', 'template_id' => '0190f6d2-7c1e-7b3a-9f5e-1c2d3e4f5a6b'])->getStatus();
PHP, '-d disable_functions=error_log');

        $this->assertSame(
            "[PostHog][Emails] Email warning unverified_link: A link points to an unknown domain.\nqueued",
            $output
        );
    }

    public function testTheMinuteAheadCountsInUtcWhenTheLocalClockLeavesDaylightSaving(): void
    {
        Clock::set(new MockClock('2026-11-01T05:59:30Z', 'America/New_York'));
        $this->reply([202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'status' => 'queued',
            'scheduled_at' => null,
        ]), []]);

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-01T06:30:00Z',
        ]);

        $this->assertSame('schedule_not_confirmed', $error->getErrorCode());
    }

    public function testTheMinuteAheadIsCountedFromBeforeTheRequest(): void
    {
        Clock::set(new class ($this->clock, fn (): bool => $this->requests !== []) implements ClockInterface {
            public function __construct(private ClockInterface $working, private Closure $answered)
            {
            }

            public function now(): DateTimeImmutable
            {
                return ($this->answered)() ? $this->working->now()->modify('+2 seconds') : $this->working->now();
            }

            public function sleep(float|int $seconds): void
            {
            }

            public function withTimeZone(\DateTimeZone|string $timezone): static
            {
                return $this;
            }
        });
        $this->reply([202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'status' => 'queued',
            'scheduled_at' => null,
        ]), []]);

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-02T12:01:01Z',
        ]);

        $this->assertSame('schedule_not_confirmed', $error->getErrorCode());
        $this->assertSame(self::MESSAGE_ID, $error->getMessageId());
    }

    public function testTheMinuteAheadIsCountedFromTheFirstAttemptNotFromARetry(): void
    {
        $this->reply([503, '{"code":"unavailable"}', ['Retry-After: 2']], [202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'status' => 'queued',
            'scheduled_at' => null,
        ]), []]);

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-02T12:01:01Z',
        ]);

        $this->assertSame(
            ['schedule_not_confirmed', self::MESSAGE_ID],
            [$error->getErrorCode(), $error->getMessageId()]
        );
        $this->assertCount(2, $this->requests);
    }

    public function testATimeWithinTheMinuteOfTheFirstAttemptIsAnAcceptanceAfterALongRetry(): void
    {
        $this->reply([503, '{"code":"unavailable"}', ['Retry-After: 30']], [202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'status' => 'queued',
            'scheduled_at' => null,
        ]), []]);

        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-02T12:00:58Z',
        ]);

        $this->assertSame([self::MESSAGE_ID, 'queued'], [$result->getId(), $result->getStatus()]);
        $this->assertCount(2, $this->requests);
    }

    public function testAReplayAfterALostAnswerCountsTheMinuteFromTheFirstAttempt(): void
    {
        $this->reply(new EmailError('network_error', 'The request to PostHog failed.'), [202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'status' => 'queued',
            'scheduled_at' => null,
            'replayed' => true,
        ]), []]);

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-02T12:01:00.500Z',
        ]);

        $this->assertSame('schedule_not_confirmed', $error->getErrorCode());
        $this->assertCount(2, $this->requests);
    }

    public static function clocksThatFail(): array
    {
        $cases = [
            'now() throws, a day before the system clock' => ['now() throws', 'now', '-1 day', 'queued'],
            'now() throws, a day after the system clock' => ['now() throws', 'now', '+1 day', 'schedule_not_confirmed'],
        ];
        foreach (['its time fails to convert', 'its time fails to move'] as $failure) {
            $cases["$failure, a day before its time"] = [$failure, '+2 days', '+1 day', 'queued'];
            $cases["$failure, a day after its time"] = [$failure, '-2 days', '-1 day', 'schedule_not_confirmed'];
        }

        return $cases;
    }

    #[DataProvider('clocksThatFail')]
    public function testAClockThatFailsStillDecidesWhetherPostHogMaySendNow(
        string $failure,
        string $clockTime,
        string $offset,
        string $outcome
    ): void {
        Clock::set(new class ($failure, $clockTime) implements ClockInterface {
            public function __construct(private string $failure, private string $time)
            {
            }

            public function now(): DateTimeImmutable
            {
                return match ($this->failure) {
                    'its time fails to convert' => new class ($this->time) extends DateTimeImmutable {
                        public function setTimezone(DateTimeZone $timezone): static
                        {
                            throw new RuntimeException('timezone unavailable');
                        }
                    },
                    'its time fails to move' => new class ($this->time) extends DateTimeImmutable {
                        public function modify(string $modifier): static
                        {
                            throw new RuntimeException('modify unavailable');
                        }
                    },
                    default => throw new RuntimeException('clock unavailable'),
                };
            }

            public function sleep(float|int $seconds): void
            {
            }

            public function withTimeZone(\DateTimeZone|string $timezone): static
            {
                return $this;
            }
        });
        $requests = 0;
        $accepted = json_encode(['message_id' => self::MESSAGE_ID, 'status' => 'queued', 'scheduled_at' => null]);
        $transport = static function () use (&$requests, $accepted): array {
            $requests++;

            return [202, $accepted, []];
        };
        $emails = new Emails('phs_secret', 'us.i.posthog.com', transport: $transport);

        try {
            $sent = $emails->send([
                'to' => 'user@example.com',
                'template_id' => self::TEMPLATE_ID,
                'scheduled_at' => new DateTimeImmutable($offset),
            ]);
            [$status, $messageId] = [$sent->getStatus(), $sent->getId()];
        } catch (EmailError $error) {
            [$status, $messageId] = [$error->getErrorCode(), $error->getMessageId()];
        }

        $this->assertSame([$outcome, self::MESSAGE_ID], [$status, $messageId]);
        $this->assertSame(1, $requests, 'an accepted send is never sent again');
    }

    public static function unconfirmedSchedules(): array
    {
        $id = ['message_id' => self::MESSAGE_ID];

        return [
            'no scheduled_at key, as from a PostHog that drops it' => [$id],
            'scheduled at another instant' => [
                $id + ['status' => 'scheduled', 'scheduled_at' => '2026-11-03T09:00:00.001Z'],
            ],
            'scheduled a fraction of a millisecond early' => [
                $id + ['status' => 'scheduled', 'scheduled_at' => '2026-11-03T08:59:59.999500Z'],
            ],
            'scheduled without a time' => [$id + ['status' => 'scheduled', 'scheduled_at' => null]],
            'scheduled at a time without an offset' => [
                $id + ['status' => 'scheduled', 'scheduled_at' => '2026-11-03T09:00:00.000'],
            ],
            'queued without the scheduled_at key' => [$id + ['status' => 'queued']],
            'queued with a time' => [$id + ['status' => 'queued', 'scheduled_at' => '2026-11-03T09:00:00.000Z']],
            'a null time without a status' => [$id + ['scheduled_at' => null]],
            'the time without a status' => [$id + ['scheduled_at' => '2026-11-03T09:00:00.000Z']],
        ];
    }

    #[DataProvider('unconfirmedSchedules')]
    public function testAnAcceptanceThatDoesNotConfirmTheTimeIsAnErrorWithTheMessageId(array $answer): void
    {
        $this->reply([202, json_encode($answer), []], self::scheduledReply('2026-11-03T09:00:00.000Z'));

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-03T09:00:00Z',
        ]);

        $this->assertSame('schedule_not_confirmed', $error->getErrorCode());
        $this->assertSame('application_error', $error->getErrorName());
        $this->assertSame(202, $error->getStatusCode());
        $this->assertSame('scheduled_at', $error->getField());
        $this->assertSame(self::MESSAGE_ID, $error->getMessageId());
        $this->assertStringContainsString(self::MESSAGE_ID, $error->getMessage());
        $this->assertCount(1, $this->requests, 'an accepted send is never sent again');
    }

    public function testAReplayReturnsTheOriginalSchedule(): void
    {
        $this->reply([202, json_encode([
            'message_id' => self::MESSAGE_ID,
            'replayed' => true,
            'status' => 'scheduled',
            'scheduled_at' => '2026-11-03T09:00:00.000Z',
        ]), []]);

        $result = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'idempotency_key' => 'reminder:user_123',
            'scheduled_at' => '2026-11-03T09:00:00Z',
        ]);

        $this->assertTrue($result->isReplayed());
        $this->assertSame(self::MESSAGE_ID, $result->getId());
        $this->assertSame('scheduled', $result->getStatus());
        $this->assertSame('2026-11-03T09:00:00.000+00:00', $result->getScheduledAt()?->format('Y-m-d\TH:i:s.vP'));
    }

    public function testARefusedScheduleIsAnErrorAndNeverSendsNow(): void
    {
        $this->reply([400, json_encode([
            'type' => 'invalid_request',
            'code' => 'scheduled_too_far',
            'detail' => "`scheduled_at` is more than 7 days away, so PostHog didn't send the email.",
            'attr' => 'scheduled_at',
        ]), []]);

        $error = $this->sendError([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-20T09:00:00Z',
        ]);

        $this->assertSame('scheduled_too_far', $error->getErrorCode());
        $this->assertSame('validation_error', $error->getErrorName());
        $this->assertSame('scheduled_at', $error->getField());
        $this->assertNull($error->getMessageId());
        $this->assertCount(1, $this->requests);
        $this->assertSame('2026-11-20T09:00:00.000Z', $this->body()['scheduled_at']);
    }

    private static function resultSerializedBeforeScheduling(): string
    {
        return base64_decode(
            'TzoyMzoiUG9zdEhvZ1xTZW5kRW1haWxSZXN1bHQiOjM6e3M6Mjc6IgBQb3N0SG9nXFNlbmRFbWFpbFJlc3VsdABpZCI7czo1'
            . 'OiJtc2dfMSI7czozMzoiAFBvc3RIb2dcU2VuZEVtYWlsUmVzdWx0AHJlcGxheWVkIjtiOjA7czozMzoiAFBvc3RIb2dcU2Vu'
            . 'ZEVtYWlsUmVzdWx0AHdhcm5pbmdzIjthOjA6e319'
        );
    }

    private static function errorSerializedBeforeScheduling(): string
    {
        return base64_decode(
            'TzoxODoiUG9zdEhvZ1xFbWFpbEVycm9yIjoxNTp7czoxMDoiACoAbWVzc2FnZSI7czoxMDoiU2xvdyBkb3duLiI7czoxNzoi'
            . 'AEV4Y2VwdGlvbgBzdHJpbmciO3M6MDoiIjtzOjc6IgAqAGNvZGUiO2k6MDtzOjc6IgAqAGZpbGUiO3M6MTA6Ii9zZXI2NC5w'
            . 'aHAiO3M6NzoiACoAbGluZSI7aTozO3M6MTY6IgBFeGNlcHRpb24AdHJhY2UiO2E6MDp7fXM6MTk6IgBFeGNlcHRpb24AcHJl'
            . 'dmlvdXMiO047czoyOToiAFBvc3RIb2dcRW1haWxFcnJvcgBlcnJvck5hbWUiO3M6MTc6ImFwcGxpY2F0aW9uX2Vycm9yIjtz'
            . 'OjI5OiIAUG9zdEhvZ1xFbWFpbEVycm9yAGVycm9yQ29kZSI7czo5OiJ0aHJvdHRsZWQiO3M6MzA6IgBQb3N0SG9nXEVtYWls'
            . 'RXJyb3IAc3RhdHVzQ29kZSI7TjtzOjIzOiIAUG9zdEhvZ1xFbWFpbEVycm9yAHdoeSI7TjtzOjIzOiIAUG9zdEhvZ1xFbWFp'
            . 'bEVycm9yAGZpeCI7TjtzOjI3OiIAUG9zdEhvZ1xFbWFpbEVycm9yAGRvY3NVcmwiO047czoyNToiAFBvc3RIb2dcRW1haWxF'
            . 'cnJvcgBmaWVsZCI7TjtzOjMyOiIAUG9zdEhvZ1xFbWFpbEVycm9yAHJldHJ5QWZ0ZXJNcyI7Tjt9'
        );
    }

    public function testAResultSerializedByTheVersionBeforeSchedulingStillReads(): void
    {
        $result = unserialize(self::resultSerializedBeforeScheduling());

        $this->assertSame('msg_1', $result->getId());
        $this->assertSame('queued', $result->getStatus());
        $this->assertNull($result->getScheduledAt());
    }

    public function testAnErrorSerializedByTheVersionBeforeSchedulingStillReads(): void
    {
        $error = unserialize(self::errorSerializedBeforeScheduling());

        $this->assertSame('throttled', $error->getErrorCode());
        $this->assertNull($error->getMessageId());
    }

    public function testAQueuedResultSerializesAsTheVersionBeforeSchedulingDid(): void
    {
        $this->reply([202, '{"message_id":"msg_1"}', []]);

        $result = $this->emails()->send(['to' => 'user@example.com', 'template_id' => self::TEMPLATE_ID]);

        $this->assertSame(self::resultSerializedBeforeScheduling(), serialize($result));
    }

    public function testAnErrorWithoutAMessageIdSerializesWithTheFieldsOfTheVersionBeforeScheduling(): void
    {
        $ignoreArgs = ini_set('zend.exception_ignore_args', '1');
        try {
            $serialized = serialize(new EmailError('throttled', 'Slow down.', 429));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }

        $this->assertStringStartsWith('O:18:"PostHog\EmailError":15:{', $serialized);
        $this->assertStringNotContainsString("\0PostHog\\EmailError\0messageId", $serialized);
    }

    public function testASubclassOfTheResultKeepsItsOwnFieldsThroughSerialization(): void
    {
        $result = unserialize(serialize(new NotedSendEmailResult('msg_1', 'kept')));

        $this->assertSame(['msg_1', 'queued', 'kept'], [$result->getId(), $result->getStatus(), $result->getNote()]);
    }

    public static function subclassesWithTheirOwnSerialization(): array
    {
        $result = ['PostHog\SendEmailResult', "'msg_1'"];
        $error = ['PostHog\EmailError', "'throttled', 'Slow down.', 429"];
        $sleep = 'private string $token = "tok"; public function __sleep() { return []; }';
        $serialize = 'public function __serialize() { return ["own" => 1]; } '
            . 'public function __unserialize(array $d) {}';
        $own = 'O:4:"Kept":1:{s:3:"own";i:1;}';

        return [
            'a result subclass whose __sleep leaves a field out' => [...$result, $sleep, 'O:4:"Kept":0:{}'],
            'an error subclass whose __sleep leaves a field out' => [...$error, $sleep, 'O:4:"Kept":0:{}'],
            'a result subclass with an untyped __serialize' => [...$result, $serialize, $own],
            'an error subclass with an untyped __serialize' => [...$error, $serialize, $own],
        ];
    }

    public static function subclassesWithAPropertyNamedZero(): array
    {
        return [
            'a result subclass' => ['PostHog\SendEmailResult', "'msg_1'"],
            'an error subclass' => ['PostHog\EmailError', "'throttled', 'Slow down.', 429"],
        ];
    }

    #[DataProvider('subclassesWithAPropertyNamedZero')]
    public function testASubclassWithADynamicPropertyNamedZeroSerializesWithoutAWarning(
        string $parent,
        string $arguments
    ): void {
        $output = self::runPhp(<<<PHP
set_error_handler(static function (int \$no, string \$message): never {
    throw new ErrorException(\$message, 0, \$no);
});
require \$argv[1];
#[AllowDynamicProperties]
final class Kept extends $parent {}
\$kept = new Kept($arguments);
\$kept->{'0'} = 'zero';
echo unserialize(serialize(\$kept))->{'0'};
PHP);

        $this->assertSame('zero', $output);
    }

    #[DataProvider('subclassesWithTheirOwnSerialization')]
    public function testASubclassWithItsOwnSerializationKeepsIt(
        string $parent,
        string $arguments,
        string $body,
        string $serialized
    ): void {
        $output = self::runPhp(
            "require \$argv[1];\nfinal class Kept extends $parent { $body }\necho serialize(new Kept($arguments));"
        );

        $this->assertSame($serialized, $output);
    }

    public static function lazyResults(): array
    {
        return [
            'a ghost' => [false],
            'a proxy' => [true],
        ];
    }

    #[DataProvider('lazyResults')]
    #[RequiresPhp('>= 8.4')]
    public function testALazyResultSerializedByDefaultKeepsItsFields(bool $proxy): void
    {
        $reflector = new \ReflectionClass(SendEmailResult::class);
        $lazy = $proxy
            ? $reflector->newLazyProxy(static fn(): SendEmailResult => new SendEmailResult('msg_1'))
            : $reflector->newLazyGhost(static function (SendEmailResult $result): void {
                $result->__construct('msg_1');
            });

        $this->assertSame('msg_1', unserialize(serialize($lazy))->getId());
    }

    #[DataProvider('lazyResults')]
    #[RequiresPhp('>= 8.4')]
    public function testALazyResultSerializesWithoutBeingInitializedWhenAskedTo(bool $proxy): void
    {
        $reflector = new \ReflectionClass(SendEmailResult::class);
        $fail = static function (): never {
            throw new RuntimeException('The result was initialized.');
        };
        $lazy = $proxy
            ? $reflector->newLazyProxy($fail, \ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE)
            : $reflector->newLazyGhost($fail, \ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE);

        serialize($lazy);

        $this->assertTrue($reflector->isUninitializedLazyObject($lazy));
    }

    public static function lazyResultSubclasses(): array
    {
        $dynamic = '#[AllowDynamicProperties] final class Kept extends PostHog\SendEmailResult {}';
        $virtual = 'final class Kept extends PostHog\SendEmailResult { public string $label { get => "kept"; } }';
        $made = '$r = new Kept("msg_1"); $r->context = "kept"; return $r;';

        return [
            'a ghost with a dynamic property' => [
                $dynamic,
                'newLazyGhost(static function (Kept $r) { $r->__construct("msg_1"); $r->context = "kept"; })',
                'context',
            ],
            'a proxy with a dynamic property' => [$dynamic, "newLazyProxy(static function () { $made })", 'context'],
            'a ghost with a virtual property' => [
                $virtual,
                'newLazyGhost(static function (Kept $r) { $r->__construct("msg_1"); })',
                'label',
            ],
            'a proxy with a virtual property' => [$virtual, 'newLazyProxy(static fn() => new Kept("msg_1"))', 'label'],
        ];
    }

    #[DataProvider('lazyResultSubclasses')]
    #[RequiresPhp('>= 8.4')]
    public function testALazyResultSubclassKeepsItsPropertiesThroughSerialization(
        string $class,
        string $lazy,
        string $property
    ): void {
        $output = self::runPhp(<<<PHP
set_error_handler(static function (int \$no, string \$message): never {
    throw new ErrorException(\$message, 0, \$no);
});
require \$argv[1];
$class
\$read = unserialize(serialize((new ReflectionClass(Kept::class))->$lazy));
echo \$read->getId(), ' ', \$read->$property;
PHP);

        $this->assertSame('msg_1 kept', $output);
    }

    public function testAnUnconfirmedScheduleKeepsItsMessageIdThroughSerialization(): void
    {
        $this->reply([202, '{"message_id":"' . self::MESSAGE_ID . '","status":"queued","scheduled_at":null}', []]);
        $ignoreArgs = ini_set('zend.exception_ignore_args', '1');
        try {
            $this->emails()->send([
                'to' => 'user@example.com',
                'template_id' => self::TEMPLATE_ID,
                'scheduled_at' => '2026-11-03T12:00:00Z',
            ]);
            $this->fail('Expected schedule_not_confirmed');
        } catch (EmailError $error) {
            $read = unserialize(serialize($error));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }

        $this->assertSame(['schedule_not_confirmed', self::MESSAGE_ID], [$read->getErrorCode(), $read->getMessageId()]);
    }

    private static function runPhp(string $code, string $options = ''): string
    {
        $script = tempnam(sys_get_temp_dir(), 'posthog-emails-');
        file_put_contents($script, "<?php\n" . $code);
        try {
            exec(
                escapeshellarg(PHP_BINARY) . " $options " . escapeshellarg($script) . ' '
                    . escapeshellarg(__DIR__ . '/../vendor/autoload.php') . ' 2>&1',
                $output
            );
        } finally {
            unlink($script);
        }

        return implode("\n", $output);
    }

    public function testAScheduledResultKeepsItsScheduleThroughSerialization(): void
    {
        $this->reply(self::scheduledReply('2026-11-03T09:00:00.000Z'));
        $sent = $this->emails()->send([
            'to' => 'user@example.com',
            'template_id' => self::TEMPLATE_ID,
            'scheduled_at' => '2026-11-03T09:00:00Z',
        ]);

        $result = unserialize(serialize($sent));

        $this->assertSame('scheduled', $result->getStatus());
        $this->assertEquals($sent->getScheduledAt(), $result->getScheduledAt());
    }

    public function testBadClientOptionsAreRefused(): void
    {
        foreach (
            [
                ['maxRetries' => -1],
                ['migratedFrom' => "resend\r\nX-Evil: 1"],
            ] as $config
        ) {
            try {
                $this->emails($config);
                $this->fail('Expected InvalidArgumentException for ' . json_encode($config));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
