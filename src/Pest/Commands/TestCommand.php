<?php

namespace Ryra\Core\Pest\Commands;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Module\ModuleManager;
use Ryra\Core\Container\Inject;
use Ryra\Core\Console\Command;
use Ryra\Core\App;
use Pest\TestSuite;
use Pest\Kernel;
use Pest\Panic;

#[AsCommand(
    name: 'test',
    description: 'Run the application test suite'
)]
class TestCommand extends Command
{
    #[Inject]
    protected ModuleManager $modules;

    #[Inject]
    protected App $app;

    #[Option('Run only the tests belonging to the given module.', 'M')]
    protected string $module;

    #[Option('Specify the color mode for the output.', 'C')]
    protected string $colors = 'always';

    public function handle(): void
    {
        $module = $this->modules->get($this->module);

        $folderTest = join_paths($module->getPath(), 'tests');
        $arguments = ['pest', $folderTest];

        $testSuite = TestSuite::getInstance($this->app->root(), $folderTest);
        $isDecorated = $this->colors !== 'never';
        $output = new ConsoleOutput(ConsoleOutput::VERBOSITY_NORMAL, $isDecorated);

        try {
            $kernel = Kernel::boot($testSuite, $this->input, $output);
            $kernel->handle($arguments, $arguments);
            $kernel->terminate();
        } catch (\Throwable|\Error $e) {
            Panic::with($e);
        }
    }
}