<?php

namespace IdaasPassportTests;

use Idaas\Passport\PassportServiceProvider;
use Laravel\Passport\Passport;
use Orchestra\Testbench\TestCase;

abstract class PackageTestCase extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [PassportServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        Passport::loadKeysFrom(__DIR__.'/files');
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.default' => 'testing',
            'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutExceptionHandling();
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/passport/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
