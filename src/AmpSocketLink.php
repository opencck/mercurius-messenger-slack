<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

use Amp\Cancellation;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\WebsocketClosedException;

use function Amp\Websocket\Client\connect;

/** Socket Mode over amphp/websocket-client. */
final class AmpSocketLink implements SocketLink
{
    /** the largest frame read, bytes: an envelope is a few kilobytes */
    private const FRAME_MAX = 4_000_000;

    private function __construct(private readonly WebsocketConnection $connection)
    {
    }

    public static function open(string $url, ?Cancellation $cancellation = null): self
    {
        return new self(connect($url, $cancellation));
    }

    public function receive(?Cancellation $cancellation = null): ?string
    {
        try {
            $message = $this->connection->receive($cancellation);
            return $message?->buffer($cancellation, self::FRAME_MAX);
        } catch (WebsocketClosedException) {
            return null;
        }
    }

    public function send(string $text): void
    {
        $this->connection->sendText($text);
    }

    public function close(): void
    {
        if (!$this->connection->isClosed()) {
            $this->connection->close();
        }
    }
}
