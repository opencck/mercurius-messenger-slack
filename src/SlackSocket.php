<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

use Amp\Cancellation;
use Amp\CancelledException;
use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Amp\async;
use function Amp\delay;

/**
 * Socket Mode: `apps.connections.open` with the app-level token gives a WebSocket address; every envelope is
 * acknowledged at once, before it is handled, so Slack does not send it again; one already seen (`envelope_id`) is
 * dropped. `disconnect` (a planned refresh, a warning) or a closed socket — a new address and a new connection, with a
 * pause that grows to 30 s while the connection keeps failing. A wrong app token stops nothing: it is said in the log
 * once a minute.
 *
 * ref: docs/notes/slack-agents.md §2.1 (Socket Mode: hello, disconnect, refresh, подтверждение по envelope_id)
 * ref: references/python-slack-sdk/slack_sdk/socket_mode/async_client.py@401d15c:L43-L58 (issue_new_wss_url), L148-L150
 *      (disconnect) — the address by apps.connections.open; any disconnect, a warning too, means a new connection;
 *      отступление: SDK ждёт Retry-After только на ratelimited, здесь любая ошибка — пауза, растущая до 30 с
 * ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221f:L1301-L1340 (_restart_socket_mode,
 *      _socket_watchdog_loop) — a dead socket is reopened by a watchdog; here the loop that reads the socket reopens it
 */
final class SlackSocket
{
    private const SEEN_MAX = 2000;
    private const PAUSE_MAX = 30;

    /** @var array<string, true> */
    private array $seen = [];
    private bool $connected = false;

    /**
     * @param Closure(array<string, mixed>): void $handle an acknowledged envelope
     * @param (Closure(string): SocketLink)|null $connect opens a socket at an address
     */
    public function __construct(
        private readonly SlackApi $api,
        #[\SensitiveParameter] private readonly string $appToken,
        private readonly Closure $handle,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?Closure $connect = null,
    ) {
    }

    public function connected(): bool
    {
        return $this->connected;
    }

    /** Reads Socket Mode until cancelled. */
    public function run(Cancellation $cancellation): void
    {
        $pause = 1;
        while (!$cancellation->isRequested()) {
            try {
                $answer = $this->api->call('apps.connections.open', [], $this->appToken);
                $url = Json::str($answer, 'url');
                if (!\str_starts_with($url, 'wss://')) {
                    throw new SlackException('apps.connections.open', 'bad_answer');
                }
                $link = $this->connect === null ? AmpSocketLink::open($url, $cancellation) : ($this->connect)($url);
            } catch (CancelledException) {
                return;
            } catch (SlackException $e) {
                $wrongToken = \in_array($e->error, ['invalid_auth', 'not_authed', 'missing_args'], true);
                $this->logger->warning('Slack Socket Mode did not open', ['error' => $e->error]);
                $this->sleep($wrongToken ? 60 : $pause, $cancellation);
                $pause = \min(self::PAUSE_MAX, $pause * 2);
                continue;
            } catch (Throwable $e) {
                $this->logger->warning('Slack Socket Mode did not connect', ['error' => $e::class]);
                $this->sleep($pause, $cancellation);
                $pause = \min(self::PAUSE_MAX, $pause * 2);
                continue;
            }
            $this->connected = true;
            $healthy = $this->read($link, $cancellation);
            $this->connected = false;
            $link->close();
            $pause = $healthy ? 1 : \min(self::PAUSE_MAX, $pause * 2);
            if (!$healthy) {
                $this->sleep($pause, $cancellation);
            }
        }
    }

    /** @return bool whether the socket worked (hello came) before it ended */
    private function read(SocketLink $link, Cancellation $cancellation): bool
    {
        $hello = false;
        while (true) {
            try {
                $frame = $link->receive($cancellation);
            } catch (CancelledException) {
                return $hello;
            } catch (Throwable $e) {
                $this->logger->info('Slack socket closed', ['error' => $e::class]);
                return $hello;
            }
            if ($frame === null) {
                return $hello;
            }
            try {
                $envelope = \json_decode($frame, true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            if (!\is_array($envelope)) {
                continue;
            }
            $envelope = Json::map($envelope);
            $type = Json::str($envelope, 'type');
            if ($type === 'hello') {
                $hello = true;
                $this->logger->info('Slack Socket Mode connected');
                continue;
            }
            if ($type === 'disconnect') {
                $reason = Json::str($envelope, 'reason');
                if ($reason === 'link_disabled') {
                    // Socket Mode was turned off in the app settings: nothing comes until it is on again
                    $this->logger->error('Slack Socket Mode is turned off for the app');
                    $this->sleep(60, $cancellation);
                    return true;
                }
                $this->logger->info('Slack asks to reconnect', ['reason' => $reason]);
                return true;
            }
            $id = Json::str($envelope, 'envelope_id');
            if ($id === '') {
                continue;
            }
            // acknowledged before it is handled: Slack does not wait for the agent
            try {
                $link->send(\json_encode(['envelope_id' => $id], \JSON_THROW_ON_ERROR));
            } catch (Throwable $e) {
                $this->logger->info('An envelope was not acknowledged', ['error' => $e::class]);
            }
            if (isset($this->seen[$id])) {
                continue;
            }
            $this->seen[$id] = true;
            if (\count($this->seen) > self::SEEN_MAX) {
                $this->seen = \array_slice($this->seen, -\intdiv(self::SEEN_MAX, 2), null, true);
            }
            async(function () use ($envelope): void {
                try {
                    ($this->handle)($envelope);
                } catch (Throwable $e) {
                    $this->logger->warning('A Slack envelope was not handled', ['error' => $e->getMessage()]);
                }
            });
        }
    }

    private function sleep(int $seconds, Cancellation $cancellation): void
    {
        try {
            delay($seconds, cancellation: $cancellation);
        } catch (CancelledException) {
        }
    }
}
