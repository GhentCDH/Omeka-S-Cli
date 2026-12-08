<?php

namespace OSC\Cli\Extension;

/**
 * An extension command's definition is refused. The message is the reason only, e.g. "it declares no command
 * name": whoever reports it names the module and class.
 */
final class DefinitionRefused extends \InvalidArgumentException
{
}
