<?php
namespace Tests\Support;

use OSC\Omeka\OmekaInstance;
use OSC\Omeka\OmekaInstanceFactory;

/** A factory whose bootstrap returns what $start makes for the path, instead of starting Omeka S; it counts. */
final class FakeOmekaInstanceFactory extends OmekaInstanceFactory
{
    public int $bootstraps = 0;

    /** @param \Closure(string $path): OmekaInstance $start */
    public function __construct(private readonly \Closure $start)
    {
    }

    protected function bootstrap(string $path): OmekaInstance
    {
        $this->bootstraps++;
        return ($this->start)($path);
    }
}
