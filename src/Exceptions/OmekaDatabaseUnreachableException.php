<?php

namespace OSC\Exceptions;

/**
 * Omeka S could not connect to its database, so whether it is installed can't be told. Omeka S itself
 * reports such a database as "not installed" (OmekaInstance::isInstalled()).
 */
class OmekaDatabaseUnreachableException extends \Exception
{
    /** @param string $error The connection error */
    public function __construct(string $error, ?\Throwable $previous = null)
    {
        parent::__construct("Cannot connect to the database of Omeka S: {$error}", 0, $previous);
    }
}
