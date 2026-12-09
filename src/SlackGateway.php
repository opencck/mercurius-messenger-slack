<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

use Amp\Cancellation;
use Closure;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Slack as a whole: who the bot is (auth.test), the names of people (users.info, kept an hour), Socket Mode and the
 * channel. A message goes to `$messages`, a press — to the channel's memory (an answer with text is shown to the
 * presser) and to `$presses`.
 *
 * spec: brief/channels.md#slack-подключение
 */
final class SlackGateway
{
    private const NAME_TTL = 3600;

    public readonly SlackMessenger $messenger;
    public readonly EventParser $parser;
    private ?SlackSocket $socket = null;
    /** @var array<string, array{?string, float}> user => [name, when] */
    private array $names = [];
    /** @var array<string, array{?string, float}> channel => [name, when] */
    private array $titles = [];

    public function __construct(
        private readonly SlackApi $api,
        #[\SensitiveParameter] private readonly string $appToken,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?SlackMessenger $messenger = null,
        /** a message of a channel is answered in its own thread; false — in the channel */
        bool $replyInThread = true,
    ) {
        $this->messenger = $messenger ?? new SlackMessenger($api, $logger);
        $this->parser = new EventParser($this->nameOf(...), $this->titleOf(...), $this->messenger->spokeIn(...), $replyInThread);
    }

    /**
     * Who the bot is; false — the bot token does not work.
     */
    public function identify(): bool
    {
        try {
            $me = $this->api->call('auth.test');
        } catch (SlackException $e) {
            $this->logger->error('Slack bot token does not work', ['error' => $e->error]);
            return false;
        }
        $this->parser->identify(Json::str($me, 'user_id'), Json::str($me, 'bot_id'), Json::str($me, 'team_id'));
        return true;
    }

    /**
     * Reads Socket Mode until cancelled.
     *
     * @param Closure(IncomingMessage): mixed $messages
     * @param Closure(IncomingCallback): mixed $presses
     * @param (Closure(string): SocketLink)|null $connect
     */
    public function run(Closure $messages, Closure $presses, Cancellation $cancellation, ?Closure $connect = null): void
    {
        $this->socket = new SlackSocket($this->api, $this->appToken, $this->handler($messages, $presses), $this->logger, $connect);
        $this->socket->run($cancellation);
    }

    /**
     * What an envelope becomes, for Socket Mode and for the webhook alike.
     *
     * @param Closure(IncomingMessage): mixed $messages
     * @param Closure(IncomingCallback): mixed $presses
     * @return Closure(array<string, mixed>): void
     */
    public function handler(Closure $messages, Closure $presses): Closure
    {
        return function (array $envelope) use ($messages, $presses): void {
            $incoming = $this->parser->parse(Json::map($envelope));
            if ($incoming instanceof IncomingCallback) {
                $this->messenger->remember($incoming, $this->parser->pressThread());
                $presses($incoming);
            } elseif ($incoming instanceof IncomingMessage) {
                // a stream in a thread of a channel is for the person who asked there
                if (!$incoming->isPrivateChat && $incoming->threadId !== null && !$incoming->fromBot) {
                    $this->messenger->heard($incoming->chatId, $incoming->threadId, $incoming->userId, $this->parser->team());
                }
                $messages($incoming);
            }
        };
    }

    public function connected(): bool
    {
        return $this->socket?->connected() ?? false;
    }

    /** The name of a channel (conversations.info, kept an hour): the owner's card names the place; null — unknown. */
    public function titleOf(string $messenger): ?string
    {
        $now = \microtime(true);
        $known = $this->titles[$messenger] ?? null;
        if ($known !== null && $known[1] > $now - (float) self::NAME_TTL) {
            return $known[0];
        }
        $title = null;
        try {
            $answer = $this->api->call('conversations.info', ['channel' => $messenger], form: true);
            $title = \trim(Json::str(Json::map($answer['channel'] ?? null), 'name'));
            $title = $title === '' ? null : $title;
        } catch (SlackException $e) {
            $this->logger->info('The name of a Slack channel is unknown', ['error' => $e->error]);
        }
        if (\count($this->titles) > 5000) {
            $this->titles = [];
        }
        $this->titles[$messenger] = [$title, $now];
        return $title;
    }

    /** The name a person shows in the workspace; null — unknown. */
    public function nameOf(string $user): ?string
    {
        $now = \microtime(true);
        $known = $this->names[$user] ?? null;
        if ($known !== null && $known[1] > $now - (float) self::NAME_TTL) {
            return $known[0];
        }
        $name = null;
        try {
            $answer = $this->api->call('users.info', ['user' => $user], form: true);
            $info = Json::map($answer['user'] ?? null);
            $profile = Json::map($info['profile'] ?? null);
            foreach ([Json::str($profile, 'display_name'), Json::str($info, 'real_name'), Json::str($info, 'name')] as $candidate) {
                if (\trim($candidate) !== '') {
                    $name = \trim($candidate);
                    break;
                }
            }
        } catch (SlackException $e) {
            $this->logger->info('The name of a Slack user is unknown', ['error' => $e->error]);
        }
        if (\count($this->names) > 5000) {
            $this->names = [];
        }
        $this->names[$user] = [$name, $now];
        return $name;
    }
}
