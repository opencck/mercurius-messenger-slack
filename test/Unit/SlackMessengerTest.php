<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack\Test\Unit;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SessionStatus;
use Mercurius\Messenger\StepState;
use Mercurius\Messenger\Slack\SlackApi;
use Mercurius\Messenger\Slack\SlackMessenger;
use Mercurius\Messenger\Slack\Test\Support\FakeSlackServer;
use Mercurius\Messenger\Testing\MessengerContract;

final class SlackMessengerTest extends MessengerContract
{
    private FakeSlackServer $server;
    private SlackMessenger $slack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new FakeSlackServer();
        $this->slack = new SlackMessenger(new SlackApi($this->server->client(), FakeSlackServer::BOT_TOKEN), sendInterval: 0.0, answerWait: 0.05);
    }

    protected function messenger(): Messenger
    {
        return $this->slack;
    }

    protected function chatId(): string
    {
        return 'slack:C1';
    }

    public function testMarkdownGoesAsMrkdwnIntoTheThread(): void
    {
        $result = $this->slack->send(new OutgoingMessage('slack:C1', '**итог** в [доке](https://x.io)', parseMode: ParseMode::Markdown, threadId: '5.0'));

        self::assertTrue($result->success);
        $sent = $this->server->params('chat.postMessage')[0];
        self::assertSame('C1', $sent['channel']);
        self::assertSame('*итог* в <https://x.io|доке>', $sent['text']);
        self::assertSame('5.0', $sent['thread_ts']);
        self::assertSame('Bearer ' . FakeSlackServer::BOT_TOKEN, $this->server->calls[0]['auth']);
    }

    public function testTheAgentsMarkdownIsAMarkdownBlock(): void
    {
        $this->slack->send(new OutgoingMessage('slack:C1', "| a | b |\n|---|---|\n| 1 | 2 |", parseMode: ParseMode::Markdown, buttons: [[new Button('Ок', 'x')]]));

        $blocks = \json_encode($this->server->params('chat.postMessage')[0]['blocks'] ?? null, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringStartsWith('[{"type":"markdown","text":"| a | b |\n|---|---|\n| 1 | 2 |"},{"type":"actions"', $blocks);
    }

    public function testARefusedMarkdownBlockIsSentAsMrkdwn(): void
    {
        $this->server->refuse('chat.postMessage', 'invalid_blocks');

        $result = $this->slack->send(new OutgoingMessage('slack:C1', '**да**', parseMode: ParseMode::Markdown));

        self::assertTrue($result->success);
        $second = $this->server->params('chat.postMessage')[1];
        self::assertSame('*да*', $second['text']);
        self::assertArrayNotHasKey('blocks', $second);
    }

    public function testButtonsAreActionsUnderTheText(): void
    {
        $this->slack->send(new OutgoingMessage('slack:D1', 'Разрешить?', buttons: [[new Button('Да', 'ap:1:y'), new Button('Нет', 'ap:1:n')]]));

        $blocks = \json_encode($this->server->params('chat.postMessage')[0]['blocks'] ?? null, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertSame(
            '[{"type":"section","text":{"type":"mrkdwn","text":"Разрешить?"}},{"type":"actions","elements":['
            . '{"type":"button","action_id":"b0_0","text":{"type":"plain_text","text":"Да","emoji":true},"value":"ap:1:y"},'
            . '{"type":"button","action_id":"b0_1","text":{"type":"plain_text","text":"Нет","emoji":true},"value":"ap:1:n"}]}]',
            $blocks,
        );
    }

    public function testAPersonIsWrittenToInTheirPrivateChatAndItIsEditedThere(): void
    {
        $sent = $this->slack->send(new OutgoingMessage('slack:U7', 'привет'));
        self::assertNotNull($sent->messageId);

        $this->slack->edit('slack:U7', $sent->messageId, 'пока');

        self::assertSame('D7', $this->server->params('chat.postMessage')[0]['channel']);
        self::assertSame('D7', $this->server->params('chat.update')[0]['channel'], 'an edit needs the private chat Slack opened');
        self::assertSame([['users' => 'U7']], $this->server->params('conversations.open'), 'the private chat is opened once');
    }

    public function testAFileAndAnAnswerToAPressGoToThePrivateChatOfThePerson(): void
    {
        $this->slack->sendFile('slack:U7', 'a.txt', 'abc');
        $this->slack->remember(new IncomingCallback('slack', 'slack:8.6', 'slack:U7', 'U7', null, '7.0', 'x', 'u2'));
        $this->slack->answerCallback('slack:8.6', 'Готово');
        \Amp\delay(0.1);

        self::assertSame('D7', $this->server->params('files.completeUploadExternal')[0]['channel_id']);
        self::assertSame('D7', $this->server->params('chat.postEphemeral')[0]['channel']);
    }

    public function testAChatThatCannotBeOpenedIsTriedAsItIs(): void
    {
        $this->server->refuse('conversations.open', 'missing_scope');

        $this->slack->send(new OutgoingMessage('slack:U8', 'привет'));

        self::assertSame('U8', $this->server->params('chat.postMessage')[0]['channel']);
    }

    public function testASessionShowsItsStatusOnlyInAThread(): void
    {
        self::assertFalse($this->slack->setStatus('slack:U7', null, SessionStatus::Working), 'a session is a thread');

        self::assertTrue($this->slack->setStatus('slack:U7', '4.0', SessionStatus::Working));
        self::assertTrue($this->slack->setStatus('slack:U7', '4.0', SessionStatus::Waiting), 'the turn goes on while a card waits');
        self::assertTrue($this->slack->setStatus('slack:U7', '4.0', SessionStatus::Idle));

        self::assertSame([['channel_id' => 'D7', 'thread_ts' => '4.0', 'status' => 'processing'], ['channel_id' => 'D7', 'thread_ts' => '4.0', 'status' => 'processing'], ['channel_id' => 'D7', 'thread_ts' => '4.0', 'status' => 'active']], $this->server->params('agents.sessions.setStatus'));
    }

    public function testAStreamOpensWithItsFirstStepAndEndsWithTheAnswerAndFeedback(): void
    {
        $stream = $this->slack->startStream('slack:U7', '4.0', '');
        self::assertNotNull($stream);
        self::assertSame([], $this->server->params('chat.startStream'), 'Slack does not open an empty stream');

        self::assertTrue($this->slack->streamStep('slack:U7', $stream, 'c1', 'Ищу в памяти', StepState::Running));
        self::assertTrue($this->slack->streamStep('slack:U7', $stream, 'c1', 'Ищу в памяти', StepState::Done));
        self::assertTrue($this->slack->stopStream('slack:U7', $stream, 'Готово **да**', 'fb:7'));

        $start = $this->server->params('chat.startStream')[0];
        self::assertSame(['D7', '4.0', [['type' => 'task_update', 'id' => 'c1', 'title' => 'Ищу в памяти', 'status' => 'in_progress']]], [$start['channel'], $start['thread_ts'], $start['chunks']]);
        self::assertSame([['type' => 'task_update', 'id' => 'c1', 'title' => 'Ищу в памяти', 'status' => 'complete']], $this->server->params('chat.appendStream')[0]['chunks']);
        $stop = $this->server->params('chat.stopStream')[0];
        self::assertSame([['type' => 'markdown_text', 'text' => 'Готово **да**']], $stop['chunks']);
        self::assertStringContainsString('"type":"feedback_buttons"', (string) \json_encode($stop['blocks'] ?? null));
        self::assertStringContainsString('"value":"fb:7:up"', (string) \json_encode($stop['blocks'] ?? null));
        self::assertStringContainsString('"value":"fb:7:down"', (string) \json_encode($stop['blocks'] ?? null));
    }

    public function testAStepNamesItsToolAndTellsHowItEnded(): void
    {
        $stream = $this->slack->startStream('slack:U7', '4.0', '');
        self::assertNotNull($stream);
        $info = new \Mercurius\Messenger\StepInfo('write_file', 'edit', 'src/a.ts', '+2 −1', 'No room');

        self::assertTrue($this->slack->streamStepInfo('slack:U7', $stream, 'c1', 'Running…', StepState::Running, new \Mercurius\Messenger\StepInfo('write_file', 'edit', 'src/a.ts')));
        self::assertTrue($this->slack->streamStepInfo('slack:U7', $stream, 'c1', 'Running…', StepState::Done, $info));
        self::assertTrue($this->slack->streamStepInfo('slack:U7', $stream, 'c2', 'Running…', StepState::Failed, $info));
        self::assertTrue($this->slack->streamStepInfo('slack:U7', $stream, 'c3', 'Running…', StepState::Done, $info->forEveryone()));
        $this->slack->stopStream('slack:U7', $stream, 'Готово');

        $title = ['type' => 'task_update', 'id' => 'c1', 'title' => 'write_file(src/a.ts)'];
        self::assertSame([$title + ['status' => 'in_progress']], $this->server->params('chat.startStream')[0]['chunks']);
        $more = \array_map(static fn (array $p): mixed => $p['chunks'], $this->server->params('chat.appendStream'));
        self::assertSame([$title + ['status' => 'complete', 'details' => '+2 −1']], $more[0]);
        self::assertSame([['type' => 'task_update', 'id' => 'c2', 'title' => 'write_file(src/a.ts)', 'status' => 'error', 'details' => '+2 −1 · No room']], $more[1]);
        self::assertSame([['type' => 'task_update', 'id' => 'c3', 'title' => 'write_file', 'status' => 'complete', 'details' => '+2 −1']], $more[2], 'a channel others read');
    }

    public function testAStreamInAChannelIsForThePersonWhoAsked(): void
    {
        $this->slack->heard('slack:C1', '4.0', 'U1', 'T1');
        $stream = $this->slack->startStream('slack:C1', '4.0', 'Начало');

        self::assertNotNull($stream);
        $start = $this->server->params('chat.startStream')[0];
        self::assertSame(['U1', 'T1', [['type' => 'markdown_text', 'text' => 'Начало']]], [$start['recipient_user_id'], $start['recipient_team_id'], $start['chunks']]);
        self::assertNull($this->slack->startStream('slack:C2', '5.0', 'Начало'), 'nobody known to stream to in a channel');
        self::assertNull($this->slack->startStream('slack:U7', null, 'Начало'), 'a stream is a thread');
    }

    public function testAnAnswerLongerThanAStreamIsLeftToTheCaller(): void
    {
        $stream = $this->slack->startStream('slack:U7', '4.0', 'Начало');
        self::assertNotNull($stream);

        self::assertFalse($this->slack->stopStream('slack:U7', $stream, \str_repeat('a', 12001)), 'the caller sends the answer as messages');
        $stops = $this->server->params('chat.stopStream');
        self::assertCount(1, $stops, 'the stream is closed anyway');
        self::assertArrayNotHasKey('chunks', $stops[0]);
    }

    public function testARefusedStatusIsNotAskedAgain(): void
    {
        $this->server->refuse('agents.sessions.setStatus', 'feature_disabled');

        self::assertFalse($this->slack->setStatus('slack:U7', '4.0', SessionStatus::Working));
        self::assertFalse($this->slack->setStatus('slack:U7', '4.0', SessionStatus::Idle));
        self::assertCount(1, $this->server->params('agents.sessions.setStatus'));
    }

    public function testTheChannelKnowsTheThreadsItAnsweredIn(): void
    {
        self::assertFalse($this->slack->spokeIn('C1', '4.0'));

        $this->slack->send(new OutgoingMessage('slack:C1', 'ответ', threadId: '4.0'));

        self::assertTrue($this->slack->spokeIn('C1', '4.0'));
        self::assertFalse($this->slack->spokeIn('C1', '4.1'));
    }

    public function testAnEditWithoutButtonsTakesThemAway(): void
    {
        $this->slack->edit('slack:C1', '1.0', 'решено');

        self::assertSame([], $this->server->params('chat.update')[0]['blocks']);
    }

    public function testARefusalIsAFailedResult(): void
    {
        $this->server->refuse('chat.postMessage', 'not_in_channel');

        $result = $this->slack->send(new OutgoingMessage('slack:C9', 'x'));

        self::assertFalse($result->success);
        self::assertSame(SendErrorKind::Forbidden, $result->errorKind);
        self::assertStringNotContainsString(FakeSlackServer::BOT_TOKEN, (string) $result->error);
    }

    public function testRateLimitIsWaitedOut(): void
    {
        $this->server->respond('chat.postMessage', 429, '', ['retry-after' => '1']);

        $result = $this->slack->send(new OutgoingMessage('slack:C1', 'x'));

        self::assertTrue($result->success);
        self::assertCount(2, $this->server->params('chat.postMessage'));
    }

    public function testAFileGoesInThreeSteps(): void
    {
        $result = $this->slack->sendFile('slack:C1', 'report.md', 'abc', 'вот', '5.0');

        self::assertTrue($result->success);
        self::assertSame(['filename' => 'report.md', 'length' => '3'], $this->server->params('files.getUploadURLExternal')[0]);
        self::assertSame('abc', $this->server->params('abc')[0]['raw']);
        $complete = $this->server->params('files.completeUploadExternal')[0];
        self::assertSame(['C1', '5.0', 'вот'], [$complete['channel_id'], $complete['thread_ts'], $complete['initial_comment']]);
    }

    public function testACaptionTakesTheMarkupOfItsMode(): void
    {
        $this->slack->sendFile('slack:C1', 'a.md', 'abc', '**вот** <!channel>', null, ParseMode::Markdown);
        $this->slack->sendMedia('slack:C1', \Mercurius\Messenger\MediaKind::Photo, 'a.png', 'abc', '**вот** <!channel>');

        $done = $this->server->params('files.completeUploadExternal');
        self::assertSame('*вот* &lt;!channel&gt;', $done[0]['initial_comment']);
        self::assertSame('**вот** &lt;!channel&gt;', $done[1]['initial_comment'], 'a plain caption stays as written');
    }

    public function testACaptionOverTheLimitIsRefusedBeforeTheUpload(): void
    {
        $result = $this->slack->sendFile('slack:C1', 'a.md', 'abc', \str_repeat('я', 50_000), null, ParseMode::Markdown);

        self::assertSame(SendErrorKind::TooLong, $result->errorKind);
        self::assertSame([], $this->server->calls);
    }

    public function testDownloadAsksOnlySlack(): void
    {
        self::assertSame('FILE-BYTES', $this->slack->download('slack:https://files.slack.com/files-pri/T1-F1/a.png', 100));
        self::assertNull($this->slack->download('slack:https://evil.example/files-pri/a.png', 100), 'the token goes to Slack only');
        self::assertNull($this->slack->download('telegram-file', 100));
    }

    public function testAnAnswerToAPressIsNotRepeatedWhenThePressedMessageChanges(): void
    {
        // Telegram shows the answer for a moment; Slack keeps it as a message: when the card itself says it, once is enough
        $this->slack->remember(new IncomingCallback('slack', 'slack:8.7', 'slack:C1', 'U1', null, '7.0', 'x', 'u3'));
        $this->slack->remember(new IncomingCallback('slack', 'slack:8.8', 'slack:C1', 'U1', null, '7.1', 'x', 'u4'));

        $this->slack->answerCallback('slack:8.7', 'Переключено');
        $this->slack->edit('slack:C1', '7.0', 'Переключено');
        $this->slack->answerCallback('slack:8.8', 'Это не ваше');
        \Amp\delay(0.15);

        self::assertSame([['channel' => 'C1', 'user' => 'U1', 'text' => 'Это не ваше']], $this->server->params('chat.postEphemeral'));
    }

    public function testAnAnswerToAPressInAThreadStaysInTheThread(): void
    {
        $this->slack->remember(new IncomingCallback('slack', 'slack:8.9', 'slack:U7', 'U7', null, '7.2', 'fb:1:up', 'u5'), '4.0');

        $this->slack->answerCallback('slack:8.9', 'Спасибо', true);

        self::assertSame('4.0', $this->server->params('chat.postEphemeral')[0]['thread_ts'] ?? null);
    }

    public function testAnAnswerToAPressIsSeenByThePresserOnly(): void
    {
        $this->slack->remember(new IncomingCallback('slack', 'slack:8.5', 'slack:C1', 'U1', null, '7.0', 'x', 'u'));

        $this->slack->answerCallback('slack:8.5', 'Только владелец', true);
        $this->slack->answerCallback('slack:unknown', 'кому?');

        self::assertSame([['channel' => 'C1', 'user' => 'U1', 'text' => 'Только владелец']], $this->server->params('chat.postEphemeral'));
    }

    public function testKindOfAChat(): void
    {
        self::assertSame(ChatType::Private, $this->slack->kindOf('slack:D1'));
        self::assertSame(ChatType::Group, $this->slack->kindOf('slack:C1'));
        self::assertNull($this->slack->kindOf('-100'));
    }
}
