<?php

namespace Tailcove\Laravel\Console;

/** Waits between requests; bound in the container so tests do not wait. */
interface Sleeper
{
    public function sleep(int $seconds): void;
}
