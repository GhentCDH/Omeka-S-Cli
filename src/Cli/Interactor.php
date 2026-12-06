<?php

namespace OSC\Cli;

use Ahc\Cli\Output\Writer;

/** adhocore's Interactor, with a stdout writer that colours only when Colors says so (StreamColor). */
class Interactor extends \Ahc\Cli\IO\Interactor
{
    public function __construct(?string $input = null, ?string $output = null)
    {
        parent::__construct($input, $output);
        $this->writer = new Writer($output, new StreamColor(STDOUT));
    }
}
