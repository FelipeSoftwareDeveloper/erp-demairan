<?php

declare(strict_types=1);

// Registered modules, in navigation order. Core modules cannot be turned off.
return [
    App\Modules\Dashboard\Module::class,
    App\Modules\Crm\Module::class,
    App\Modules\Sales\Module::class,
    App\Modules\Catalog\Module::class,
    App\Modules\Finance\Module::class,
    App\Modules\Hr\Module::class,
    App\Modules\Calendar\Module::class,
    App\Modules\Mcp\Module::class,
    App\Modules\Integration\Module::class,
    App\Modules\Admin\Module::class,
];
