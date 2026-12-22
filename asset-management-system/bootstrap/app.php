<?php

use App\Http\Middleware\AuditAccessMiddleware;
use App\Http\Middleware\EnsurePasswordChanged;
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
        ]);

        // Consolidated role-access middleware groups to avoid repeating auth + role lists across route files.
        $middleware->group('auth.admin', [
            'auth',
            'role:admin',
        ]);
        $middleware->group('auth.asset_managers', [
            'auth',
            'role:admin,asset_controller',
        ]);
        $middleware->group('auth.consumables_view', [
            'auth',
            'role:admin,asset_controller,finance_officer',
        ]);
        $middleware->group('auth.operations', [
            'auth',
            'role:admin,manager,asset_controller,it_technician,hr_admin_staff,management_viewer,finance_officer',
        ]);
        $middleware->group('auth.staff_workspace', [
            'auth',
            'role:manager,employee,it_technician,hr_admin_staff,management_viewer,finance_officer',
        ]);
        $middleware->group('auth.audit_viewers', [
            'auth',
            'role:admin,asset_controller,manager,it_technician,hr_admin_staff,finance_officer,employee',
        ]);
        $middleware->group('auth.all_roles', [
            'auth',
            'role:admin,manager,asset_controller,it_technician,hr_admin_staff,management_viewer,finance_officer,employee',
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
