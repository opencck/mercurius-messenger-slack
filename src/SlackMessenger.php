<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\ChatTypes;
use Mercurius\Messenger\Formatting;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\MediaKind;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;
use Mercurius\Messenger\SessionStatus;
use Mercurius\Messenger\SessionStatusMessenger;
use Mercurius\Messenger\StepState;
use Mercurius\Messenger\AnswerStreamMessenger;
use Mercurius\Messenger\TextSplitter;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;

/**
 * Slack as a channel: chats are `slack:<channel>` (a person's id opens the private chat with them), a message id is its
 * `ts`, a thread is the `ts` of its root. Markdown of the agent becomes mrkdwn; a text over 4000 characters goes in
 * parts; buttons are Block Kit `actions` under the text. One message a second per chat, as Slack asks.
 *
 * spec: brief/channels.md#slack-разметка-кнопки-и-файлы
 * ref: docs/notes/slack-agents.md §5.1 (chat.postMessage: 4000 знаков, thread_ts корня, личка по id пользователя),
 *      §5.2 (chat.update, chat.delete, chat.postEphemeral), §6 (кнопки: 75 знаков, value до 2000, 25 в actions),
 *      §8 (загрузка файла в три шага), §9 (1 сообщение в секунду на канал)
 * ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221f:L1458-L1461 (_format_chunks) — mrkdwn, then
 *      parts by the limit; hermes posts through slack_sdk, here the Web API calls are our own
 */
final class SlackMessenger implements Messenger, ChatTypes, AnswerStreamMessenger, \Mercurius\Messenger\StepDetailMessenger, SessionStatusMessenger
{
    public const NAME = EventParser::NAME;
    public const PREFIX = EventParser::PREFIX;
    /** characters of `text` Slack shows whole */
    public const TEXT_MAX = 4000;
    /** characters of the `markdown` blocks of one message */
    public const MARKDOWN_MAX = 12000;
    /** characters of the text of a section block */
    private const SECTION_MAX = 3000;
    /** what Slack takes in one upload (its own limit is 1 GB) */
    public const UPLOAD_MAX = 1_000_000_000;
    /** what the adapter downloads by default */
    public const DOWNLOAD_MAX = 100_000_000;
    /** a press is answered within this many seconds (Slack's response_url lives 30 minutes; ours is shorter) */
    private const PRESS_TTL = 600;
    /** private chats kept by the person's id: the oldest is forgotten and opened again when needed */
    private const PRIVATE_CHATS_MAX = 1000;
    /** characters of text one stream holds */
    private const STREAM_MAX = 12000;
    /** threads the bot answered in, kept to wake it there without a mention; the oldest is forgotten */
    private const THREADS_MAX = 5000;

    /** @var array<string, float> chat => when the last message went there */
    private array $lastSend = [];
    /** @var array<string, string> a person's id => the id of the private chat Slack opened with them */
    private array $privateChats = [];
    /** @var array<string, array{string, string}> chat/thread => [user, team] who asked there */
    private array $askers = [];
    /** @var array<string, array{chat: string, thread: string, recipient: array{string, string}|null, ts: string|null, length: int}> */
    private array $streams = [];
    private int $streamCount = 0;
    private bool $statusOff = false;
    /** @var array<string, string> chat/message of a press => the press whose answer waits */
    private array $answers = [];
    /** @var array<string, true> channel/thread ts => the bot answered there */
    private array $threads = [];
    /** @var array<string, array{string, string, float, string, string}> press id => [chat, user, when, message, thread] */
    private array $presses = [];

    public function __construct(
        private readonly SlackApi $api,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** seconds between two messages to one chat */
        private readonly float $sendInterval = 1.0,
        private readonly int $downloadLimit = self::DOWNLOAD_MAX,
        /** seconds an answer to a press waits for the pressed message to change: then the answer is not repeated */
        private readonly float $answerWait = 1.5,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            canEdit: true,
            maxMessageLength: self::MARKDOWN_MAX,
            supportsButtons: true,
            canDelete: true,
            formatting: Formatting::SlackMrkdwn,
            maxButtons: 25,
            maxButtonsPerRow: 5,
            maxButtonTextLength: 75,
            maxButtonDataBytes: Button::MAX_DATA_BYTES,
            minSendInterval: $this->sendInterval,
            threads: true,
            topics: false,
            uploadLimitBytes: self::UPLOAD_MAX,
            downloadLimitBytes: $this->downloadLimit,
        );
    }

    public function kindOf(string $chatId): ?ChatType
    {
        return \str_starts_with($chatId, self::PREFIX) ? EventParser::kindOf($chatId) : null;
    }

    /** A press is remembered a while: its answer with a text is a message only the presser sees. */
    /** @param string|null $thread the thread of the pressed message: the answer stays there */
    public function remember(IncomingCallback $press, ?string $thread = null): void
    {
        $now = \microtime(true);
        $this->presses = \array_filter($this->presses, static fn(array $p): bool => $p[2] > $now - (float) self::PRESS_TTL);
        $this->presses[$press->callbackId] = [$press->chatId, $press->userId, $now, $press->messageId ?? '', $thread ?? ''];
    }

    public function send(OutgoingMessage $message): SendResult
    {
        $refused = Button::overLimit($message->buttons, Button::MAX_DATA_BYTES);
        if ($refused !== null) {
            return $refused;
        }
        // spec: brief/channels.md#slack-разметка-кнопки-и-файлы — the agent's Markdown goes as a `markdown` block (up to
        //       12 000 characters) with a mrkdwn `text` for notifications; a refused block is sent again as mrkdwn
        $markdown = $message->parseMode === ParseMode::Markdown;
        $source = $markdown ? $message->text : self::render($message->text, $message->parseMode);
        $parts = self::split($source, $markdown ? self::MARKDOWN_MAX : self::TEXT_MAX);
        $base = [
            'channel' => $this->target($message->chatId),
            'unfurl_links' => !$message->disableLinkPreview,
            'unfurl_media' => !$message->disableLinkPreview,
        ];
        if ($message->threadId !== null && $message->threadId !== '') {
            $base['thread_ts'] = $message->threadId;
            $this->spoke($base['channel'], $message->threadId);
        }
        $ids = [];
        foreach ($parts as $index => $part) {
            $buttons = $index === \count($parts) - 1 ? $message->buttons : [];
            if ($markdown) {
                $sent = $this->post($message->chatId, $base + [
                    'text' => self::cut(SlackText::toMrkdwn($part), self::TEXT_MAX),
                    'blocks' => \array_merge([['type' => 'markdown', 'text' => $part === '' ? ' ' : $part]], self::actions($buttons)),
                ]);
                if ($sent instanceof SlackException && self::kind($sent) === SendErrorKind::BadFormat) {
                    $this->logger->notice('Slack refused a markdown block, sending mrkdwn', ['error' => $sent->error]);
                    $sent = $this->postText($message->chatId, $base, SlackText::toMrkdwn($part), $buttons, $ids);
                }
            } else {
                $sent = $this->postText($message->chatId, $base, $part, $buttons, $ids);
            }
            if ($sent instanceof SlackException) {
                return SendResult::failed(self::kind($sent), $sent->error, $sent->error === 'ratelimited' ? 1 : null, $ids[0] ?? null, \array_slice($ids, 1));
            }
            if ($sent !== '') {
                $ids[] = $sent;
            }
        }
        return SendResult::ok($ids[0] ?? null, \array_slice($ids, 1));
    }

    /**
     * mrkdwn text in parts of 4000, the buttons under the last part.
     *
     * @param array<string, mixed> $base
     * @param list<list<Button>> $buttons
     * @param list<string> $ids the ids of parts sent before; the parts sent here but the last are added
     * @return string|SlackException the id of the last part
     */
    private function postText(string $chatId, array $base, string $text, array $buttons, array &$ids): string|SlackException
    {
        $chunks = self::split($text, self::TEXT_MAX);
        $last = '';
        foreach ($chunks as $i => $chunk) {
            if ($last !== '') {
                $ids[] = $last;
            }
            $params = $base + ['text' => $chunk === '' ? ' ' : $chunk];
            if ($i === \count($chunks) - 1 && $buttons !== []) {
                $params['blocks'] = self::blocks($chunk, $buttons);
            }
            $sent = $this->post($chatId, $params);
            if ($sent instanceof SlackException) {
                return $sent;
            }
            $last = $sent;
        }
        return $last;
    }

    /**
     * @param array<string, mixed> $params
     * @return string|SlackException the ts of the message
     */
    private function post(string $chatId, array $params): string|SlackException
    {
        $this->pace($chatId);
        try {
            $answer = $this->api->call('chat.postMessage', $params);
        } catch (SlackException $e) {
            $this->logger->notice('Slack refused a message', ['error' => $e->error]);
            return $e;
        }
        $this->rememberChat($chatId, Json::str($answer, 'channel'));
        return Json::str($answer, 'ts');
    }

    /** @return non-empty-list<string> */
    private static function split(string $text, int $max): array
    {
        if ($text === '') {
            return [''];
        }
        $parts = (new TextSplitter($max, static fn(string $s): int => \mb_strlen($s)))->split($text);
        return $parts === [] ? [''] : $parts;
    }

    private static function cut(string $text, int $max): string
    {
        return \mb_strlen($text) > $max ? \mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    /** @param list<list<Button>> $buttons */
    public function edit(string $chatId, string $messageId, string $text, ParseMode $parseMode = ParseMode::Plain, array $buttons = []): SendResult
    {
        $refused = Button::overLimit($buttons, Button::MAX_DATA_BYTES);
        if ($refused !== null) {
            return $refused;
        }
        unset($this->answers[$chatId . '/' . $messageId]);
        $base = ['channel' => $this->target($chatId), 'ts' => $messageId];
        $mrkdwn = self::cut(self::render($text, $parseMode), self::TEXT_MAX);
        // an empty list of blocks takes the old buttons away
        $plain = $base + ['text' => $mrkdwn === '' ? ' ' : $mrkdwn, 'blocks' => $buttons === [] ? [] : self::blocks($mrkdwn, $buttons)];
        $params = $parseMode === ParseMode::Markdown
            ? $base + ['text' => $mrkdwn === '' ? ' ' : $mrkdwn, 'blocks' => \array_merge([['type' => 'markdown', 'text' => self::cut($text, self::MARKDOWN_MAX) ?: ' ']], self::actions($buttons))]
            : $plain;
        try {
            try {
                $this->api->call('chat.update', $params);
            } catch (SlackException $e) {
                if ($params === $plain || self::kind($e) !== SendErrorKind::BadFormat) {
                    throw $e;
                }
                $this->api->call('chat.update', $plain);
            }
        } catch (SlackException $e) {
            return SendResult::failed(self::kind($e), $e->error);
        }
        return SendResult::ok($messageId);
    }

    public function answerCallback(string $callbackId, ?string $text = null, bool $alert = false): void
    {
        $press = $this->presses[$callbackId] ?? null;
        if ($press === null || $text === null || \trim($text) === '') {
            return;
        }
        if ($alert || $press[3] === '') {
            $this->ephemeral($press, $text);
            return;
        }
        // Telegram shows the answer to a press for a moment, Slack keeps it as a message: when the pressed card is
        // changed to say the same, the answer is not shown twice
        $key = $press[0] . '/' . $press[3];
        $this->answers[$key] = $callbackId;
        async(function () use ($key, $callbackId, $press, $text): void {
            delay($this->answerWait);
            if (($this->answers[$key] ?? null) === $callbackId) {
                unset($this->answers[$key]);
                $this->ephemeral($press, $text);
            }
        });
    }

    /** @param array{string, string, float, string, string} $press */
    private function ephemeral(array $press, string $text): void
    {
        try {
            $this->api->call('chat.postEphemeral', ['channel' => $this->target($press[0]), 'user' => $press[1], 'text' => \mb_substr(self::render($text, ParseMode::Plain), 0, self::TEXT_MAX)] + ($press[4] === '' ? [] : ['thread_ts' => $press[4]]));
        } catch (SlackException $e) {
            $this->logger->info('The answer to a press was not shown', ['error' => $e->error]);
        }
    }

    public function delete(string $chatId, string $messageId): bool
    {
        try {
            $this->api->call('chat.delete', ['channel' => $this->target($chatId), 'ts' => $messageId]);
            return true;
        } catch (SlackException) {
            return false;
        }
    }

    public function leave(string $chatId): bool
    {
        try {
            $this->api->call('conversations.leave', ['channel' => $this->target($chatId)]);
            return true;
        } catch (SlackException) {
            return false;
        }
    }

    /**
     * ref: references/python-slack-sdk/slack_sdk/web/async_client.py@401d15c:L4982-L5134 (files_upload_v2) — three steps:
     *      files.getUploadURLExternal, the bytes to its address, files.completeUploadExternal with the channel and topic
     */
    public function sendFile(string $chatId, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult
    {
        if (\strlen($content) > self::UPLOAD_MAX) {
            return SendResult::failed(SendErrorKind::TooLong, 'file over the upload limit');
        }
        $comment = $caption === null || \trim($caption) === '' ? null : self::render($caption, $captionMode);
        if ($comment !== null && \mb_strlen($comment) > self::TEXT_MAX) {
            return SendResult::failed(SendErrorKind::TooLong, \sprintf('the caption has %d characters, the limit is %d', \mb_strlen($comment), self::TEXT_MAX));
        }
        $name = \basename($fileName) ?: 'file';
        try {
            $slot = $this->api->call('files.getUploadURLExternal', ['filename' => $name, 'length' => \strlen($content)], form: true);
            $url = $slot['upload_url'] ?? null;
            $id = $slot['file_id'] ?? null;
            if (!\is_string($url) || !\is_string($id)) {
                return SendResult::failed(SendErrorKind::Unknown, 'no upload address');
            }
            $this->api->upload($url, $content);
            $complete = ['files' => [['id' => $id, 'title' => $name]], 'channel_id' => $this->target($chatId)];
            if ($threadId !== null && $threadId !== '') {
                $complete['thread_ts'] = $threadId;
            }
            if ($comment !== null) {
                $complete['initial_comment'] = $comment;
            }
            $this->pace($chatId);
            $this->api->call('files.completeUploadExternal', $complete);
        } catch (SlackException $e) {
            $this->logger->notice('Slack refused a file', ['error' => $e->error]);
            return SendResult::failed(self::kind($e), $e->error);
        }
        return SendResult::ok($id);
    }

    public function sendMedia(string $chatId, MediaKind $kind, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult
    {
        return $this->sendFile($chatId, $fileName, $content, $caption, $threadId, $captionMode);
    }

    public function download(string $fileId, int $maxBytes): ?string
    {
        if (!\str_starts_with($fileId, self::PREFIX)) {
            return null;
        }
        return $this->api->download(\substr($fileId, \strlen(self::PREFIX)), \min($maxBytes, $this->downloadLimit));
    }

    /** A bot in Slack has no typing; the status of an agent session is another interface. */
    public function typing(string $chatId): void
    {
    }

    /**
     * The person who asked in a thread of a channel: a stream there is for them (Slack wants `recipient_user_id`).
     */
    public function heard(string $chatId, string $threadId, string $userId, string $teamId): void
    {
        if (\count($this->askers) >= self::THREADS_MAX) {
            \array_shift($this->askers);
        }
        $this->askers[$chatId . '/' . $threadId] = [$userId, $teamId];
    }

    /**
     * spec: brief/channels.md#slack-ответ-статус-и-стрим — `processing` while the run goes (Slack shows "Working…" and a
     * stop button), `active` after; a session is a thread. A workspace that turned it off is not asked again.
     * ref: references/bolt-python-support-agent/claude-agent-sdk/listeners/events/message.py@113837e:L79-L81, L108-L122 —
     *      `processing` before the answer, `active` after it and after a failure; отступление: отказ рабочего
     *      пространства запоминается, и статус больше не ставится
     */
    public function setStatus(string $chatId, ?string $threadId, SessionStatus $status): bool
    {
        if ($threadId === null || $threadId === '' || $this->statusOff) {
            return false;
        }
        try {
            $this->api->call('agents.sessions.setStatus', ['channel_id' => $this->target($chatId), 'thread_ts' => $threadId, 'status' => $status === SessionStatus::Working ? 'processing' : 'active']);
            return true;
        } catch (SlackException $e) {
            $this->statusOff = \in_array($e->error, ['feature_disabled', 'not_allowed_token_type', 'missing_scope'], true);
            $this->logger->info('Slack did not set the status of a session', ['error' => $e->error]);
            return false;
        }
    }

    /**
     * A stream of the run in the thread: opened with its first step or text (Slack does not open an empty one), steps as
     * `task_update`, text as `markdown_text`, up to 12 000 characters.
     *
     * ref: docs/notes/slack-agents.md §5 (chat.startStream, thread_ts, recipient in a channel, one mode of content)
     */
    public function startStream(string $chatId, ?string $threadId, string $text): ?string
    {
        if ($threadId === null || $threadId === '') {
            return null;
        }
        $recipient = null;
        if (EventParser::kindOf($chatId) !== ChatType::Private) {
            $recipient = $this->askers[$chatId . '/' . $threadId] ?? null;
            if ($recipient === null) {
                return null;
            }
        }
        $id = 's' . ++$this->streamCount;
        if (\count($this->streams) >= 100) {
            \array_shift($this->streams);
        }
        $this->streams[$id] = ['chat' => $chatId, 'thread' => $threadId, 'recipient' => $recipient, 'ts' => null, 'length' => 0];
        if ($text !== '' && !$this->streamChunks($id, [['type' => 'markdown_text', 'text' => $text]])) {
            unset($this->streams[$id]);
            return null;
        }
        return $id;
    }

    public function appendStream(string $chatId, string $streamId, string $delta): bool
    {
        return $delta === '' || $this->streamChunks($streamId, [['type' => 'markdown_text', 'text' => $delta]]);
    }

    public function streamStep(string $chatId, string $streamId, string $stepId, string $title, StepState $state): bool
    {
        return $this->streamChunks($streamId, [[
            'type' => 'task_update',
            'id' => \mb_substr($stepId, 0, 64),
            'title' => \mb_substr($title, 0, 256),
            'status' => self::taskStatus($state),
        ]]);
    }

    /**
     * A step with what it is: the title names the tool and what it works on, the details say how it ended. In a channel
     * the caller has already taken the target and the reason out.
     */
    public function streamStepInfo(string $chatId, string $streamId, string $stepId, string $title, StepState $state, \Mercurius\Messenger\StepInfo $info): bool
    {
        $details = \implode(' · ', \array_filter([$info->note, $state === StepState::Failed ? $info->reason : ''], static fn (string $s): bool => $s !== ''));

        return $this->streamChunks($streamId, [[
            'type' => 'task_update',
            'id' => \mb_substr($stepId, 0, 64),
            'title' => \mb_substr($info->target === '' ? $info->tool : $info->tool . '(' . $info->target . ')', 0, 256),
            'status' => self::taskStatus($state),
        ] + ($details === '' ? [] : ['details' => \mb_substr($details, 0, 256)])]);
    }

    private static function taskStatus(StepState $state): string
    {
        return match ($state) {
            StepState::Running => 'in_progress',
            StepState::Done => 'complete',
            StepState::Failed => 'error',
        };
    }

    /** False when the final text did not fit the stream: the caller sends it as messages; the stream is closed anyway. */
    public function stopStream(string $chatId, string $streamId, ?string $finalText = null, ?string $feedback = null): bool
    {
        $stream = $this->streams[$streamId] ?? null;
        if ($stream === null) {
            return false;
        }
        $text = $finalText ?? '';
        $fits = \mb_strlen($text) + $stream['length'] <= self::STREAM_MAX;
        $chunks = $text !== '' && $fits ? [['type' => 'markdown_text', 'text' => $text]] : [];
        if ($stream['ts'] === null) {
            if ($chunks === []) {
                unset($this->streams[$streamId]);
                return $text === '';
            }
            if (!$this->streamChunks($streamId, $chunks)) {
                unset($this->streams[$streamId]);
                return false;
            }
            $chunks = [];
            $stream = $this->streams[$streamId];
        }
        $params = ['channel' => $this->target($stream['chat']), 'ts' => $stream['ts']] + ($chunks === [] ? [] : ['chunks' => $chunks]);
        if ($feedback !== null && $fits) {
            $params['blocks'] = [['type' => 'context_actions', 'elements' => [[
                'type' => 'feedback_buttons',
                'action_id' => 'feedback',
                'positive_button' => ['text' => ['type' => 'plain_text', 'text' => '👍'], 'value' => $feedback . ':up'],
                'negative_button' => ['text' => ['type' => 'plain_text', 'text' => '👎'], 'value' => $feedback . ':down'],
            ]]]];
        }
        unset($this->streams[$streamId]);
        try {
            $this->api->call('chat.stopStream', $params);
        } catch (SlackException $e) {
            $this->logger->notice('Slack did not close a stream', ['error' => $e->error]);
            return false;
        }
        return $fits;
    }

    /** @param list<array<string, mixed>> $chunks */
    private function streamChunks(string $streamId, array $chunks): bool
    {
        $stream = $this->streams[$streamId] ?? null;
        if ($stream === null) {
            return false;
        }
        $length = $stream['length'];
        foreach ($chunks as $chunk) {
            $length += \mb_strlen(Json::str($chunk, 'text'));
        }
        if ($length > self::STREAM_MAX) {
            return false;
        }
        try {
            if ($stream['ts'] === null) {
                $params = ['channel' => $this->target($stream['chat']), 'thread_ts' => $stream['thread'], 'chunks' => $chunks];
                if ($stream['recipient'] !== null) {
                    $params['recipient_user_id'] = $stream['recipient'][0];
                    $params['recipient_team_id'] = $stream['recipient'][1];
                }
                $ts = Json::str($this->api->call('chat.startStream', $params), 'ts');
                if ($ts === '') {
                    return false;
                }
                $this->spoke($this->target($stream['chat']), $stream['thread']);
                $stream['ts'] = $ts;
            } else {
                $this->api->call('chat.appendStream', ['channel' => $this->target($stream['chat']), 'ts' => $stream['ts'], 'chunks' => $chunks]);
            }
        } catch (SlackException $e) {
            $this->logger->notice('Slack refused a stream', ['error' => $e->error]);
            return false;
        }
        $stream['length'] = $length;
        $this->streams[$streamId] = $stream;
        return true;
    }

    /** The agent's text in mrkdwn; plain text only escaped. */
    private static function render(string $text, ParseMode $mode): string
    {
        return match ($mode) {
            ParseMode::Plain => \str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text),
            ParseMode::Html => \str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], \html_entity_decode(\strip_tags($text), \ENT_QUOTES | \ENT_HTML5)),
            default => SlackText::toMrkdwn($text),
        };
    }

    /**
     * The text in sections and a row of buttons per `actions` block.
     *
     * @param list<list<Button>> $buttons
     * @return list<array<string, mixed>>
     */
    private static function blocks(string $text, array $buttons): array
    {
        $blocks = [];
        if (\trim($text) !== '') {
            for ($start = 0, $length = \mb_strlen($text); $start < $length; $start += self::SECTION_MAX) {
                $blocks[] = ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => \mb_substr($text, $start, self::SECTION_MAX)]];
            }
        }
        return \array_slice(\array_merge($blocks, self::actions($buttons)), 0, 50);
    }

    /**
     * A row of buttons per `actions` block.
     *
     * @param list<list<Button>> $buttons
     * @return list<array<string, mixed>>
     */
    private static function actions(array $buttons): array
    {
        $blocks = [];
        foreach ($buttons as $r => $row) {
            $elements = [];
            foreach (\array_slice($row, 0, 25) as $i => $button) {
                $elements[] = [
                    'type' => 'button',
                    'action_id' => 'b' . $r . '_' . $i,
                    'text' => ['type' => 'plain_text', 'text' => \mb_substr($button->text, 0, 75) ?: '·', 'emoji' => true],
                    'value' => $button->data,
                ];
            }
            if ($elements !== []) {
                $blocks[] = ['type' => 'actions', 'elements' => $elements];
            }
        }
        return \array_slice($blocks, 0, 49);
    }

    /** Whether the bot answered in a thread of a channel since the start: a message there is addressed to the bot. */
    public function spokeIn(string $messenger, string $thread): bool
    {
        return isset($this->threads[$messenger . '/' . $thread]);
    }

    private function spoke(string $messenger, string $thread): void
    {
        if (\count($this->threads) >= self::THREADS_MAX) {
            \array_shift($this->threads);
        }
        $this->threads[$messenger . '/' . $thread] = true;
    }

    /**
     * The Slack id of a chat. A private chat is named by the person (`slack:U…`), as a private chat of Telegram is named
     * by its person: Slack's own id of it (`D…`) is opened once and kept, since chat.update, files and ephemeral answers
     * need it. A chat that cannot be opened is tried as it is, and Slack's answer says what is wrong.
     *
     * ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221fa:L1958-L1988 (_ensure_dm_conversation) —
     *      conversations.open for a person's id, a bounded cache, the id as it is on failure
     */
    private function target(string $chatId): string
    {
        $id = \str_starts_with($chatId, self::PREFIX) ? \substr($chatId, \strlen(self::PREFIX)) : $chatId;
        if (isset($this->privateChats[$id]) || !\in_array($id[0] ?? '', ['U', 'W'], true)) {
            return $this->privateChats[$id] ?? $id;
        }
        try {
            $opened = Json::str(Json::map($this->api->call('conversations.open', ['users' => $id])['channel'] ?? null), 'id');
        } catch (SlackException $e) {
            $this->logger->notice('Slack did not open a private chat', ['error' => $e->error]);
            return $id;
        }
        $this->rememberChat($chatId, $opened);
        return $opened !== '' ? $opened : $id;
    }

    private function rememberChat(string $chatId, string $opened): void
    {
        $id = \str_starts_with($chatId, self::PREFIX) ? \substr($chatId, \strlen(self::PREFIX)) : $chatId;
        if ($opened !== '' && $opened !== $id && \in_array($id[0] ?? '', ['U', 'W'], true)) {
            if (\count($this->privateChats) >= self::PRIVATE_CHATS_MAX) {
                // the keys are ids of people (U…, W…), never numbers: shifting keeps them
                \array_shift($this->privateChats);
            }
            $this->privateChats[$id] = $opened;
        }
    }

    /** One message a second per chat: Slack holds back a burst it does not like. */
    private function pace(string $chatId): void
    {
        $now = \microtime(true);
        $wait = ($this->lastSend[$chatId] ?? 0.0) + $this->sendInterval - $now;
        if ($wait > 0) {
            delay($wait);
        }
        $this->lastSend[$chatId] = \microtime(true);
    }

    private static function kind(SlackException $e): SendErrorKind
    {
        return match ($e->error) {
            'channel_not_found', 'user_not_found', 'message_not_found' => SendErrorKind::NotFound,
            'not_in_channel', 'is_archived', 'restricted_action', 'cant_update_message', 'cant_delete_message', 'messages_tab_disabled', 'not_authed', 'invalid_auth', 'account_inactive', 'missing_scope', 'channel_is_archived' => SendErrorKind::Forbidden,
            'ratelimited', 'message_limit_exceeded' => SendErrorKind::RateLimited,
            'msg_too_long', 'msg_blocks_too_long', 'invalid_blocks', 'invalid_blocks_format', 'too_many_attachments', 'no_text' => SendErrorKind::BadFormat,
            'network', 'internal_error', 'fatal_error', 'service_unavailable', 'request_timeout', 'bad_answer' => SendErrorKind::Transient,
            'file_upload_size_restricted' => SendErrorKind::TooLong,
            default => SendErrorKind::Unknown,
        };
    }
}
