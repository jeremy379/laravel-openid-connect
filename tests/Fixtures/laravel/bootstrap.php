<?php

use Illuminate\Foundation\Application;
use OpenIDConnect\Laravel\PassportServiceProvider;

return Application::configure(basePath: getenv('OIDC_SMOKE_PATH'))
    ->withProviders([PassportServiceProvider::class], false)
    ->withRouting(health: '/up')
    ->withMiddleware()
    ->withExceptions()
    ->create();
