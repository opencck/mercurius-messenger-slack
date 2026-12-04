<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

/**
 * A Slack method refused or could not be reached. `error` is Slack's code (`channel_not_found`, `not_in_channel`,
 * `ratelimited` …) or ours (`network`, `bad_answer`); the message never carries a token.
 */
final class SlackException extends \RuntimeException
{
    public function __construct(
        public readonly string $method,
        public readonly string $error,
        string $detail = '',
    ) {
        parent::__construct($method . ': ' . $error . ($detail === '' ? '' : ' (' . \mb_substr($detail, 0, 200) . ')'));
    }
}
