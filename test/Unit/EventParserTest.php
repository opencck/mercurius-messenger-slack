<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack\Test\Unit;

use Mercurius\Messenger\AttachmentKind;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Slack\EventParser;
use PHPUnit\Framework\TestCase;

final class EventParserTest extends TestCase
{
    private EventParser $parser;

    protected function setUp(): void
    {
        $this->parser = new EventParser(static fn(string $user): ?string => $user === 'U1' ? 'Анна' : null, static fn(string $channel): ?string => $channel === 'C1' ? 'general' : null);
        $this->parser->identify('UBOT', 'BBOT');
    }

    /** @param array<string, mixed> $event */
    private function event(array $event): IncomingMessage|IncomingCallback|null
    {
        return $this->parser->parse(['type' => 'events_api', 'envelope_id' => 'e1', 'payload' => ['type' => 'event_callback', 'event_id' => 'Ev1', 'event' => $event]]);
    }

    public function testAPrivateMessage(): void
    {
        $m = $this->event(['type' => 'message', 'channel_type' => 'im', 'channel' => 'D1', 'user' => 'U1', 'text' => 'a &lt; b', 'ts' => '1700000000.000100']);

        self::assertInstanceOf(IncomingMessage::class, $m);
        self::assertSame(['slack', 'slack:U1', 'U1', 'Анна', 'a < b', '1700000000.000100'], [$m->messenger, $m->chatId, $m->userId, $m->displayName, $m->text, $m->messageId], 'a private chat is named by the person, as in Telegram');
        self::assertTrue($m->isPrivateChat);
        self::assertSame(ChatType::Private, $m->chatKind);
        self::assertSame('1700000000.000100', $m->threadId, 'the message opens a session of its own');
        self::assertNull($m->chatTitle, 'a private chat has no title to ask for');
        self::assertSame(1700000000, $m->receivedAt->getTimestamp());
    }

    public function testAMentionAndItsMessageAreOneUpdate(): void
    {
        $mention = $this->event(['type' => 'app_mention', 'channel' => 'C1', 'user' => 'U1', 'text' => '<@UBOT> привет', 'ts' => '1.2']);
        $message = $this->event(['type' => 'message', 'channel_type' => 'channel', 'channel' => 'C1', 'user' => 'U1', 'text' => '<@UBOT> привет', 'ts' => '1.2']);

        self::assertInstanceOf(IncomingMessage::class, $mention);
        self::assertInstanceOf(IncomingMessage::class, $message);
        self::assertSame($mention->dedupeKey(), $message->dedupeKey());
        self::assertFalse($mention->isPrivateChat);
        self::assertSame(ChatType::Group, $mention->chatKind);
        self::assertSame('<@UBOT> привет', $mention->text, 'the mention stays: a group reads who was addressed');
        self::assertSame('general', $mention->chatTitle, 'a channel is named by its name');
    }

    public function testAReplyInAThread(): void
    {
        $m = $this->event(['type' => 'message', 'channel' => 'C1', 'user' => 'U1', 'text' => 'да', 'ts' => '5.0', 'thread_ts' => '4.0']);

        self::assertInstanceOf(IncomingMessage::class, $m);
        self::assertSame('4.0', $m->threadId);
        self::assertTrue($m->threadIsConversation);
        self::assertSame('4.0', $m->replyToMessageId);
    }

    public function testAMessageOfAChannelOpensItsOwnThread(): void
    {
        // the answer goes into the thread of the message, and the thread is one conversation from its first message
        $m = $this->event(['type' => 'message', 'channel_type' => 'channel', 'channel' => 'C1', 'user' => 'U1', 'text' => 'вопрос', 'ts' => '4.0']);
        $private = $this->event(['type' => 'message', 'channel_type' => 'im', 'channel' => 'D1', 'user' => 'U1', 'text' => 'вопрос', 'ts' => '4.1']);

        self::assertInstanceOf(IncomingMessage::class, $m);
        self::assertSame('4.0', $m->threadId);
        self::assertTrue($m->threadIsConversation);
        self::assertNull($m->replyToMessageId);
        self::assertInstanceOf(IncomingMessage::class, $private);
        self::assertSame('4.1', $private->threadId, 'a private chat opens a thread too: a session of the agent');
        self::assertTrue($private->isPrivateChat);
    }

    public function testWithoutAnswersInThreadsAChannelIsOneConversation(): void
    {
        // the owner's choice (SLACK_REPLY_IN_THREAD=0): the answer goes into the channel, a real thread stays a thread
        $parser = new EventParser(replyInThread: false);
        $parser->identify('UBOT', 'BBOT');
        $event = static fn(array $e): array => ['type' => 'events_api', 'envelope_id' => 'e', 'payload' => ['event' => $e]];

        $top = $parser->parse($event(['type' => 'message', 'channel' => 'C1', 'user' => 'U1', 'text' => 'вопрос', 'ts' => '4.0']));
        $reply = $parser->parse($event(['type' => 'message', 'channel' => 'C1', 'user' => 'U1', 'text' => 'да', 'ts' => '5.0', 'thread_ts' => '4.0']));

        self::assertInstanceOf(IncomingMessage::class, $top);
        self::assertNull($top->threadId);
        self::assertFalse($top->threadIsConversation);
        self::assertInstanceOf(IncomingMessage::class, $reply);
        self::assertSame('4.0', $reply->threadId);
    }

    public function testTheStopOfASessionIsTheCommandStop(): void
    {
        $m = $this->event(['type' => 'agent_session_stopped', 'channel' => 'D1', 'thread_ts' => '4.0', 'user' => 'U1', 'event_ts' => '9.0']);

        self::assertInstanceOf(IncomingMessage::class, $m);
        self::assertSame(['slack:U1', 'U1', '/stop', '4.0', true], [$m->chatId, $m->userId, $m->text, $m->threadId, $m->isPrivateChat]);
    }

    public function testAThreadOfTheBotOrOneItAnsweredInIsAddressedToIt(): void
    {
        /** @var \ArrayObject<int, string> $spoke */
        $spoke = new \ArrayObject();
        $parser = new EventParser(null, null, static fn(string $channel, string $thread): bool => \in_array($channel . '/' . $thread, $spoke->getArrayCopy(), true));
        $parser->identify('UBOT', 'BBOT');
        $event = static fn(array $e): array => ['type' => 'events_api', 'envelope_id' => 'e', 'payload' => ['event' => $e]];

        $own = $parser->parse($event(['type' => 'message', 'channel' => 'C1', 'user' => 'U1', 'text' => 'ещё', 'ts' => '5.0', 'thread_ts' => '4.0', 'parent_user_id' => 'UBOT']));
        $other = $parser->parse($event(['type' => 'message', 'channel' => 'C1', 'user' => 'U1', 'text' => 'ещё', 'ts' => '5.1', 'thread_ts' => '4.1', 'parent_user_id' => 'U2']));
        $spoke->append('C1/4.1');
        $answered = $parser->parse($event(['type' => 'message', 'channel' => 'C1', 'user' => 'U1', 'text' => 'ещё', 'ts' => '5.2', 'thread_ts' => '4.1', 'parent_user_id' => 'U2']));

        self::assertInstanceOf(IncomingMessage::class, $own);
        self::assertSame('UBOT', $own->threadStarterId, 'the bot started the thread');
        self::assertInstanceOf(IncomingMessage::class, $other);
        self::assertSame('U2', $other->threadStarterId);
        self::assertInstanceOf(IncomingMessage::class, $answered);
        self::assertSame('UBOT', $answered->threadStarterId, 'the bot answered in the thread: it is the bot\'s branch too');
    }

    public function testAnEditIsANewUpdate(): void
    {
        $m = $this->event(['type' => 'message', 'subtype' => 'message_changed', 'channel' => 'C1', 'message' => ['user' => 'U1', 'text' => 'стало', 'ts' => '1.2', 'edited' => ['user' => 'U1', 'ts' => '1.9']]]);

        self::assertInstanceOf(IncomingMessage::class, $m);
        self::assertTrue($m->isEdited);
        self::assertSame('стало', $m->text);
        self::assertSame('C1:1.2:1.9', $m->updateId);
    }

    public function testAFile(): void
    {
        $m = $this->event(['type' => 'message', 'subtype' => 'file_share', 'channel' => 'D1', 'user' => 'U1', 'text' => '', 'ts' => '1.2', 'files' => [
            ['name' => 'a.png', 'mimetype' => 'image/png', 'size' => 10, 'url_private_download' => 'https://files.slack.com/files-pri/T1-F1/download/a.png'],
        ]]);

        self::assertInstanceOf(IncomingMessage::class, $m);
        self::assertCount(1, $m->attachments);
        self::assertSame(AttachmentKind::Photo, $m->attachments[0]->kind);
        self::assertSame('slack:https://files.slack.com/files-pri/T1-F1/download/a.png', $m->attachments[0]->fileId);
        self::assertSame(10, $m->attachments[0]->size);
    }

    public function testOwnMessagesAndServiceSubtypesAreDropped(): void
    {
        self::assertNull($this->event(['type' => 'message', 'channel' => 'C1', 'bot_id' => 'BBOT', 'text' => 'я', 'ts' => '1.2']));
        self::assertNull($this->event(['type' => 'message', 'channel' => 'C1', 'user' => 'UBOT', 'text' => 'я', 'ts' => '1.2']));
        self::assertNull($this->event(['type' => 'message', 'subtype' => 'channel_join', 'channel' => 'C1', 'user' => 'U1', 'ts' => '1.2']));
        self::assertNull($this->event(['type' => 'message', 'subtype' => 'message_deleted', 'channel' => 'C1', 'ts' => '1.2']));
        self::assertNull($this->event(['type' => 'reaction_added', 'user' => 'U1']));
    }

    public function testOpeningTheAppHomeIsNotAMessage(): void
    {
        self::assertNull($this->event(['type' => 'app_home_opened', 'user' => 'U1', 'channel' => 'D1', 'tab' => 'messages']));
    }

    public function testAnotherBotIsMarked(): void
    {
        $m = $this->event(['type' => 'message', 'subtype' => 'bot_message', 'channel' => 'C1', 'bot_id' => 'B2', 'text' => 'x', 'ts' => '1.2']);
        self::assertNull($m, 'bot_message is a service subtype');

        $m = $this->event(['type' => 'message', 'channel' => 'C1', 'bot_id' => 'B2', 'user' => 'U9', 'text' => 'x', 'ts' => '1.3']);
        self::assertInstanceOf(IncomingMessage::class, $m);
        self::assertTrue($m->fromBot);
    }

    public function testAPress(): void
    {
        $c = $this->parser->parse(['type' => 'interactive', 'envelope_id' => 'e2', 'payload' => [
            'type' => 'block_actions', 'user' => ['id' => 'U1', 'name' => 'anna'], 'channel' => ['id' => 'D1'],
            'container' => ['message_ts' => '7.0'], 'actions' => [['action_id' => 'a0', 'value' => 'ap:1:y', 'action_ts' => '8.5']],
        ]]);

        self::assertInstanceOf(IncomingCallback::class, $c);
        self::assertSame(['slack', 'slack:8.5', 'slack:U1', 'U1', '7.0', 'ap:1:y'], [$c->messenger, $c->callbackId, $c->chatId, $c->userId, $c->messageId, $c->data], 'a press in a private chat is a press in the chat of the person');
    }

    public function testAPressInAThreadKnowsItsThread(): void
    {
        $this->parser->parse(['type' => 'interactive', 'envelope_id' => 'e9', 'payload' => [
            'type' => 'block_actions', 'user' => ['id' => 'U1'], 'channel' => ['id' => 'D1'],
            'container' => ['message_ts' => '7.0', 'thread_ts' => '4.0'], 'actions' => [['value' => 'fb:1:up', 'action_ts' => '8.7']],
        ]]);

        self::assertSame('4.0', $this->parser->pressThread());
    }

    public function testASlashCommandIsACommandOfTheAgent(): void
    {
        $m = $this->parser->parse(['type' => 'slash_commands', 'envelope_id' => 'e3', 'payload' => ['command' => '/mercurius', 'text' => 'link ABCD2345', 'user_id' => 'U1', 'channel_id' => 'D1', 'trigger_id' => 't1']]);
        $empty = $this->parser->parse(['type' => 'slash_commands', 'envelope_id' => 'e4', 'payload' => ['command' => '/mercurius', 'text' => '', 'user_id' => 'U1', 'channel_id' => 'C1', 'trigger_id' => 't2']]);

        self::assertInstanceOf(IncomingMessage::class, $m);
        self::assertSame('/link ABCD2345', $m->text);
        self::assertSame('slack:U1', $m->chatId);
        self::assertTrue($m->isPrivateChat);
        self::assertInstanceOf(IncomingMessage::class, $empty);
        self::assertSame('/start', $empty->text);
        self::assertSame('slack:C1', $empty->chatId);
        self::assertFalse($empty->isPrivateChat);
    }

    public function testAnotherWorkspaceIsDropped(): void
    {
        $this->parser->identify('UBOT', 'BBOT', 'T1');

        self::assertNull($this->parser->parse(['type' => 'events_api', 'payload' => ['team_id' => 'T2', 'event' => ['type' => 'message', 'channel' => 'D1', 'user' => 'U1', 'text' => 'x', 'ts' => '1.2']]]));
        self::assertNotNull($this->parser->parse(['type' => 'events_api', 'payload' => ['team_id' => 'T1', 'event' => ['type' => 'message', 'channel' => 'D1', 'user' => 'U1', 'text' => 'x', 'ts' => '1.2']]]));
    }

    public function testKindOfAChat(): void
    {
        self::assertSame(ChatType::Private, EventParser::kindOf('slack:D1'));
        self::assertSame(ChatType::Private, EventParser::kindOf('slack:U1'));
        self::assertSame(ChatType::Group, EventParser::kindOf('slack:C1'));
        self::assertSame(ChatType::Group, EventParser::kindOf('G1'));
    }
}
