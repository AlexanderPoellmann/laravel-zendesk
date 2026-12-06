<?php

namespace AlexanderPoellmann\LaravelZendesk;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory as ZendeskClientFactoryContract;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Support\ZendeskClientFactory;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class ZendeskServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-zendesk')
            ->hasConfigFile('laravel-zendesk');
    }

    public function packageRegistered(): void
    {
        $this->app->scoped(ZendeskClientFactoryContract::class, ZendeskClientFactory::class);

        $this->app->scoped(Zendesk::class);

        $this->app->scoped(ZendeskConnection::class);

        $this->app->scoped(RequestRunner::class);
    }
}
