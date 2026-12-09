<?php

namespace OSC\Cli\Extension;

use OSC\Extension\Definition;
use OSC\Extension\OutputFormat;

/**
 * What an extension command's configure() declares, recorded as given: ExtensionCommandAdapter
 * replays it on adhocore and reports what adhocore refuses.
 */
final class ExtensionDefinition implements Definition
{
    private ?string $name = null;
    private string $description = '';
    /** @var list<array{kind: 'argument'|'option', spec: string, description: string, filter: ?callable, default: mixed}> */
    private array $parameters = [];
    /** @var string[] */
    private array $usages = [];
    /** @var OutputFormat[] */
    private array $formats = [];

    public function name(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    public function description(string $description): static
    {
        $this->description = $description;
        return $this;
    }

    public function argument(string $spec, string $description = '', ?callable $filter = null, mixed $default = null): static
    {
        $this->parameters[] = ['kind' => 'argument', 'spec' => $spec, 'description' => $description, 'filter' => $filter, 'default' => $default];
        return $this;
    }

    public function option(string $spec, string $description = '', ?callable $filter = null, mixed $default = null): static
    {
        $this->parameters[] = ['kind' => 'option', 'spec' => $spec, 'description' => $description, 'filter' => $filter, 'default' => $default];
        return $this;
    }

    public function usage(string $text): static
    {
        $this->usages[] = $text;
        return $this;
    }

    public function outputFormats(OutputFormat ...$formats): static
    {
        $this->formats = [...$this->formats, ...$formats];
        return $this;
    }

    public function declaredName(): ?string
    {
        return $this->name;
    }

    public function declaredDescription(): string
    {
        return $this->description;
    }

    /**
     * The arguments and options, in declaration order.
     *
     * @return list<array{kind: 'argument'|'option', spec: string, description: string, filter: ?callable, default: mixed}>
     */
    public function declaredParameters(): array
    {
        return $this->parameters;
    }

    /** @return string[] */
    public function declaredUsages(): array
    {
        return $this->usages;
    }

    /** @return OutputFormat[] */
    public function declaredFormats(): array
    {
        return $this->formats;
    }
}
