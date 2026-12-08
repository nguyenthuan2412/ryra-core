# Create Modules

The fastest way to create a new module is to use the existing command:

```bash
php ryra gen:module {ten_module}
```

Example of creating module `user`:

```bash
php ryra gen:module user
```

This command automatically creates the directory structure, module declaration file (manifest) and service provider.

You can also create modules manually following the steps below.

---

## Step 1: Create a folder structure
```
modules/{ten_module}/
├── {ten_module}.module.php
├── src/
│   ├── Controllers/
│   ├── Models/
│   ├── Services/
│   ├── DTOs/
│   ├── Enums/
│   ├── Providers/
│   ├── Middlewares/
│   └── Repositories/
└── views/
```

## Step 2: Create module declaration file
Create file `modules/{ten_module}/{ten_module}.module.php`:

```php
<?php

return [
    'name' => 'Module Name',
    'controllers' => [
        // Register controller classes here
    ],
    'providers' => [
        // Register for service providers here
    ],
];
```

## Step 3: Keys in the module declaration file

| Key | Required | Description |
|------|----------|-------|
| `name` | Yes | Module display name |
| `description` | | Module description |
| `prefix` | | URL prefix for all routes in the module, preceded by the prefix of `#[Group]` |
| `controllers` | | List of HTTP controllers. Route is read from attribute in these classes |
| `providers` | | List of service providers, running in the correct order of declaration |
| `middlewares` | | Middleware applies to all module routes (see [middleware.md](middleware.md)) |
| `commands` | | Module console command (Symfony Command class has `#[AsCommand]`) |
| `websocket_controllers` | | Controller WebSocket |

Full example:

```php
<?php

use Ryra\Modules\Book\Controllers\BookController;
use Ryra\Modules\Book\Providers\BookServiceProvider;
use Ryra\Modules\Book\Commands\SyncBooksCommand;
use Ryra\Core\Session\Middleware\StartSession;

return [
    'name' => 'Book',
    'description' => 'Book management',
    'prefix' => '',

    'controllers' => [
        BookController::class,
    ],

    'providers' => [
        BookServiceProvider::class,
    ],

    'middlewares' => [
        StartSession::class,
    ],

    'commands' => [
        SyncBooksCommand::class,
    ],
];
```

## Remember
- Modules are loaded automatically. Just need the folder to be in `modules/` and have the file `{ten_module}.module.php`
- The namespace of the module is `Ryra\Modules\{TenModule}`, mapped to `modules/{ten_module}/src/`
- View Twig in `views/` is called by `Response::view('file.twig')` from the module's own controller, or `@{ten_module}/file.twig` from elsewhere
- The commands `gen:controller` and `gen:provider` automatically add the class to the module declaration file.
