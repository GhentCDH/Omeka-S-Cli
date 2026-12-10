<?php

namespace OSC\Exceptions;

/** Omeka S is installed, but its code is newer than its database: migrations are pending (core:migrate runs them). */
class OmekaNeedsMigrationException extends \Exception
{
    public function __construct(
        string $message = 'Omeka S needs a database migration (the code is newer than the database). Run core:migrate first.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
