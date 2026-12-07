<?php

namespace OSC\Cli\Extension;

use OSC\Extension\Input;

/** An extension command's own arguments and options, by camelCase name; never the global options. */
final class ExtensionInput implements Input
{
    /**
     * @param array<string, mixed> $values        The parsed values of the declared names
     * @param string[]             $declaredNames The command's argument and option names, in declaration order
     */
    public function __construct(private readonly array $values, private readonly array $declaredNames)
    {
    }

    public function value(string $name): mixed
    {
        if (!in_array($name, $this->declaredNames, true)) {
            $declared = $this->declaredNames ? implode(', ', $this->declaredNames) : 'nothing';
            throw new \InvalidArgumentException("Unknown argument or option '{$name}'; this command declares: {$declared}.");
        }
        return $this->values[$name] ?? null;
    }

    public function values(): array
    {
        return $this->values;
    }
}
