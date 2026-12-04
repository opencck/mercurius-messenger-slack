<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack\Test\Support;

use Amp\Cancellation;
use Mercurius\Messenger\Slack\SocketLink;

/** A socket of Socket Mode in memory: frames given in advance, what was sent kept. */
final class FakeLink implements SocketLink
{
    /** @var list<string> */
    public array $sent = [];

    /**
     * @param list<string> $frames
     * @param (\Closure(): void)|null $then what happens when the frames are over
     */
    public function __construct(private array $frames, private readonly ?\Closure $then = null)
    {
    }

    public function receive(?Cancellation $cancellation = null): ?string
    {
        $frame = \array_shift($this->frames);
        if ($frame === null && $this->then !== null) {
            ($this->then)();
        }
        return $frame;
    }

    public function send(string $text): void
    {
        $this->sent[] = $text;
    }

    public function close(): void
    {
    }
}
