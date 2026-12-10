<?php

namespace Modules\Search\Providers;

use Modules\Search\Console\IndexSearchCommand;
use Nwidart\Modules\Support\ModuleServiceProvider;

class SearchServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Search';

    protected string $nameLower = 'search';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        IndexSearchCommand::class,
    ];

    protected array $providers = [
        RouteServiceProvider::class,
    ];
}
