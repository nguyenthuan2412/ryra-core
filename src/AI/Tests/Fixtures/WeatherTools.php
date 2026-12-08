<?php

namespace Ryra\Core\AI\Tests\Fixtures;

use Ryra\Core\AI\Tool\Attributes\Tool;
use Ryra\Core\AI\Tool\Attributes\ToolParam;

class WeatherTools
{
    public int $invocations = 0;

    #[Tool('Get the current temperature of a city')]
    public function getWeather(
        #[ToolParam('City name')]
        string $city,
        #[ToolParam('Temperature unit', enum: ['c', 'f'])]
        string $unit = 'c',
        ?int $days = null,
    ): string {
        $this->invocations++;

        return sprintf('%s: 30 do %s (%s ngay)', $city, $unit, $days ?? 1);
    }

    #[Tool('Throw an error to test exception handling', name: 'broken_tool')]
    public function broken(): string
    {
        throw new \RuntimeException('The weather service is failing');
    }

    public function notATool(): string
    {
        return 'not registered';
    }
}
