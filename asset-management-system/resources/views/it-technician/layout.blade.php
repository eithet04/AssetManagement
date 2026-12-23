<x-layouts.app :title="$__env->yieldContent('breadcrumb', 'Dashboard')" section="Maintenance">
    <div class="ui-page">
        @yield('content')
    </div>
</x-layouts.app>
