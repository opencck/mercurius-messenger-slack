<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack\Test\Unit;

use Mercurius\Messenger\Slack\SlackText;
use PHPUnit\Framework\TestCase;

final class SlackTextTest extends TestCase
{
    public function testEmphasisLinksAndHeaders(): void
    {
        self::assertSame("*Итог*\n*жирно* и _курсив_ и ~нет~", SlackText::toMrkdwn("## Итог\n**жирно** и *курсив* и ~~нет~~"));
        self::assertSame('см. <https://example.com/a?b=1&c=2|сайт>', SlackText::toMrkdwn('см. [сайт](https://example.com/a?b=1&c=2)'));
    }

    public function testCodeStaysAndTextIsEscaped(): void
    {
        self::assertSame("a &lt; b &amp; `x < y`\n```\n**не жирно** <tag>\n```", SlackText::toMrkdwn("a < b & `x < y`\n```php\n**не жирно** <tag>\n```"));
    }

    public function testABroadcastMentionDoesNotPing(): void
    {
        self::assertStringNotContainsString('<!channel>', SlackText::toMrkdwn('всем <!channel> и <!here|here>'));
        self::assertSame('привет <@U123>', SlackText::toMrkdwn('привет <@U123>'));
    }

    public function testBoldAfterAPunctuationGetsAZeroWidthSpace(): void
    {
        self::assertSame("*внимание!\u{200B}*", SlackText::toMrkdwn('**внимание!**'));
    }

    public function testATableBecomesMonospace(): void
    {
        self::assertSame("```\n| a   | бб |\n| --- | -- |\n| ccc | д  |\n```", SlackText::toMrkdwn("| a | бб |\n|---|---|\n| ccc | д |"));
    }

    public function testIncomingTextIsAsTyped(): void
    {
        self::assertSame('a < b & c https://x.io и сайт (https://y.io) a@b.c', SlackText::fromSlack('a &lt; b &amp; c <https://x.io|https://x.io> и <https://y.io|сайт> <mailto:a@b.c|a@b.c>'));
        self::assertSame('<@U1> привет', SlackText::fromSlack('<@U1> привет'));
    }
}
