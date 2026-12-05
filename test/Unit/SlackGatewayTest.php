<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack\Test\Unit;

use Amp\DeferredCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Slack\SlackApi;
use Mercurius\Messenger\Slack\SlackGateway;
use Mercurius\Messenger\Slack\SocketLink;
use Mercurius\Messenger\Slack\Test\Support\FakeLink;
use Mercurius\Messenger\Slack\Test\Support\FakeSlackServer;

use function Amp\delay;

final class SlackGatewayTest extends AsyncTestCase
{
    public function testAChannelIsNamedOnceAnHour(): void
    {
        $server = new FakeSlackServer();
        $gateway = new SlackGateway(new SlackApi($server->client(), FakeSlackServer::BOT_TOKEN), 'xapp-test');

        self::assertSame('mercurius-test', $gateway->titleOf('C1'));
        $gateway->titleOf('C1');
        self::assertCount(1, $server->params('conversations.info'));

        $server->refuse('conversations.info', 'missing_scope');
        self::assertNull($gateway->titleOf('C2'), 'an unknown name is no name');
    }

    public function testEnvelopesAreAcknowledgedOnceHandledAndTheSocketReopens(): void
    {
        $server = new FakeSlackServer();
        $gateway = new SlackGateway(new SlackApi($server->client(), FakeSlackServer::BOT_TOKEN), 'xapp-test');
        self::assertTrue($gateway->identify());
        $stop = new DeferredCancellation();
        $message = \json_encode(['type' => 'events_api', 'envelope_id' => 'e1', 'payload' => ['event' => ['type' => 'message', 'channel_type' => 'im', 'channel' => 'D1', 'user' => 'U1', 'text' => 'привет', 'ts' => '1.2']]], \JSON_THROW_ON_ERROR);
        $own = \json_encode(['type' => 'events_api', 'envelope_id' => 'e2', 'payload' => ['event' => ['type' => 'message', 'channel' => 'D1', 'user' => 'UBOT', 'text' => 'я', 'ts' => '1.3']]], \JSON_THROW_ON_ERROR);
        $press = \json_encode(['type' => 'interactive', 'envelope_id' => 'e3', 'payload' => ['type' => 'block_actions', 'user' => ['id' => 'U1'], 'channel' => ['id' => 'D1'], 'container' => ['message_ts' => '1.5'], 'actions' => [['value' => 'ap:1:y', 'action_ts' => '9.1']]]], \JSON_THROW_ON_ERROR);
        $links = [
            new FakeLink(['{"type":"hello"}', $message, $message, $own, $press, '{"type":"disconnect","reason":"refresh_requested"}']),
            new FakeLink(['{"type":"hello"}'], static fn() => $stop->cancel()),
        ];
        $opened = 0;
        $messages = [];
        $presses = [];

        $gateway->run(
            static function (IncomingMessage $m) use (&$messages): void {
                $messages[] = $m;
            },
            static function (IncomingCallback $c) use (&$presses): void {
                $presses[] = $c;
            },
            $stop->getCancellation(),
            static function (string $url) use (&$links, &$opened): SocketLink {
                $opened++;
                $link = \array_shift($links);
                self::assertNotNull($link);
                return $link;
            },
        );
        delay(0.01);

        self::assertSame(2, $opened, 'a disconnect opens a new socket');
        self::assertCount(2, $server->params('apps.connections.open'));
        self::assertSame('Bearer xapp-test', \array_values(\array_filter($server->calls, static fn(array $c): bool => $c['method'] === 'apps.connections.open'))[0]['auth']);
        self::assertCount(1, $messages, 'a repeated envelope and the bot itself are not messages');
        self::assertSame('anna', $messages[0]->displayName, 'the display name of the profile first');
        self::assertCount(1, $presses);
    }
}
