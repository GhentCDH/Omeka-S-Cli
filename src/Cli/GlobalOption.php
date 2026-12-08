<?php

namespace OSC\Cli;

use Ahc\Cli\Helper\InflectsString;
use InvalidArgumentException;

/**
 * The definition of one option every command shares, such as --base-path or --offline (see GlobalOptions).
 *
 * The spec follows the extension contract's syntax: '--offline' is a switch, '--color <when>' takes a
 * value, and a long flag may have a short form ('-b --base-path <path>').
 */
final class GlobalOption
{
    use InflectsString;

    private ?string $short = null;
    private ?string $long = null;
    private ?string $placeholder = null;

    /**
     * @param string        $spec         The flags and the placeholder of a value, e.g. '-b --base-path <path>'
     * @param string        $description  One line for help
     * @param string|null   $env          The environment variable that is the default, read when the value is asked for
     * @param mixed         $default      The value when neither the flag nor the variable is given
     * @param \Closure|null $filter       Closure(string): mixed, converts a value option's value (also one from
     *                                    $env); throws InvalidArgumentException for a value it refuses
     * @param bool          $isRepeatable A switch whose value counts how often it was given ('-vv' is 2)
     * @param bool          $isHidden     Left out of help and the reference; still parsed and passed on
     * @throws InvalidArgumentException For a spec without a long flag, or a repeatable option that is not a
     *                                  switch or has an environment variable
     */
    public function __construct(
        string $spec,
        private readonly string $description,
        private readonly ?string $env = null,
        private readonly mixed $default = null,
        private readonly ?\Closure $filter = null,
        private readonly bool $isRepeatable = false,
        private readonly bool $isHidden = false,
    ) {
        foreach (preg_split('/\s+/', trim($spec)) as $part) {
            if (str_starts_with($part, '--')) {
                $this->long = $part;
            } elseif (str_starts_with($part, '-')) {
                $this->short = $part;
            } elseif (str_starts_with($part, '<')) {
                $this->placeholder = $part;
            }
        }
        if ($this->long === null) {
            throw new InvalidArgumentException("Global option '{$spec}' has no long flag.");
        }
        if ($isRepeatable && ($this->placeholder !== null || $env !== null)) {
            throw new InvalidArgumentException("Global option '{$spec}': only a switch without an environment variable can be repeatable.");
        }
    }

    /** The camelCase name of the long flag ('--base-path' → 'basePath'), spelled as adhocore names an option. */
    public function name(): string
    {
        return $this->toCamelCase(substr($this->long, 2));
    }

    public function short(): ?string
    {
        return $this->short;
    }

    public function long(): string
    {
        return $this->long;
    }

    /** The placeholder of a value option, e.g. '<path>'; null for a switch. */
    public function placeholder(): ?string
    {
        return $this->placeholder;
    }

    public function takesValue(): bool
    {
        return $this->placeholder !== null;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function env(): ?string
    {
        return $this->env;
    }

    /** The fixed default; unless another is given, a switch is false and a repeatable switch 0. */
    public function default(): mixed
    {
        if ($this->default !== null || $this->takesValue()) {
            return $this->default;
        }
        return $this->isRepeatable ? 0 : false;
    }

    public function filter(): ?\Closure
    {
        return $this->filter;
    }

    public function isRepeatable(): bool
    {
        return $this->isRepeatable;
    }

    public function isHidden(): bool
    {
        return $this->isHidden;
    }

    /** @return string[] The short flag (if any) and the long flag. */
    public function flags(): array
    {
        return $this->short === null ? [$this->long] : [$this->short, $this->long];
    }
}
