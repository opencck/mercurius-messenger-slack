<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Amp\async;

/**
 * Slack over HTTP (Events API, interactivity, slash commands) instead of Socket Mode: the signature is checked
 * (`v0:<timestamp>:<body>`, HMAC-SHA256 with the signing secret, constant-time compare, not older than five minutes),
 * `url_verification` gets its challenge back, everything else is answered at once and handled after the answer —
 * Slack waits three seconds. What comes is turned into the envelope Socket Mode would bring, so one parser serves both.
 *
 * spec: brief/channels.md#slack-подключение
 * ref: docs/notes/slack-agents.md §2.2 (HTTP Events API: подтверждение за 3 с, повторы, url_verification, подпись)
 * ref: references/python-slack-sdk/slack_sdk/signature/__init__.py@401d15c:L59-L95 (SignatureVerifier.is_valid,
 *      generate_signature) — `v0:<timestamp>:<body>` by HMAC-SHA256, five minutes, a constant-time compare
 */
final class SlackWebhook
{
    public const SIGNATURE = 'x-slack-signature';
    public const TIMESTAMP = 'x-slack-request-timestamp';
    /** seconds a request is trusted after it was signed */
    public const MAX_AGE = 300;
    private const SEEN_MAX = 2000;

    /** @var array<string, true> */
    private array $seen = [];

    /**
     * @param Closure(array<string, mixed>): void $handle an envelope, as Socket Mode would bring it
     * @param (Closure(): int)|null $now the clock, unix seconds
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $signingSecret,
        private readonly Closure $handle,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?Closure $now = null,
    ) {
    }

    /**
     * @return array{int, string, string} the HTTP status, the content type and the body of the answer
     */
    public function process(?string $signature, ?string $timestamp, string $contentType, string $body): array
    {
        if (!$this->signed($signature, $timestamp, $body)) {
            return [401, 'text/plain; charset=utf-8', 'bad signature'];
        }
        if (\str_starts_with(\strtolower($contentType), 'application/json')) {
            try {
                $decoded = Json::map(\json_decode($body, true, 64, \JSON_THROW_ON_ERROR));
            } catch (\JsonException) {
                return [400, 'text/plain; charset=utf-8', 'bad json'];
            }
            if (Json::str($decoded, 'type') === 'url_verification') {
                return [200, 'text/plain; charset=utf-8', Json::str($decoded, 'challenge')];
            }
            if (Json::str($decoded, 'type') === 'event_callback') {
                $this->later(Json::str($decoded, 'event_id'), ['type' => 'events_api', 'payload' => $decoded]);
            }
            return [200, 'text/plain; charset=utf-8', ''];
        }
        \parse_str($body, $form);
        $form = Json::map($form);
        $payload = Json::str($form, 'payload');
        if ($payload !== '') {
            try {
                $press = Json::map(\json_decode($payload, true, 64, \JSON_THROW_ON_ERROR));
            } catch (\JsonException) {
                return [400, 'text/plain; charset=utf-8', 'bad payload'];
            }
            $this->later(Json::str($press, 'trigger_id'), ['type' => 'interactive', 'payload' => $press]);
        } elseif (Json::str($form, 'command') !== '') {
            $this->later(Json::str($form, 'trigger_id'), ['type' => 'slash_commands', 'payload' => $form]);
        }
        return [200, 'text/plain; charset=utf-8', ''];
    }

    private function signed(?string $signature, ?string $timestamp, string $body): bool
    {
        if ($signature === null || $timestamp === null || !\ctype_digit($timestamp)) {
            return false;
        }
        $now = $this->now === null ? \time() : ($this->now)();
        if (\abs($now - (int) $timestamp) > self::MAX_AGE) {
            return false;
        }
        $expected = 'v0=' . \hash_hmac('sha256', 'v0:' . $timestamp . ':' . $body, $this->signingSecret);
        return \hash_equals($expected, $signature);
    }

    /**
     * Handled after the answer; a repeat of one id (Slack sends again what it did not see answered) is dropped.
     *
     * @param array<string, mixed> $envelope
     */
    private function later(string $id, array $envelope): void
    {
        if ($id !== '') {
            if (isset($this->seen[$id])) {
                return;
            }
            $this->seen[$id] = true;
            if (\count($this->seen) > self::SEEN_MAX) {
                $this->seen = \array_slice($this->seen, -\intdiv(self::SEEN_MAX, 2), null, true);
            }
        }
        async(function () use ($envelope): void {
            try {
                ($this->handle)($envelope);
            } catch (Throwable $e) {
                $this->logger->warning('A Slack request was not handled', ['error' => $e->getMessage()]);
            }
        });
    }
}
