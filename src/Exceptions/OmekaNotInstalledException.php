<?php

namespace OSC\Exceptions;

/** The Omeka S directory was found, but Omeka S is not installed (no database tables yet). */
class OmekaNotInstalledException extends \Exception
{
    public function __construct(string $message = 'Omeka S is not installed.', int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
