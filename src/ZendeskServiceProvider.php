<?php

namespace AlexanderPoellmann\LaravelZendesk;

use AlexanderPoellmann\LaravelZendesk\Commands\CheckCommand;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class ZendeskServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-zendesk')
            ->hasConfigFile('laravel-zendesk')
            ->hasCommand(CheckCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->scoped(Zendesk::class);

        $this->app->scoped(ZendeskConnection::class);

        $this->app->scoped(RequestRunner::class);
    }
}
