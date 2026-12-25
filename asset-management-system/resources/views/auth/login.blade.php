<x-layouts.auth title="Sign in">
    <x-slot:intro>
        <span class="auth-intro-eyebrow">
            <x-icon name="assets" /> Company asset management
        </span>
        <h2 class="auth-intro-title">Your asset workspace</h2>
        <p class="auth-intro-copy">Find equipment, check who has it, and see what’s ready to use — all in one calm workspace.</p>

        <div class="auth-highlights" aria-label="Workspace highlights">
            <div class="auth-highlight-box">
                <x-icon name="assets" />
                <strong>Asset register</strong>
                <span>Track codes, serials, locations, and condition.</span>
            </div>
            <div class="auth-highlight-box">
                <x-icon name="assignments" />
                <strong>Handovers</strong>
                <span>Assign, return, transfer, and review requests.</span>
            </div>
            <div class="auth-highlight-box">
                <x-icon name="reports" />
                <strong>Clear history</strong>
                <span>Full lifecycle records and audit logs.</span>
            </div>
        </div>
    </x-slot:intro>

    <h1 class="auth-title">Welcome to Axora</h1>

    <form class="auth-form" method="POST" action="{{ route('login.store') }}">
        @csrf
        <x-form.field name="identifier" label="Gmail address or employee code" autocomplete="username" placeholder="you@gmail.com or EMP-0001" required autofocus />
        <x-form.password name="password" label="Password" id="login-password" autocomplete="current-password" placeholder="Enter your password" />

        <div class="auth-row">
            <label class="auth-check"><input type="checkbox" name="remember" value="1" @checked(old('remember'))> Remember me</label>
            <a class="ui-link" href="{{ route('password.request') }}">Forgot password?</a>
        </div>

        <button class="ui-btn ui-btn-primary auth-submit" type="submit">Sign in</button>
    </form>

    @if (session('status'))
        <x-alert tone="success" class="auth-message">{{ session('status') }}</x-alert>
    @endif
</x-layouts.auth>
