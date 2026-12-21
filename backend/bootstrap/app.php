<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\DemoTenantMiddleware::class);
        // Ensure BranchIsolationMiddleware authenticates erp_user BEFORE ThrottleRequests runs.
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \App\Http\Middleware\BranchIsolationMiddleware::class
        );
        $middleware->appendToGroup('api', \App\Http\Middleware\AuditMutationMiddleware::class);
        $middleware->alias([
            'bank.branch' => \App\Http\Middleware\BankBranchScopeMiddleware::class,
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'permission' => \App\Http\Middleware\PermissionMiddleware::class,
            'feature' => \App\Http\Middleware\FeatureEnabledMiddleware::class,
            'provider' => \App\Http\Middleware\ProviderAuthMiddleware::class,
            'audit.mutation' => \App\Http\Middleware\AuditMutationMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['new_password', 'new_password_confirmation']);
    })->create();
