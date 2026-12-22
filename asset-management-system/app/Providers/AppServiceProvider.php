<?php

namespace App\Providers;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetPurchaseRecord;
use App\Models\AssetRequest;
use App\Models\AssetReturn;
use App\Models\AssetVerificationItem;
use App\Models\AssetVerificationSession;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceHistory;
use App\Models\MaintenanceRecord;
use App\Models\PurchaseMaster;
use App\Models\Role;
use App\Models\User;
use App\Observers\AuditLogObserver;
use App\Support\AuditLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void {}

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::defaultView('pagination.default');

        foreach ([
            Asset::class, AssetAssignment::class, AssetDisposal::class, AssetPurchaseRecord::class, AssetRequest::class,
            AssetReturn::class, AssetVerificationItem::class,
            AssetVerificationSession::class, PurchaseMaster::class, Category::class, CompanySetting::class,
            Department::class, Employee::class, Location::class, MaintenanceHistory::class, MaintenanceRecord::class,
            Role::class, User::class,
        ] as $model) {
            $model::observe(AuditLogObserver::class);
        }

        Event::listen(Login::class, fn (Login $event) => app(AuditLogger::class)->recordAuthentication($event->user, 'login', request()));
        Event::listen(Logout::class, fn (Logout $event) => $event->user
            ? app(AuditLogger::class)->recordAuthentication($event->user, 'logout', request())
            : null);
        Event::listen(Failed::class, function (Failed $event): void {
            app(AuditLogger::class)->recordFailedLogin((string) ($event->credentials['identifier'] ?? $event->credentials['email'] ?? ''), request());
        });
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            $user = $event->user;
            app(AuditLogger::class)->record($user, 'authentication', 'password_reset', "{$user->name} reset their password.", request: request());
        });

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login-ip:'.$request->ip()),
            Limit::perMinute(5)->by('login-id:'.$request->ip().'|'.strtolower((string) $request->input('identifier'))),
        ]);
        RateLimiter::for('verification-email', fn (Request $request) => Limit::perMinute(5)->by('verification:'.$request->ip()));
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(10)->by('two-factor:'.$request->ip()));
        RateLimiter::for('two-factor-resend', fn (Request $request) => Limit::perMinute(3)->by('two-factor-resend:'.$request->ip()));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by('password-reset:'.$request->ip()));
    }
}
