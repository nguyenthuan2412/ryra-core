<?php

namespace Ryra\Core\Console;

use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Console\Attributes\Argument;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Support\Str;
use Swoole\Coroutine;

abstract class Command extends SymfonyCommand
{
    public readonly InputInterface $input;

    public readonly OutputInterface $output;

    public SymfonyStyle $io;

    public bool $runInCoroutine = true;

    protected function configure()
    {
        $reflection = new \ReflectionClass($this);
        $attributes = $reflection->getAttributes(AsCommand::class);
        if (!empty($attributes)) {
            $attribute = $attributes[0]->newInstance();
            $this->setName($attribute->name);
            $this->setDescription($attribute->description);
            $this->setAliases($attribute->aliases);
            $this->setHidden($attribute->hidden);
            $this->setHelp($attribute?->help ?? '');
            foreach ($attribute?->usages ?? [] as $usage) {
                $this->addUsage($usage);
            }

            $reflectionProperties = $reflection->getProperties();
            foreach ($reflectionProperties as $property) {
                $optionAttributes = $property->getAttributes(Option::class);
                if (!empty($optionAttributes)) {
                    $optionAttribute = $optionAttributes[0]->newInstance();
                    $mode = $this->resolveInputMode($property, true);
                    $this->addOption(
                        $property->getName(),
                        $optionAttribute->shortcut,
                        $mode,
                        $optionAttribute->description,
                        $property->hasDefaultValue()
                            ? $mode == InputOption::VALUE_NONE ? null :$property->getDefaultValue()
                            : null
                    );
                }

                $argumentAttributes = $property->getAttributes(Argument::class);
                if (!empty($argumentAttributes)) {
                    $argumentAttribute = $argumentAttributes[0]->newInstance();
                    $this->addArgument(
                        $property->getName(),
                        $this->resolveInputMode($property, false),
                        $argumentAttribute->description,
                        $property->hasDefaultValue() ? $property->getDefaultValue() : null
                    );
                }
            }
        }
    }

    private function resolveInputMode(\ReflectionProperty $property, bool $isOption): int
    {
        $type = $property->getType();
        $hasDefault = $property->hasDefaultValue();
        $default = $hasDefault ? $property->getDefaultValue() : null;

        $nullable = $type instanceof \ReflectionNamedType && $type->allowsNull();

        if ($isOption) {
            if ($type instanceof \ReflectionNamedType) {
                $typeName = $type->getName();

                if ($typeName === 'bool') {
                    return $nullable || $default === true
                        ? InputOption::VALUE_NEGATABLE
                        : InputOption::VALUE_NONE;
                }

                if ($typeName === 'array') {
                    return InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
                }
            }

            if ($type instanceof \ReflectionUnionType) {
                $types = array_map(
                    fn (\ReflectionNamedType $type) => $type->getName(),
                    $type->getTypes()
                );

                if (
                    in_array('bool', $types, true)
                    && in_array($default, [false], true)
                ) {
                    return InputOption::VALUE_OPTIONAL;
                }
            }

            return InputOption::VALUE_REQUIRED;
        }

        if ($type instanceof ReflectionNamedType && $type->getName() === 'array') {
            return InputArgument::IS_ARRAY | (
                $hasDefault
                    ? InputArgument::OPTIONAL
                    : InputArgument::REQUIRED
            );
        }

        return ($hasDefault || $nullable)
            ? InputArgument::OPTIONAL
            : InputArgument::REQUIRED;
    }

    abstract public function handle(): void;

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->output = $output;
        $this->io = new SymfonyStyle($input, $output);

        $this->hydrateInput();

        if ($this->runInCoroutine) {
            \Co\run(fn () => Coroutine::create([$this, 'handle']));
        } else {
            $this->handle();
        }

        return self::SUCCESS;
    }

    /**
     * Push option/argument values ​​from input into properties with corresponding attributes.
     */
    private function hydrateInput(): void
    {
        foreach ((new \ReflectionObject($this))->getProperties() as $property) {
            $isOption = $property->getAttributes(Option::class) !== [];
            $isArgument = $property->getAttributes(Argument::class) !== [];

            if (!$isOption && !$isArgument) {
                continue;
            }

            $value = $isOption
                ? $this->input->getOption($property->getName())
                : $this->input->getArgument($property->getName());

            $this->assignProperty($property, $value);
        }
    }

    private function assignProperty(\ReflectionProperty $property, mixed $value): void
    {
        $type = $property->getType();
        $nullable = $type?->allowsNull() ?? true;

        if ($value === null) {
            if (!$nullable) {
                return;
            }
        } else {
            $value = $this->castValue($value, $type);
        }

        if ($property->isReadOnly() && $property->isInitialized($this)) {
            return;
        }

        $property->setValue($this, $value);
    }

    private function castValue(mixed $value, ?\ReflectionType $type): mixed
    {
        if (!$type instanceof \ReflectionNamedType) {
            return $value;
        }

        $typeName = $type->getName();

        if ($typeName === 'array') {
            return \is_array($value) ? $value : [$value];
        }

        return $this->castScalar($value, $typeName);
    }

    private function castScalar(mixed $value, string $type): mixed
    {
        if (\is_array($value)) {
            return \array_map(fn (mixed $item) => $this->castScalar($item, $type), $value);
        }

        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => \is_bool($value) ? $value : \filter_var($value, FILTER_VALIDATE_BOOL),
            'string' => (string) $value,
            default => $this->castEnum($value, $type),
        };
    }

    private function castEnum(mixed $value, string $type): mixed
    {
        if (\enum_exists($type) && !($value instanceof $type)) {
            return \is_subclass_of($type, \BackedEnum::class) ? $type::from($value) : $value;
        }

        return $value;
    }

    public function argument(string $name): mixed
    {
        return $this->input->getArgument($name);
    }

    public function arguments(): array
    {
        return $this->input->getArguments();
    }

    public function option(string $name): mixed
    {
        return $this->input->getOption($name);
    }

    public function options(): array
    {
        return $this->input->getOptions();
    }

    public function ask(string $question, ?string $default = null, ?callable $validator = null): mixed
    {
        return $this->io->ask($question, $default, $validator);
    }

    public function secret(string $question, ?callable $validator = null): mixed
    {
        return $this->io->askHidden($question, $validator);
    }

    public function confirm(string $question, bool $default = true): bool
    {
        return $this->io->confirm($question, $default);
    }

    public function anticipate(string $question, array|callable $choices): mixed
    {
        $question = new Question($question);

        if (\is_array($choices)) {
            $question->setAutocompleterValues($choices);
        } else {
            $question->setAutocompleterCallback($choices);
        }

        return $this->getHelper('question')
            ->ask($this->input, $this->output, $question);
    }

    public function choice(string $question, array $choices, mixed $default = null, bool $multiSelect = false): mixed
    {
        return $this->io->choice($question, $choices, $default, $multiSelect);
    }

    public function line(string|array $message): void
    {
        $this->io->text($message);
    }

    public function comment(string|array $message): void
    {
        $this->io->comment($message);
    }

    public function success(string|array $message): void
    {
        $this->io->success($message);
    }

    public function error(string|array $message): void
    {
        $this->io->error($message);
    }

    public function warning(string|array $message): void
    {
        $this->io->warning($message);
    }

    public function note(string|array $message): void
    {
        $this->io->note($message);
    }

    public function info(string|array $message): void
    {
        $this->io->info($message);
    }

    public function caution(string|array $message): void
    {
        $this->io->caution($message);
    }

    public function newLine(int $count = 1): void
    {
        $this->io->newLine($count);
    }

    public function table(array $headers, array $rows): void
    {
        $this->io->table($headers, $rows);
    }

    public function listing(array $elements): void
    {
        $this->io->listing($elements);
    }

    public function section(string $message): void
    {
        $this->io->section($message);
    }

    public function title(string $message): void
    {
        $this->io->title($message);
    }
}