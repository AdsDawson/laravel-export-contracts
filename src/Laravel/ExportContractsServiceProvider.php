<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Laravel;

use Illuminate\Support\ServiceProvider;

final class ExportContractsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CompareCommand::class]);
        }
    }
}
