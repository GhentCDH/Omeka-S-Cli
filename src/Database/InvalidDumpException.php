<?php

namespace OSC\Database;

use RuntimeException;

/**
 * A file db:import refuses before it changes anything: not a complete dump of one database.
 */
final class InvalidDumpException extends RuntimeException
{
}
