# mercurius-messenger-slack

**English** | [Русский](README.ru.md) | [中文](README.cn.md)

The Slack adapter for [mercurius-messenger](https://github.com/opencck/mercurius-messenger): a `Messenger` for Slack over Socket Mode and the Web API — private chats and channels, threads, Block Kit buttons, files, a slash command.

Part of [Mercurius](https://github.com/opencck/mercurius) — an autonomous personal agent. The package does not depend on the Mercurius application and can be used on its own.

**Status:** early development.

**Stack:** PHP 8.2+, AMPHP v3, `amphp/http-client` 5, `amphp/websocket-client` 2. There is no official Slack SDK for PHP: the protocol is implemented here.

## Installation

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer config repositories.mercurius-messenger-slack vcs https://github.com/opencck/mercurius-messenger-slack
composer require opencck/mercurius-messenger-slack:dev-master
```

## Slack app

Create the app from [manifest.yaml](manifest.yaml) (api.slack.com/apps → Create New App → From a manifest), install it to the workspace and take two tokens: the bot token (`xoxb-…`) and an app-level token with `connections:write` (`xapp-…`).

## Usage

```php
use Amp\DeferredCancellation;
use Amp\Http\Client\HttpClientBuilder;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\Slack\SlackApi;
use Mercurius\Messenger\Slack\SlackGateway;

$api = new SlackApi(HttpClientBuilder::buildDefault(), getenv('SLACK_BOT_TOKEN'));
$slack = new SlackGateway($api, getenv('SLACK_APP_TOKEN'));
$slack->identify(); // who the bot is: its own messages are not incoming

$stop = new DeferredCancellation();
$slack->run(
    static function (IncomingMessage $m) use ($slack): void {
        $slack->messenger->send(new OutgoingMessage($m->chatId, 'You said: ' . $m->text, threadId: $m->threadId));
    },
    static function (IncomingCallback $c) use ($slack): void {
        $slack->messenger->answerCallback($c->callbackId, 'Pressed: ' . $c->data);
    },
    $stop->getCancellation(),
);
```

Ids of the messenger carry the prefix `slack:` — chats (`slack:C…`, `slack:D…`; `slack:U…` writes to a person's private chat), files and presses — so a `RoutingMessenger` can route several messengers by it.

## What it does

- **Socket Mode:** every envelope is acknowledged before it is handled; a repeated envelope is dropped; on `disconnect` or a closed socket a new connection is opened, with a growing pause while it fails.
- **Messages:** `message.im`, `message.channels`/`groups`/`mpim`, `app_mention` (one update with the message of the same `ts`), edits, files; the bot's own messages are dropped, other bots are marked; another workspace is ignored.
- **Sending:** the agent's Markdown as a `markdown` block (up to 12 000 characters) with a mrkdwn fallback; plain text in parts of 4000; one message a second per chat; 429 waits for `Retry-After`.
- **Buttons:** Block Kit `actions`, a press comes as `IncomingCallback`; an answer with text is an ephemeral message to the presser.
- **Steps of a run:** a native stream with a task for each step: the tool and what it works on, how it ended in the details.
- **Files:** upload in three steps (`files.getUploadURLExternal`, upload, `files.completeUploadExternal`); download of `url_private` with the bot token, only from Slack's hosts.
- **HTTP instead of Socket Mode:** `SlackWebhook` checks the signature (`X-Slack-Signature`, five minutes), answers `url_verification`, answers at once and hands the request on as the same envelope.
- **Slash command:** `/mercurius set X` arrives as the message `/set X`.

## Checks

```bash
composer check   # PHPUnit, PHPStan (max), Psalm (level 1)
```

## License

MIT — see [LICENSE](LICENSE).
