<?php

namespace Ryra\Core\AI;

use Closure;
use Ryra\Core\AI\Drivers\ClaudeDriver;
use Ryra\Core\AI\Drivers\GeminiDriver;
use Ryra\Core\AI\Drivers\OpenAIDriver;
use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\Contracts\AI\ChatModel;
use Ryra\Core\Contracts\Config\Repository;
use Ryra\Core\Contracts\Container\Container;
use Ryra\Core\Macro\Macroable;
use Ryra\Core\Support\Manager;

/**
 * The entry point of the entire AI component.
 *
 * Method not declared here will be forwarded by Manager to the default driver.
 *
 * @method \Ryra\Core\AI\Response\ChatResponse call(Prompt $prompt, ?ChatOptions $options = null)
 * @method \Generator                          stream(Prompt $prompt, ?ChatOptions $options = null)
 */
class AIManager extends Manager
{
    use Macroable;

    /**
     * Another name for the same driver, converted to the standard name before reading the config.
     */
    protected const ALIASES = [
        'anthropic' => 'claude',
        'google' => 'gemini',
    ];

    protected Repository $config;

    /**
     * Drivers are automatically registered by the application in addition to the available drivers.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * @var array<string, ChatModel>
     */
    protected array $resolved = [];

    public function __construct(protected Container $container)
    {
        $this->config = $this->container->get('config');
    }

    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('ai.default', 'claude');
    }

    /**
     * Get the driver by name, have a cache so it doesn't rebuild each time you call it.
     */
    public function driver(?string $driver = null, array $params = []): mixed
    {
        $driver ??= $this->getDefaultDriver();
        $driver = static::ALIASES[$driver] ?? $driver;

        return $this->resolved[$driver] ??= $this->resolve($driver);
    }

    /**
     * Open a new conversation session on the specified driver.
     */
    public function chat(?string $driver = null): ChatClient
    {
        return new ChatClient($this->driver($driver));
    }

    /**
     * Register a new supplier without having to edit the core.
     *
     * AI::extend('grok', fn (array $config) => new GrokDriver($config));
     */
    public function extend(string $driver, Closure $creator): static
    {
        $this->customCreators[$driver] = $creator;
        unset($this->resolved[$driver]);

        return $this;
    }

    /**
     * List of configured drivers in config/ai.php.
     *
     * @return array<int, string>
     */
    public function drivers(): array
    {
        return array_keys((array) $this->config->get('ai.drivers', []));
    }

    protected function resolve(string $driver): ChatModel
    {
        $config = $this->driverConfig($driver);

        if (isset($this->customCreators[$driver])) {
            return ($this->customCreators[$driver])($config, $this->container);
        }

        // Allows you to specify classes directly in the config, convenient when writing your own driver.
        if (isset($config['driver']) && class_exists($config['driver'])) {
            return new $config['driver']($config);
        }

        return match ($driver) {
            'claude' => new ClaudeDriver($config),
            'openai' => new OpenAIDriver($config),
            'gemini' => new GeminiDriver($config),
            default => throw new AIException(
                sprintf('AI driver "%s" is not supported. Use AI::extend() to register yourself.', $driver)
            ),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function driverConfig(string $driver): array
    {
        $config = $this->config->get("ai.drivers.{$driver}");

        if (!is_array($config)) {
            throw new AIException(
                sprintf('AI driver "%s" is not configured in config/ai.php.', $driver)
            );
        }

        return $config;
    }
}
