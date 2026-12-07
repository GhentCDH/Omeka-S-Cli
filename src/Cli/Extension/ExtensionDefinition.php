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
    /** @var list<array{string, string, mixed}> */
    private array $arguments = [];
    /** @var list<array{string, string, ?callable, mixed}> */
    private array $options = [];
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

    public function argument(string $spec, string $description = '', mixed $default = null): static
    {
        $this->arguments[] = [$spec, $description, $default];
        return $this;
    }

    public function option(string $spec, string $description = '', ?callable $filter = null, mixed $default = null): static
    {
        $this->options[] = [$spec, $description, $filter, $default];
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

    /** @return list<array{string, string, mixed}> [raw, description, default] */
    public function declaredArguments(): array
    {
        return $this->arguments;
    }

    /** @return list<array{string, string, ?callable, mixed}> [raw, description, filter, default] */
    public function declaredOptions(): array
    {
        return $this->options;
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
