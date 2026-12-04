<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\Slack\SlackWebhook;

use function Amp\delay;

final class SlackWebhookTest extends AsyncTestCase
{
    private const SECRET = 'signing-secret';
    private const NOW = 1_700_000_000;

    /** @var list<array<string, mixed>> */
    private array $handled = [];
    private SlackWebhook $webhook;

    protected function setUp(): void
    {
        parent::setUp();
        $this->webhook = new SlackWebhook(self::SECRET, function (array $envelope): void {
            $this->handled[] = $envelope;
        }, now: static fn(): int => self::NOW);
    }

    private static function sign(string $body, int $at = self::NOW): string
    {
        return 'v0=' . \hash_hmac('sha256', 'v0:' . $at . ':' . $body, self::SECRET);
    }

    public function testTheChallengeIsAnswered(): void
    {
        $body = '{"type":"url_verification","challenge":"abc"}';

        self::assertSame([200, 'text/plain; charset=utf-8', 'abc'], $this->webhook->process(self::sign($body), (string) self::NOW, 'application/json', $body));
    }

    public function testAWrongOrOldSignatureIsRefused(): void
    {
        $body = '{"type":"url_verification","challenge":"abc"}';

        self::assertSame(401, $this->webhook->process('v0=bad', (string) self::NOW, 'application/json', $body)[0]);
        self::assertSame(401, $this->webhook->process(self::sign($body, self::NOW - 301), (string) (self::NOW - 301), 'application/json', $body)[0]);
        self::assertSame(401, $this->webhook->process(null, null, 'application/json', $body)[0]);
    }

    public function testAnEventIsAnsweredAtOnceHandledLaterAndOnce(): void
    {
        $body = '{"type":"event_callback","event_id":"Ev1","event":{"type":"message","channel":"D1","user":"U1","text":"x","ts":"1.2"}}';

        $first = $this->webhook->process(self::sign($body), (string) self::NOW, 'application/json', $body);
        $again = $this->webhook->process(self::sign($body), (string) self::NOW, 'application/json', $body);
        self::assertSame([200, 200], [$first[0], $again[0]]);
        self::assertCount(0, $this->handled, 'after the answer');
        delay(0);

        self::assertSame(['events_api'], \array_column($this->handled, 'type'), 'a repeat is dropped');
    }

    public function testPressesAndCommandsBecomeEnvelopes(): void
    {
        $press = 'payload=' . \rawurlencode('{"type":"block_actions","trigger_id":"t1","actions":[{"value":"x","action_ts":"1.0"}]}');
        $command = \http_build_query(['command' => '/mercurius', 'text' => 'help', 'user_id' => 'U1', 'channel_id' => 'D1', 'trigger_id' => 't2']);

        $this->webhook->process(self::sign($press), (string) self::NOW, 'application/x-www-form-urlencoded', $press);
        $this->webhook->process(self::sign($command), (string) self::NOW, 'application/x-www-form-urlencoded', $command);
        delay(0);

        self::assertSame(['interactive', 'slash_commands'], \array_column($this->handled, 'type'));
    }
}
