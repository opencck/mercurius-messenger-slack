<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

use Amp\ByteStream\BufferException;
use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Amp\TimeoutCancellation;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Amp\delay;

/**
 * The Slack Web API: one POST per method, the bot token in the header, the answer `{"ok": …}`. A refusal (`ok: false`)
 * becomes a {@see SlackException} with its error code; a 429 waits for `Retry-After` and tries again, three times at
 * most. Tokens never reach an exception or the log.
 *
 * spec: brief/channels.md#slack-подключение
 * ref: docs/notes/slack-agents.md §9 (лимиты: 429 и Retry-After на метод), §10.1 (токены)
 * ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221f:L1387-L1407 (_describe_slack_api_error) —
 *      the error code is what is shown; hermes goes through slack_sdk, here the HTTP calls are our own
 */
final class SlackApi
{
    public const BASE = 'https://slack.com/api/';
    /** retries after 429 */
    public const RETRIES = 3;
    /** the longest wait for Retry-After, seconds: a longer one fails at once */
    public const MAX_WAIT = 30;
    /** the largest answer read, bytes */
    private const ANSWER_MAX = 4_000_000;

    public function __construct(
        private readonly HttpClient $http,
        #[\SensitiveParameter] private readonly string $botToken,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly string $base = self::BASE,
        /** seconds of one call */
        private readonly float $timeout = 30.0,
    ) {
    }

    /**
     * Calls a method with the bot token (or another, as the app-level token of Socket Mode).
     *
     * @param array<string, mixed> $params
     * @param bool $form form-urlencoded instead of JSON (files.getUploadURLExternal takes only that)
     * @return array<string, mixed> the answer of the method
     * @throws SlackException
     */
    public function call(string $method, array $params = [], #[\SensitiveParameter] ?string $token = null, bool $form = false): array
    {
        for ($attempt = 0; ; $attempt++) {
            $request = new Request($this->base . $method, 'POST');
            $request->setHeader('authorization', 'Bearer ' . ($token ?? $this->botToken));
            if ($form) {
                $request->setBody(\http_build_query(\array_map(self::scalar(...), $params)));
                $request->setHeader('content-type', 'application/x-www-form-urlencoded');
            } else {
                $request->setBody(\json_encode($params === [] ? new \stdClass() : $params, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
                $request->setHeader('content-type', 'application/json; charset=utf-8');
            }
            $request->setTransferTimeout($this->timeout);
            $request->setInactivityTimeout($this->timeout);
            try {
                $response = $this->http->request($request, new TimeoutCancellation($this->timeout));
                $status = $response->getStatus();
                $retryAfter = (int) ($response->getHeader('retry-after') ?? '1');
                $body = $response->getBody()->buffer(limit: self::ANSWER_MAX);
            } catch (HttpException | BufferException $e) {
                throw new SlackException($method, 'network', $e->getMessage());
            }
            if ($status === 429) {
                if ($attempt >= self::RETRIES || $retryAfter > self::MAX_WAIT) {
                    throw new SlackException($method, 'ratelimited');
                }
                $this->logger->notice('Slack rate limit, waiting', ['method' => $method, 'seconds' => $retryAfter]);
                delay(\max(1, $retryAfter));
                continue;
            }
            try {
                $answer = \json_decode($body, true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new SlackException($method, 'bad_answer', 'HTTP ' . $status);
            }
            if (!\is_array($answer)) {
                throw new SlackException($method, 'bad_answer', 'HTTP ' . $status);
            }
            /** @var array<string, mixed> $answer */
            if (($answer['ok'] ?? false) !== true) {
                throw new SlackException($method, Json::str($answer, 'error') ?: 'unknown_error');
            }
            return $answer;
        }
    }

    /**
     * Puts bytes to an upload address that files.getUploadURLExternal gave.
     *
     * @throws SlackException
     */
    public function upload(string $url, string $content, ?Cancellation $cancellation = null): void
    {
        $request = new Request($url, 'POST', $content);
        $request->setHeader('content-type', 'application/octet-stream');
        $request->setTransferTimeout(300);
        $request->setInactivityTimeout(60);
        try {
            $response = $this->http->request($request, $cancellation ?? new TimeoutCancellation(300));
            $response->getBody()->buffer(limit: 65_536);
        } catch (HttpException | BufferException $e) {
            throw new SlackException('upload', 'network', $e->getMessage());
        }
        if ($response->getStatus() !== 200) {
            throw new SlackException('upload', 'http_' . $response->getStatus());
        }
    }

    /**
     * Downloads a private file of the workspace with the bot token. Only Slack's own file host is asked: the token is
     * never sent elsewhere. Null — no such file, too big, or not reachable.
     */
    public function download(string $url, int $maxBytes): ?string
    {
        $host = \parse_url($url, \PHP_URL_HOST);
        if (\parse_url($url, \PHP_URL_SCHEME) !== 'https' || !\is_string($host) || ($host !== 'files.slack.com' && !\str_ends_with($host, '.slack.com'))) {
            return null;
        }
        $request = new Request($url, 'GET');
        $request->setHeader('authorization', 'Bearer ' . $this->botToken);
        $request->setTransferTimeout(300);
        $request->setInactivityTimeout(60);
        $request->setBodySizeLimit($maxBytes + 1);
        try {
            $response = $this->http->request($request, new TimeoutCancellation(300));
            if ($response->getStatus() !== 200) {
                return null;
            }
            $body = $response->getBody()->buffer(limit: $maxBytes);
        } catch (HttpException | BufferException $e) {
            $this->logger->notice('A Slack file was not downloaded', ['error' => $e::class]);
            return null;
        }
        return $body;
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_int($value), \is_float($value) => (string) $value,
            \is_bool($value) => $value ? 'true' : 'false',
            default => \json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
        };
    }
}
