<?php

namespace Ryra\Core\AI\Template;

use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\Support\Arrayable;
use Stringable;

/**
 * The prompt template has variables, instead of concatenating scattered strings in business code.
 *
 *   $template = PromptTemplate::make('Summary tour {name_tour} in {so_cau} sentences.');
 *   $template->render(['name_tour' => 'Ha Long 3D2D', 'so_cau' => 3]);
 *
 * The missing variable will report an error immediately instead of quietly sending "{ten_tour}" to the model.
 */
class PromptTemplate implements Stringable
{
    /**
     * @param array<string, mixed> $defaults Default value for the variable.
     */
    public function __construct(
        protected string $template,
        protected array $defaults = [],
    ) {}

    /**
     * @param array<string, mixed> $defaults
     */
    public static function make(string $template, array $defaults = []): static
    {
        return new static($template, $defaults);
    }

    /**
     * Load samples from file, convenient when the prompt is long and needs to be reviewed via git.
     */
    public static function fromFile(string $path, array $defaults = []): static
    {
        if (!is_file($path)) {
            throw new AIException(sprintf('Prompt template file not found: "%s".', $path));
        }

        return new static((string) file_get_contents($path), $defaults);
    }

    /**
     * @param array<string, mixed> $variables
     */
    public function with(array $variables): static
    {
        return new static($this->template, array_merge($this->defaults, $variables));
    }

    /**
     * @param array<string, mixed> $variables
     */
    public function render(array $variables = []): string
    {
        $variables = array_merge($this->defaults, $variables);
        $missing = array_diff($this->variables(), array_keys($variables));

        if ($missing !== []) {
            throw new AIException(sprintf(
                'Missing prompt variables: %s. Template: "%s".',
                implode(', ', $missing),
                mb_strimwidth($this->template, 0, 80, '...'),
            ));
        }

        $replacements = [];

        foreach ($variables as $key => $value) {
            $replacements['{' . $key . '}'] = $this->stringify($value);
        }

        return strtr($this->template, $replacements);
    }

    /**
     * List of variables included in the template.
     *
     * @return array<int, string>
     */
    public function variables(): array
    {
        preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $this->template, $matches);

        return array_values(array_unique($matches[1]));
    }

    public function raw(): string
    {
        return $this->template;
    }

    protected function stringify(mixed $value): string
    {
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        if (is_array($value)) {
            // Sequential arrays are presented in bullet form for an easy-to-read model.
            if (array_is_list($value)) {
                return implode(PHP_EOL, array_map(
                    fn (mixed $item): string => '- ' . $this->stringify($item),
                    $value,
                ));
            }

            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return '';
        }

        return (string) $value;
    }

    public function __toString(): string
    {
        return $this->render();
    }
}
