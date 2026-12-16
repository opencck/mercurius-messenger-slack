# mercurius-messenger-slack

[English](README.md) | [Русский](README.ru.md) | **中文**

[mercurius-messenger](https://github.com/opencck/mercurius-messenger) 的 Slack 适配器：通过 Socket Mode 和 Web API 实现的 Slack `Messenger`——私聊与频道、话题串（thread）、Block Kit 按钮、文件、斜杠命令。

属于 [Mercurius](https://github.com/opencck/mercurius)——一个自主的个人智能体。本包不依赖 Mercurius 应用，可以单独使用。

**状态：** 早期开发。

**技术栈：** PHP 8.2+、AMPHP v3、`amphp/http-client` 5、`amphp/websocket-client` 2。Slack 没有官方 PHP SDK：协议在本包中实现。

## 安装

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer config repositories.mercurius-messenger-slack vcs https://github.com/opencck/mercurius-messenger-slack
composer require opencck/mercurius-messenger-slack:dev-master
```

## Slack 应用

用 [manifest.yaml](manifest.yaml) 创建应用（api.slack.com/apps → Create New App → From a manifest），安装到工作区，并取得两个令牌：机器人令牌（`xoxb-…`）和带 `connections:write` 的应用级令牌（`xapp-…`）。

## 用法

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
$slack->identify(); // 机器人是谁：它自己的消息不算作收到的消息

$stop = new DeferredCancellation();
$slack->run(
    static function (IncomingMessage $m) use ($slack): void {
        $slack->messenger->send(new OutgoingMessage($m->chatId, '你说：' . $m->text, threadId: $m->threadId));
    },
    static function (IncomingCallback $c) use ($slack): void {
        $slack->messenger->answerCallback($c->callbackId, '已按下：' . $c->data);
    },
    $stop->getCancellation(),
);
```

消息平台的所有 id 都带前缀 `slack:`：聊天（`slack:C…`、`slack:D…`；`slack:U…` 会写到此人的私聊）、文件和按钮点击——`RoutingMessenger` 据此在多个消息平台之间分发。

## 功能

- **Socket Mode：** 每个信封在处理前先确认；重复的信封被丢弃；收到 `disconnect` 或套接字关闭时重新连接，连接失败期间等待时间逐渐增加。
- **消息：** `message.im`、`message.channels`/`groups`/`mpim`、`app_mention`（与同一 `ts` 的消息合并为一次更新）、编辑、文件；机器人自己的消息被丢弃，其他机器人会被标记；其他工作区的事件被忽略。
- **发送：** 智能体的 Markdown 作为 `markdown` 块发送（最多 12 000 字符），并附带 mrkdwn 备用文本；纯文本按 4000 字符分段；每个聊天每秒一条消息；429 时按 `Retry-After` 等待。
- **按钮：** Block Kit 的 `actions` 块，点击以 `IncomingCallback` 送达；带文字的回应是只给点击者看的临时消息。
- **运行步骤：** 原生流，每个步骤一个任务：工具及其目标，结果写在任务详情中。
- **文件：** 分三步上传（`files.getUploadURLExternal`、上传、`files.completeUploadExternal`）；用机器人令牌下载 `url_private`，只访问 Slack 的地址。
- **用 HTTP 代替 Socket Mode：** `SlackWebhook` 校验签名（`X-Slack-Signature`，五分钟内有效），回应 `url_verification`，立即应答，并以同样的信封转交请求。
- **斜杠命令：** `/mercurius set X` 以消息 `/set X` 送达。

## 检查

```bash
composer check   # PHPUnit、PHPStan（max）、Psalm（1 级）
```

## 许可证

MIT——见 [LICENSE](LICENSE)。
