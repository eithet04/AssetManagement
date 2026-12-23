<?php

use App\Http\Middleware\AuditAccessMiddleware;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'permission' => EnsureUserHasPermission::class,
        ]);

        // Dynamic RBAC permission middleware groups (supports both built-in and custom roles).
        $middleware->group('auth.admin', [
            'auth',
            'permission:admin.manage',
        ]);
        $middleware->group('auth.asset_managers', [
            'auth',
            'permission:assets.manage',
        ]);
        $middleware->group('auth.consumables_view', [
            'auth',
            'permission:consumables.view,consumables.manage',
        ]);
        $middleware->group('auth.operations', [
            'auth',
            'permission:assets.view,assets.manage,assets.status,assignments.view,assignments.manage,returns.manage,transfers.manage,requests.review,requests.own,maintenance.view,maintenance.manage,maintenance.report,purchases.manage,verification.manage,disposals.manage,people.view,reports.view,admin.manage',
        ]);
        $middleware->group('auth.staff_workspace', [
            'auth',
            'permission',
        ]);
        $middleware->group('auth.audit_viewers', [
            'auth',
            'permission:audit.view',
        ]);
        $middleware->group('auth.all_roles', [
            'auth',
            'permission',
        ]);

        $middleware->web(append: [
            EnsurePasswordChanged::class,
            AuditAccessMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /**
         * Business-rule checks use abort(422, 'message'). For normal form submissions, send the user
         * back to the form with the message and their input instead of showing an error page.
         */
        $exceptions->render(function (HttpException $exception, Request $request) {
            if ($exception->getStatusCode() !== 422 || $request->expectsJson() || $request->isMethod('GET')) {
                return null;
            }

            return back()
                ->withInput($request->except(['password', 'password_confirmation', 'current_password']))
                ->with('error', $exception->getMessage() ?: 'This action could not be completed.');
        });
    })->create();
