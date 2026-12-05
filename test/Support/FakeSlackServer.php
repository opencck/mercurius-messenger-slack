<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack\Test\Support;

use Amp\Cancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;

use function Amp\ByteStream\buffer;

/**
 * The Slack Web API in memory: records calls, answers with canned or default answers, no network.
 */
final class FakeSlackServer implements DelegateHttpClient
{
    public const BOT_TOKEN = 'xoxb-test-bot-token';

    /** @var list<array{method: string, params: array<array-key, mixed>, auth: string, url: string}> */
    public array $calls = [];
    /** @var array<string, list<array{int, string, array<non-empty-string, string>}>> */
    private array $queue = [];
    private int $next = 1;

    public function client(): HttpClient
    {
        return new HttpClient($this, []);
    }

    /** @param array<non-empty-string, string> $headers */
    public function respond(string $method, int $status, string $body, array $headers = []): void
    {
        $this->queue[$method][] = [$status, $body, $headers];
    }

    public function refuse(string $method, string $error): void
    {
        $this->respond($method, 200, \json_encode(['ok' => false, 'error' => $error], \JSON_THROW_ON_ERROR));
    }

    /** @return list<array<array-key, mixed>> */
    public function params(string $method): array
    {
        return \array_values(\array_map(static fn(array $c): array => $c['params'], \array_filter($this->calls, static fn(array $c): bool => $c['method'] === $method)));
    }

    /** The private chat Slack opens when a person's id is written to. */
    private static function opened(mixed $channel): string
    {
        $channel = \is_string($channel) ? $channel : '';
        return \str_starts_with($channel, 'U') ? 'D' . \substr($channel, 1) : $channel;
    }

    public function request(Request $request, Cancellation $cancellation): Response
    {
        $url = (string) $request->getUri();
        $path = (string) \parse_url($url, \PHP_URL_PATH);
        $method = \substr($path, (int) \strrpos($path, '/') + 1);
        $body = buffer($request->getBody()->getContent());
        $type = $request->getHeader('content-type') ?? '';
        if (\str_starts_with($type, 'application/x-www-form-urlencoded')) {
            \parse_str($body, $params);
        } elseif (\str_starts_with($type, 'application/json')) {
            /** @var mixed $decoded */
            $decoded = \json_decode($body === '' ? '{}' : $body, true, 512, \JSON_THROW_ON_ERROR);
            $params = \is_array($decoded) ? $decoded : [];
        } else {
            $params = ['raw' => $body];
        }
        $this->calls[] = ['method' => $method, 'params' => $params, 'auth' => $request->getHeader('authorization') ?? '', 'url' => $url];
        $next = isset($this->queue[$method]) ? \array_shift($this->queue[$method]) : null;
        if ($next === null) {
            $answer = match ($method) {
                'chat.postMessage' => ['ok' => true, 'channel' => self::opened($params['channel'] ?? null), 'ts' => '1700000000.' . \str_pad((string) $this->next++, 6, '0', \STR_PAD_LEFT)],
                'files.getUploadURLExternal' => ['ok' => true, 'upload_url' => 'https://files.slack.com/upload/v1/abc', 'file_id' => 'F1'],
                'auth.test' => ['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BBOT', 'team_id' => 'T1'],
                'apps.connections.open' => ['ok' => true, 'url' => 'wss://wss-primary.slack.com/link/?ticket=t'],
                'chat.startStream' => ['ok' => true, 'ts' => '1700000100.' . \str_pad((string) $this->next++, 6, '0', \STR_PAD_LEFT)],
                'conversations.open' => ['ok' => true, 'channel' => ['id' => self::opened($params['users'] ?? null)]],
                'conversations.info' => ['ok' => true, 'channel' => ['id' => $params['channel'] ?? '', 'name' => 'mercurius-test']],
                'users.info' => ['ok' => true, 'user' => ['id' => $params['user'] ?? '', 'real_name' => 'Анна', 'profile' => ['display_name' => 'anna']]],
                default => ['ok' => true],
            };
            if ($method === 'abc') {
                return new Response('1.1', 200, null, [], 'OK', $request);
            }
            if (\str_contains($path, '/files-pri/')) {
                return new Response('1.1', 200, null, [], 'FILE-BYTES', $request);
            }
            $next = [200, \json_encode($answer, \JSON_THROW_ON_ERROR), []];
        }
        return new Response('1.1', $next[0], null, ['content-type' => 'application/json'] + $next[2], $next[1], $request);
    }
}
