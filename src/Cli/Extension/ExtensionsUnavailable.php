<?php

namespace OSC\Cli\Extension;

/** The extension commands can't be loaded: no Omeka S was found, or it can't start or is not installed. */
final class ExtensionsUnavailable extends \RuntimeException
{
}
