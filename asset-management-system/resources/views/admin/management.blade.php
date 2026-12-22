{{-- Admin set-up pages. Each section lives in admin/sections/{section}.blade.php. --}}
@php
    $descriptions = [
        'locations' => 'Manage godowns, storerooms, offices and meeting rooms by name.',
        'departments' => 'Manage employee departments while keeping assignment history intact.',
        'job-titles' => 'Manage employee job titles separately from system user role permissions.',
        'users' => 'Create accounts, assign user role permissions, link job titles, and control sign-in access.',
        'settings' => 'Company name, support contact and currency.',
    ];
    $activeOptions = ['1' => 'Active', '0' => 'Inactive'];
@endphp

<x-layouts.app :title="$pageTitle" section="Administration">
    <div class="ui-page">
        @include('admin.sections.'.$section)
    </div>
</x-layouts.app>
