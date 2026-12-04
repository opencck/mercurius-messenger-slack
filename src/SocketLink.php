<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

use Amp\Cancellation;

/** One open WebSocket of Socket Mode, as the socket loop needs it: frames in, text out. */
interface SocketLink
{
    /** The next text frame; null — the connection is closed. */
    public function receive(?Cancellation $cancellation = null): ?string;

    public function send(string $text): void;

    public function close(): void;
}
