# mercurius-messenger-slack

[English](README.md) | **Русский** | [中文](README.cn.md)

Адаптер Slack для [mercurius-messenger](https://github.com/opencck/mercurius-messenger): `Messenger` для Slack через Socket Mode и Web API — личные сообщения и каналы, треды, кнопки Block Kit, файлы, слэш-команда.

Часть проекта [Меркуриус (Меркурий, Mercurius)](https://github.com/opencck/mercurius) — автономного персонального агента. Компонент не зависит от приложения Меркуриуса и работает сам по себе.

**Состояние:** ранняя разработка.

**Стек:** PHP 8.2+, AMPHP v3, `amphp/http-client` 5, `amphp/websocket-client` 2. Официального SDK Slack на PHP нет: протокол реализован здесь.

## Установка

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer config repositories.mercurius-messenger-slack vcs https://github.com/opencck/mercurius-messenger-slack
composer require opencck/mercurius-messenger-slack:dev-master
```

## Приложение Slack

Создайте приложение из [manifest.yaml](manifest.yaml) (api.slack.com/apps → Create New App → From a manifest), установите его в пространство и возьмите два токена: токен бота (`xoxb-…`) и токен приложения с `connections:write` (`xapp-…`).

## Использование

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
$slack->identify(); // кто бот: его собственные сообщения входящими не считаются

$stop = new DeferredCancellation();
$slack->run(
    static function (IncomingMessage $m) use ($slack): void {
        $slack->messenger->send(new OutgoingMessage($m->chatId, 'Вы написали: ' . $m->text, threadId: $m->threadId));
    },
    static function (IncomingCallback $c) use ($slack): void {
        $slack->messenger->answerCallback($c->callbackId, 'Нажато: ' . $c->data);
    },
    $stop->getCancellation(),
);
```

Все id мессенджера — с префиксом `slack:`: чаты (`slack:C…`, `slack:D…`; `slack:U…` пишет человеку в личку), файлы и нажатия, — по нему `RoutingMessenger` раскладывает несколько мессенджеров.

## Что умеет

- **Socket Mode:** каждый конверт подтверждается до обработки; повтор конверта отбрасывается; на `disconnect` или закрытый сокет открывается новое соединение, пауза растёт, пока соединение не удаётся.
- **Сообщения:** `message.im`, `message.channels`/`groups`/`mpim`, `app_mention` (одно событие с сообщением того же `ts`), правки, файлы; свои сообщения бота отбрасываются, чужие боты помечаются; чужое пространство игнорируется.
- **Отправка:** Markdown агента — блоком `markdown` (до 12 000 знаков) с запасным mrkdwn; обычный текст — частями по 4000; одно сообщение в секунду на чат; 429 ждёт `Retry-After`.
- **Кнопки:** блок `actions` Block Kit, нажатие приходит `IncomingCallback`; ответ с текстом — эфемерное сообщение нажавшему.
- **Шаги хода:** нативный поток с задачей на каждый шаг: инструмент и его цель, итог — в подробностях задачи.
- **Файлы:** отправка в три шага (`files.getUploadURLExternal`, загрузка, `files.completeUploadExternal`); скачивание `url_private` с токеном бота — только с адресов Slack.
- **HTTP вместо Socket Mode:** `SlackWebhook` проверяет подпись (`X-Slack-Signature`, пять минут), отвечает на `url_verification`, отвечает сразу и передаёт запрос тем же конвертом.
- **Слэш-команда:** `/mercurius set X` приходит сообщением `/set X`.

## Проверки

```bash
composer check   # PHPUnit, PHPStan (max), Psalm (уровень 1)
```

## Лицензия

MIT — см. [LICENSE](LICENSE).
