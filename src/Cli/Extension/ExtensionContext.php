<?php

namespace OSC\Cli\Extension;

use OSC\Extension\Context;
use OSC\Extension\Omeka;
use OSC\Extension\Output;
use OSC\Extension\Reporter;
use OSC\Omeka\OmekaContext;

/** What an extension command's execute() gets besides its input. Omeka S starts only when asked for. */
final class ExtensionContext implements Context
{
    /**
     * @param OmekaContext $omekaContext The run's Omeka S, asked for its ready instance (installed, migrated, elevated) on each omeka() call
     * @param bool $isOffline Whether the run is in offline mode
     */
    public function __construct(
        private readonly Reporter $reporter,
        private readonly Output $output,
        private readonly OmekaContext $omekaContext,
        private readonly bool $isOffline,
    ) {
    }

    public function reporter(): Reporter
    {
        return $this->reporter;
    }

    public function output(): Output
    {
        return $this->output;
    }

    public function omeka(): Omeka
    {
        return $this->omekaContext->readyInstance();
    }

    public function isOffline(): bool
    {
        return $this->isOffline;
    }
}
