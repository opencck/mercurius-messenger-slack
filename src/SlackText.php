<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

/**
 * The agent writes ordinary Markdown; Slack's `mrkdwn` is its own dialect. Code, links, mentions and quotes are put
 * aside first, the text is escaped (`&`, `<`, `>` only), then emphasis is converted and what was put aside comes back.
 * A broadcast mention in the agent's text (`<!channel>`) never pings anyone. Tables become monospace blocks: mrkdwn
 * shows pipes as they are.
 *
 * ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221f:L3100-L3170 (format_message) — the order of
 *      the passes, the zero-width space before a closing `*`; L177-L248 (_wrap_markdown_tables) — tables in a fence,
 *      columns padded by display width; L664-L665 — the entities Slack escapes
 * ref: docs/notes/slack-agents.md §5.4 (разметка)
 */
final class SlackText
{
    private const SPECIAL_MENTION = '/<!(?:everyone|channel|here)(?:\|[^>\n]*)?>/i';
    private const TABLE_SEPARATOR = '/^\s*\|?\s*:?-+:?\s*(?:\|\s*:?-+:?\s*)+\|?\s*$/u';

    /** Markdown → mrkdwn. */
    public static function toMrkdwn(string $markdown): string
    {
        if ($markdown === '') {
            return '';
        }
        $kept = [];
        $put = static function (string $value) use (&$kept): string {
            $key = "\x00SL" . \count($kept) . "\x00";
            $kept[$key] = $value;
            return $key;
        };
        $text = (string) \preg_replace_callback(self::SPECIAL_MENTION, static fn(array $m): string => '&lt;' . \substr(self::at($m, 0), 1), self::wrapTables($markdown));
        $passes = [
            // a fence: the language tag Slack would show is dropped
            ['/```(?:[^\n]*\n)?[\s\S]*?```/', static function (array $m) use ($put): string {
                return $put((string) \preg_replace('/\A```[^\s`]+[ \t]*(\r?\n)/', "```$1", self::at($m, 0)));
            }],
            ['/`[^`\n]+`/', static fn(array $m): string => $put(self::at($m, 0))],
            ['/(?<!!)\[([^\]]+)\]\(([^()\s]*(?:\([^()]*\)[^()\s]*)*)\)/u', static function (array $m) use ($put): string {
                $url = \trim(self::at($m, 2), " <>");
                return $put('<' . $url . '|' . \str_replace(['<', '>', '|'], ['&lt;', '&gt;', '¦'], self::at($m, 1)) . '>');
            }],
            ['/<(?:[@#!]|(?:https?|mailto|tel):)[^>\n]+>/', static fn(array $m): string => $put(self::at($m, 0))],
            ['/^(>+\s)/m', static fn(array $m): string => $put(self::at($m, 0))],
            null,
            ['/^#{1,6}\s+(.+)$/mu', static fn(array $m): string => $put('*' . (\preg_replace('/\*\*(.+?)\*\*/u', '$1', \trim(self::at($m, 1))) ?? '') . '*')],
            ['/\*\*\*(.+?)\*\*\*/u', static fn(array $m): string => $put('*_' . self::at($m, 1) . '_*')],
            ['/\*\*(.+?)\*\*/u', static function (array $m) use ($put): string {
                // Slack misses a closing * after a non-word character and cuts the message: a zero-width space helps
                $inner = self::at($m, 1);
                $last = \mb_substr($inner, -1);
                $zw = $inner !== '' && \preg_match('/[\p{L}\p{N}_]/u', $last) !== 1 ? "\u{200B}" : '';
                return $put('*' . $inner . $zw . '*');
            }],
            ['/(?<!\*)\*(\S(?:[^*\n]*?\S)?)\*(?!\*)/u', static fn(array $m): string => $put('_' . self::at($m, 1) . '_')],
            ['/~~(.+?)~~/u', static fn(array $m): string => $put('~' . self::at($m, 1) . '~')],
        ];
        foreach ($passes as $pass) {
            if ($pass === null) {
                $text = self::unescape($text);
                $text = \str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
                continue;
            }
            $text = (string) \preg_replace_callback($pass[0], $pass[1], $text);
        }
        foreach (\array_reverse($kept, true) as $key => $value) {
            $text = \str_replace($key, $value, $text);
        }
        return $text;
    }

    /**
     * Text of an incoming message as a person typed it: `<https://a|a>` → the link, `<mailto:x|x>` → x, escaped
     * entities back. Mentions (`<@U…>`) stay: a group reads who was addressed from them.
     */
    public static function fromSlack(string $text): string
    {
        $text = (string) \preg_replace_callback('/<((?:https?|mailto|tel):[^>|]+)(?:\|([^>]*))?>/', static function (array $m): string {
            $label = self::at($m, 2);
            $url = self::at($m, 1);
            if ($label === '' || $label === $url) {
                return \str_starts_with($url, 'mailto:') ? \substr($url, 7) : $url;
            }
            return \str_starts_with($url, 'mailto:') || \str_starts_with($url, 'tel:') ? $label : $label . ' (' . $url . ')';
        }, $text);
        return self::unescape($text);
    }

    /** @param array<array-key, mixed> $m a group of a match; '' — none */
    private static function at(array $m, int $group): string
    {
        /** @var mixed $value */
        $value = $m[$group] ?? '';
        return \is_string($value) ? $value : '';
    }

    private static function unescape(string $text): string
    {
        return (string) \preg_replace_callback('/&(amp|lt|gt);/', static fn(array $m): string => match (self::at($m, 1)) {
            'amp' => '&',
            'lt' => '<',
            default => '>',
        }, $text);
    }

    /** Pipe tables in a fence, columns padded to the width of their longest cell. */
    private static function wrapTables(string $text): string
    {
        if (!\str_contains($text, '|') || !\str_contains($text, '-')) {
            return $text;
        }
        $lines = \explode("\n", $text);
        $out = [];
        $fence = false;
        for ($i = 0, $n = \count($lines); $i < $n; $i++) {
            $line = $lines[$i];
            if (\str_starts_with(\ltrim($line), '```')) {
                $fence = !$fence;
            } elseif (!$fence && \str_contains($line, '|') && $i + 1 < $n && \preg_match(self::TABLE_SEPARATOR, $lines[$i + 1]) === 1) {
                $block = [$line, $lines[$i + 1]];
                $j = $i + 2;
                while ($j < $n && \trim($lines[$j]) !== '' && \str_contains($lines[$j], '|')) {
                    $block[] = $lines[$j++];
                }
                $out[] = '```';
                \array_push($out, ...self::align($block));
                $out[] = '```';
                $i = $j - 1;
                continue;
            }
            $out[] = $line;
        }
        return \implode("\n", $out);
    }

    /**
     * @param list<string> $rows
     * @return list<string>
     */
    private static function align(array $rows): array
    {
        $parsed = \array_map(static fn(string $row): array => \array_map('trim', \explode('|', \trim(\trim($row), '|'))), $rows);
        $columns = \max(1, ...\array_map('count', $parsed));
        $parsed = \array_map(static fn(array $row): array => \array_pad($row, $columns, ''), $parsed);
        $widths = [];
        for ($c = 0; $c < $columns; $c++) {
            $widths[$c] = 1;
            foreach ($parsed as $index => $row) {
                if ($index !== 1) {
                    $widths[$c] = \max($widths[$c], \mb_strwidth($row[$c]));
                }
            }
        }
        $out = [];
        foreach ($parsed as $index => $row) {
            $cells = [];
            for ($c = 0; $c < $columns; $c++) {
                $cells[] = $index === 1 ? \str_repeat('-', $widths[$c]) : $row[$c] . \str_repeat(' ', \max(0, $widths[$c] - \mb_strwidth($row[$c])));
            }
            $out[] = '| ' . \implode(' | ', $cells) . ' |';
        }
        return $out;
    }
}
