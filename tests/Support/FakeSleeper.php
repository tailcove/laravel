<?php

namespace Tailcove\Laravel\Tests\Support;

use Tailcove\Laravel\Console\Sleeper;

/** Waits only as long as a test allows (nothing by default) and counts the waits. */
final class FakeSleeper implements Sleeper
{
    public int $sleeps = 0;

    public function __construct(private readonly int $microseconds = 0) {}

    public function sleep(int $seconds): void
    {
        $this->sleeps++;

        if ($this->microseconds > 0) {
            usleep($this->microseconds);
        }
    }
}
