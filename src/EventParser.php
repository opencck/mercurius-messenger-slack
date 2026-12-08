<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

use Closure;
use DateTimeImmutable;
use Mercurius\Messenger\Attachment;
use Mercurius\Messenger\AttachmentKind;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;

/**
 * A Socket Mode envelope → the channel model: a message (`message.*`, `app_mention`, a slash command) or a press of a
 * button (`block_actions`). Every id of the channel carries the prefix `slack:` — chats, files, presses — so the
 * routing channel finds the adapter by it. The bot's own messages are dropped; other bots come marked. A mention seen
 * twice (`app_mention` and `message.channels` with one `ts`) gets one update id, so the deduplicator keeps one.
 *
 * ref: docs/notes/slack-agents.md §2.3 (конверт), §3 (события и подтипы), §7 (интерактив, слэш-команды)
 * ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221f:L397-L408 (_slack_mention_detection_text),
 *      L668-L673 (_unescape_slack_entities) — the text read as typed; hermes keeps far more context (threads, blocks)
 */
final class EventParser
{
    public const NAME = 'slack';
    public const PREFIX = 'slack:';
    /** the subtypes of `message` that carry a person's words; the rest (joins, deletions, topics) are not messages */
    private const WORDS = ['', 'file_share', 'thread_broadcast', 'message_changed'];

    private string $botUserId = '';
    private string $botId = '';
    private string $team = '';
    private ?string $pressThread = null;

    /**
     * @param (Closure(string): ?string)|null $names the display name of a user of the workspace; null — unknown
     * @param (Closure(string): ?string)|null $titles the name of a channel; null — unknown
     * @param (Closure(string, string): bool)|null $spoke whether the bot answered in a thread of a channel
     * @param bool $replyInThread a message of a channel opens its own thread and is answered there; false — in the channel
     */
    public function __construct(
        private readonly ?Closure $names = null,
        private readonly ?Closure $titles = null,
        private readonly ?Closure $spoke = null,
        private readonly bool $replyInThread = true,
    )
    {
    }

    /** Who the bot is (auth.test): its own messages are never taken as incoming. */
    public function identify(string $botUserId, string $botId, string $team = ''): void
    {
        $this->botUserId = $botUserId;
        $this->botId = $botId;
        $this->team = $team;
    }

    /**
     * spec: brief/channels.md#slack-подключение — one workspace per instance: what another one sends is dropped
     */
    private function foreign(string $team): bool
    {
        return $this->team !== '' && $team !== '' && $team !== $this->team;
    }

    public function botUserId(): string
    {
        return $this->botUserId;
    }

    /** The thread of the message the last press was on; null — not in a thread. */
    public function pressThread(): ?string
    {
        return $this->pressThread;
    }

    /** The workspace of the bot; '' — not known yet. */
    public function team(): string
    {
        return $this->team;
    }

    /**
     * @param array<string, mixed> $envelope a Socket Mode envelope (`type`, `payload`)
     */
    public function parse(array $envelope): IncomingMessage|IncomingCallback|null
    {
        $payload = Json::map($envelope['payload'] ?? null);
        return match ($envelope['type'] ?? null) {
            'events_api' => $this->event($payload),
            'interactive' => $this->press($payload),
            'slash_commands' => $this->command($payload),
            default => null,
        };
    }

    /** @param array<string, mixed> $payload */
    private function event(array $payload): ?IncomingMessage
    {
        $event = Json::map($payload['event'] ?? null);
        if ($this->foreign(Json::str($payload, 'team_id'))) {
            return null;
        }
        if (Json::str($event, 'type') === 'agent_session_stopped') {
            return $this->stopped($event);
        }
        $type = Json::str($event, 'type');
        if ($type !== 'message' && $type !== 'app_mention') {
            return null;
        }
        $subtype = Json::str($event, 'subtype');
        if (!\in_array($subtype, self::WORDS, true)) {
            return null;
        }
        $edited = $subtype === 'message_changed';
        $message = $edited ? Json::map($event['message'] ?? null) : $event;
        $messenger = Json::str($event, 'channel');
        $user = Json::str($message, 'user');
        $botId = Json::str($message, 'bot_id');
        if ($messenger === '' || ($user === '' && $botId === '')) {
            return null;
        }
        if (($botId !== '' && $botId === $this->botId) || ($user !== '' && $user === $this->botUserId)) {
            return null;
        }
        $ts = Json::str($message, 'ts');
        if ($ts === '') {
            return null;
        }
        $thread = Json::str($message, 'thread_ts');
        $inThread = $thread !== '' && $thread !== $ts;
        $private = self::kindOf($messenger) === ChatType::Private || Json::str($event, 'channel_type') === 'im';
        $edit = $edited ? Json::str(Json::map($message['edited'] ?? null), 'ts') : '';
        $files = [];
        foreach (Json::maps($message['files'] ?? null) as $file) {
            $url = Json::str($file, 'url_private_download') ?: Json::str($file, 'url_private');
            if ($url !== '') {
                $mime = Json::str($file, 'mimetype');
                $files[] = new Attachment(self::kindOfFile($mime), self::PREFIX . $url, Json::str($file, 'name') ?: 'file', $mime === '' ? null : $mime, Json::int($file, 'size'));
            }
        }
        $author = $user !== '' ? $user : $botId;
        return new IncomingMessage(
            messenger: self::NAME,
            chatId: self::PREFIX . ($private && $user !== '' ? $user : $messenger),
            userId: $author,
            userName: null,
            displayName: $user !== '' && $this->names !== null ? ($this->names)($user) : (Json::str($message, 'username') ?: null),
            text: SlackText::fromSlack(Json::str($message, 'text')),
            messageId: $ts,
            replyToMessageId: $inThread ? $thread : null,
            isPrivateChat: $private,
            receivedAt: self::time($ts),
            // a mention arrives as app_mention and as message.channels with one ts: one update
            updateId: $messenger . ':' . $ts . ($edit === '' ? '' : ':' . $edit),
            // spec: brief/channels.md#slack-каналы-и-треды — in a channel the answer goes into the thread of the message:
            //      a message of the channel opens its own thread, and the thread is one conversation from the start; the
            //      owner's choice of 2026-12-05: a private chat too — each thread is a session of the agent
            // ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221fa:L4360-L4370 (_session_thread_ts) —
            //      a top-level message of a channel is the root of its thread; a private chat answers in place
            threadId: $inThread ? $thread : ($this->replyInThread ? $ts : null),
            isEdited: $edited,
            attachments: $files,
            fromBot: $botId !== '',
            chatTitle: !$private && $this->titles !== null ? ($this->titles)($messenger) : null,
            chatKind: $private ? ChatType::Private : ChatType::Group,
            threadIsConversation: $inThread || $this->replyInThread,
            threadStarterId: $inThread ? $this->starter($messenger, $thread, Json::str($message, 'parent_user_id')) : null,
        );
    }

    /**
     * Who the thread is of: its author, or the bot when it answered in it — a message there is addressed to the bot.
     *
     * ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221fa:L4154-L4180
     *      (_should_wake_on_unmentioned_message) — a thread the bot posted to wakes it without a mention
     */
    private function starter(string $messenger, string $thread, string $author): ?string
    {
        if ($this->botUserId !== '' && $this->spoke !== null && ($this->spoke)($messenger, $thread)) {
            return $this->botUserId;
        }
        return $author === '' ? null : $author;
    }

    /**
     * The stop button of a session: the command /stop of the person in that thread.
     *
     * spec: brief/channels.md#slack-личка-и-вкладка-агента — agent_session_stopped stops the runs of the thread
     *
     * @param array<string, mixed> $event
     */
    private function stopped(array $event): ?IncomingMessage
    {
        $messenger = Json::str($event, 'channel');
        $user = Json::str($event, 'user');
        $thread = Json::str($event, 'thread_ts');
        if ($messenger === '' || $user === '' || $thread === '') {
            return null;
        }
        $private = self::kindOf($messenger) === ChatType::Private;
        $stamp = Json::str($event, 'event_ts') ?: $thread;
        return new IncomingMessage(
            messenger: self::NAME,
            chatId: self::PREFIX . ($private ? $user : $messenger),
            userId: $user,
            userName: null,
            displayName: $this->names === null ? null : ($this->names)($user),
            text: '/stop',
            messageId: 'stop-' . $stamp,
            replyToMessageId: null,
            isPrivateChat: $private,
            receivedAt: self::time($stamp),
            updateId: 'stop:' . $messenger . ':' . $stamp,
            threadId: $thread,
            chatKind: $private ? ChatType::Private : ChatType::Group,
            threadIsConversation: true,
        );
    }

    /** @param array<string, mixed> $payload */
    private function press(array $payload): ?IncomingCallback
    {
        if (Json::str($payload, 'type') !== 'block_actions' || $this->foreign(Json::str(Json::map($payload['team'] ?? null), 'id'))) {
            return null;
        }
        $action = Json::maps($payload['actions'] ?? null)[0] ?? [];
        $user = Json::map($payload['user'] ?? null);
        $messenger = Json::str(Json::map($payload['channel'] ?? null), 'id');
        $userId = Json::str($user, 'id');
        $stamp = Json::str($action, 'action_ts');
        if ($messenger === '' || $userId === '' || $stamp === '') {
            return null;
        }
        $container = Json::map($payload['container'] ?? null);
        $messageTs = Json::str($container, 'message_ts');
        $this->pressThread = Json::str($container, 'thread_ts') ?: null;
        return new IncomingCallback(
            self::NAME,
            self::PREFIX . $stamp,
            self::PREFIX . (self::kindOf($messenger) === ChatType::Private ? $userId : $messenger),
            $userId,
            Json::str($user, 'name') ?: ($this->names === null ? null : ($this->names)($userId)),
            $messageTs === '' ? null : $messageTs,
            Json::str($action, 'value'),
            $messenger . ':' . $stamp,
        );
    }

    /**
     * `/mercurius set X` is the command `/set X` of the agent; `/mercurius` alone — `/start`.
     *
     * @param array<string, mixed> $payload
     */
    private function command(array $payload): ?IncomingMessage
    {
        $messenger = Json::str($payload, 'channel_id');
        $user = Json::str($payload, 'user_id');
        if ($messenger === '' || $user === '' || $this->foreign(Json::str($payload, 'team_id'))) {
            return null;
        }
        $words = \trim(SlackText::fromSlack(Json::str($payload, 'text')));
        $text = $words === '' ? '/start' : '/' . \ltrim($words, '/');
        $private = self::kindOf($messenger) === ChatType::Private;
        $stamp = Json::str($payload, 'trigger_id') ?: (string) \hrtime(true);
        return new IncomingMessage(
            messenger: self::NAME,
            chatId: self::PREFIX . ($private ? $user : $messenger),
            userId: $user,
            userName: Json::str($payload, 'user_name') ?: null,
            displayName: $this->names === null ? null : ($this->names)($user),
            text: $text,
            messageId: 'cmd-' . $stamp,
            replyToMessageId: null,
            isPrivateChat: $private,
            receivedAt: new DateTimeImmutable(),
            updateId: 'cmd:' . $stamp,
            chatKind: $private ? ChatType::Private : ChatType::Group,
        );
    }

    /**
     * The kind of a chat by its id: `D…` is a private chat with the bot, `C…` and `G…` are channels people share. A
     * user id (`U…`, `W…`) names the private chat with that person.
     */
    public static function kindOf(string $messenger): ChatType
    {
        $id = \str_starts_with($messenger, self::PREFIX) ? \substr($messenger, \strlen(self::PREFIX)) : $messenger;
        return match ($id[0] ?? '') {
            'D', 'U', 'W' => ChatType::Private,
            default => ChatType::Group,
        };
    }

    private static function kindOfFile(string $mime): AttachmentKind
    {
        return match (true) {
            \str_starts_with($mime, 'image/gif') => AttachmentKind::Animation,
            \str_starts_with($mime, 'image/') => AttachmentKind::Photo,
            \str_starts_with($mime, 'video/') => AttachmentKind::Video,
            \str_starts_with($mime, 'audio/') => AttachmentKind::Audio,
            default => AttachmentKind::Document,
        };
    }

    private static function time(string $ts): DateTimeImmutable
    {
        $seconds = (int) \explode('.', $ts, 2)[0];
        return (new DateTimeImmutable())->setTimestamp($seconds > 0 ? $seconds : \time());
    }
}
