<x-layouts.auth :title="trim($__env->yieldContent('title'))" aria-labelledby="error-title">
    <div class="auth-card-icon"><x-icon name="alert" /></div>
    <p class="auth-code">Error @yield('code')</p>
    <h1 class="auth-title" id="error-title">@yield('title')</h1>
    <p class="auth-subtitle">@yield('message')</p>
    <div class="auth-actions">
        <a class="ui-btn ui-btn-primary" href="{{ route('home') }}">Go to my dashboard</a>
        @hasSection('secondary-action')
            @yield('secondary-action')
        @else
            <a class="ui-btn ui-btn-secondary" href="javascript:history.back()">Go back</a>
        @endif
    </div>
</x-layouts.auth>
