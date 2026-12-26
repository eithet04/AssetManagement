@php
    $roleOptions = $roles->pluck('name', 'id')->all();
    $departmentOptions = $departments->pluck('name', 'id')->all();
    $activeDepartmentOptions = $departments->where('is_active', true)->pluck('name', 'id')->all();
    $jobTitleOptions = ($jobTitles ?? collect())->pluck('name', 'id')->all();
    $activeJobTitleOptions = ($jobTitles ?? collect())->where('is_active', true)->pluck('name', 'id')->all();
    $hasActiveFilters = collect($userFilters ?? [])->filter(fn ($value) => filled($value))->isNotEmpty();
    $reopenImport = (old('_dialog') === 'import-employees' && ($errors->any() || session('error'))) || $errors->has('employee_file');
@endphp

<x-page-header :title="$pageTitle">
    <x-slot:actions>
        <a class="ui-btn ui-btn-secondary" href="{{ route('admin.users.import-template') }}">
            <x-icon name="download" /> Template
        </a>
        <a class="ui-btn ui-btn-secondary" href="{{ route('admin.users.import.index') }}">
            <x-icon name="upload" /> Import
        </a>
        <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-user">
            <x-icon name="plus" /> Add employee
        </button>
    </x-slot:actions>
</x-page-header>

<x-flash-messages />

@if (session('import_failures'))
    <x-alert tone="warning" class="users-import-failures">
        <div>
            <strong>Skipped import rows</strong>
            <ul>@foreach (session('import_failures') as $failure)<li>{{ $failure }}</li>@endforeach</ul>
            @if (session('import_error_token'))
                <div style="margin-top: 10px;">
                    <a class="ui-btn ui-btn-secondary ui-btn-sm" href="{{ route('admin.users.import.errors', ['token' => session('import_error_token')]) }}">
                        <x-icon name="download" /> Download error rows (.xlsx)
                    </a>
                </div>
            @endif
        </div>
    </x-alert>
@endif

<x-table class="users-table" caption="Employee accounts">
    <x-slot:toolbar>
        <x-filter-bar :action="route('admin.users')" :active="$hasActiveFilters" id="user-filters" aria-label="Filter employees">
            <x-form.field name="q" label="Search" type="search" :value="$userFilters['q'] ?? ''" placeholder="Name, email or employee code" id="user-search-filter" />
            <x-form.field name="role_id" label="Role permission" type="select" :options="$roleOptions" :value="$userFilters['role_id'] ?? ''" placeholder="All roles" id="user-role-filter" />
            <x-form.field name="job_title_id" label="Job title" type="select" :options="$jobTitleOptions" :value="$userFilters['job_title_id'] ?? ''" placeholder="All job titles" id="user-job-title-filter" />
            <x-form.field name="department_id" label="Department" type="select" :options="$departmentOptions" :value="$userFilters['department_id'] ?? ''" placeholder="All departments" id="user-dept-filter" />
            <x-form.field name="access" label="Access" type="select" :options="['active' => 'Active', 'inactive' => 'Inactive']" :value="$userFilters['access'] ?? ''" placeholder="All access" id="user-access-filter" />
        </x-filter-bar>
    </x-slot:toolbar>
    <thead>
        <tr>
            <th>Employee</th>
            <th>Role permission</th>
            <th>Job title</th>
            <th>Department</th>
            <th>Access</th>
            <th class="ui-col-actions">Actions</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($users as $user)
            <tr>
                <td>
                    <div class="users-cell">
                        <span class="users-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                        <span>
                            <span class="ui-cell-main">
                                {{ $user->name }}
                                @if ($user->is(auth()->user()))
                                    <span class="users-you-pill">You</span>
                                @endif
                            </span>
                            <span class="ui-cell-sub">{{ $user->email }}@if ($user->phone) · {{ $user->phone }}@endif</span>
                        </span>
                    </div>
                </td>
                <td>
                    @if ($user->role?->name)
                        <span class="asset-category-pill">{{ $user->role->name }}</span>
                    @else
                        <span class="ui-muted">—</span>
                    @endif
                </td>
                <td>
                    @if ($user->employee?->job_title_label)
                        <span class="ui-cell-main">{{ $user->employee->job_title_label }}</span>
                    @else
                        <span class="ui-muted">—</span>
                    @endif
                </td>
                <td>
                    @if ($user->employee?->department?->name)
                        <span class="ui-cell-main">{{ $user->employee->department->name }}</span>
                    @else
                        <span class="ui-muted">—</span>
                    @endif
                </td>
                <td><x-badge :status="$user->is_active ? 'active' : 'inactive'" /></td>
                <td class="ui-col-actions">
                    <div class="ui-actions">
                        <button class="ui-btn ui-btn-secondary ui-btn-sm users-action-icon" type="button" data-dialog-open="edit-user-{{ $user->id }}" aria-label="Edit employee">
                            <x-icon name="edit" />
                            <span class="sr-only">Edit</span>
                        </button>
                        @if ($user->is_active && $user->isNot(auth()->user()))
                            <x-delete-button :action="route('admin.users.destroy', $user)" label="Deactivate" title="Deactivate this employee?" icon="ban" aria-label="Deactivate employee" class="users-action-icon is-danger"
                                :confirm="'Deactivate '.$user->name.'? They will no longer be able to sign in. Their records are kept, and you can reactivate them later with Edit.'" />
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <x-table.empty colspan="6" title="No employees match these filters." icon="users" />
        @endforelse
    </tbody>
</x-table>

<x-dialog id="import-employees" title="Import employees" size="md" :open="$reopenImport">
    <form method="POST" action="{{ route('admin.users.import.preview') }}" enctype="multipart/form-data" class="users-import-form">
        @csrf
        <input type="hidden" name="_dialog" value="import-employees">
        <input type="hidden" name="_form_modal" value="1">
        @if ($reopenImport && session('error'))
            <x-alert tone="danger" class="ui-dialog-alert" data-dialog-alert>{{ session('error') }}</x-alert>
        @endif
        @if ($reopenImport && $errors->any())
            <x-alert tone="danger" class="ui-dialog-alert" data-dialog-alert>
                @if ($errors->count() === 1)
                    {{ $errors->first() }}
                @else
                    <strong>Please correct the following:</strong>
                    <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                @endif
            </x-alert>
        @endif
        <label class="purchase-import-dropzone @error('employee_file') has-error @enderror" for="employee-import-file" data-employee-dropzone>
            <input
                class="purchase-import-file-input"
                id="employee-import-file"
                type="file"
                name="employee_file"
                accept=".csv,.xlsx,text/csv"
                required
                data-employee-file-input
            >
            <span class="purchase-import-dropzone-icon" aria-hidden="true"><x-icon name="upload" /></span>
            <strong class="purchase-import-dropzone-title" data-employee-filename>Choose a CSV or Excel file</strong>
            <span class="purchase-import-dropzone-meta">.CSV or .XLSX</span>
        </label>
        @error('employee_file')
            <p class="ui-error">{{ $message }}</p>
        @enderror
        <div class="ui-form-actions">
            <a class="ui-btn ui-btn-ghost" href="{{ route('admin.users.import-template') }}"><x-icon name="download" /> Template</a>
            <button class="ui-btn ui-btn-secondary" type="button" data-dialog-close>Cancel</button>
            <button class="ui-btn ui-btn-primary" type="submit">Preview import</button>
        </div>
    </form>
</x-dialog>

<x-dialog-form id="add-user" class="user-modal-form" title="Add employee" :action="route('admin.users.store')" submit="Add employee">
    <div class="user-modal-section user-modal-section-first ui-field-full">
        <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="profile" /></span>
        <strong>Profile</strong>
    </div>
    <x-form.field scope="add-user" name="name" label="Full name" required maxlength="255" autocomplete="name" placeholder="Enter full name" :wide="true" />
    <x-form.field scope="add-user" name="email" label="Gmail address" type="email" required maxlength="255" autocomplete="email" placeholder="name@gmail.com" />
    <x-form.field scope="add-user" name="phone" label="Phone number" type="tel" placeholder="09..." autocomplete="tel" />

    <div class="user-modal-section ui-field-full">
        <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="settings" /></span>
        <strong>User role permission</strong>
    </div>
    <x-form.field scope="add-user" name="role_id" label="Role permission" type="select" :options="$roleOptions" placeholder="Select role permission" hint="Controls system access and permissions." required :wide="true" />

    <div class="user-modal-section ui-field-full">
        <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="departments" /></span>
        <strong>Job title & department</strong>
    </div>
    <x-form.field scope="add-user" name="job_title_id" label="Job title" type="select" :options="$activeJobTitleOptions" placeholder="Select job title" hint="Company position only. Does not affect access." />
    <x-form.field scope="add-user" name="department_id" label="Department" type="select" :options="$activeDepartmentOptions" placeholder="Not assigned" />

    <div class="user-modal-section ui-field-full">
        <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="warranties" /></span>
        <strong>Password</strong>
    </div>
    <x-form.field scope="add-user" name="password" label="Temporary password" required id="add-user-password">
        <div class="user-password-wrap">
            <input class="ui-control" id="add-user-password" name="password" type="password" required autocomplete="new-password" placeholder="Create a password">
            <button class="user-password-toggle" type="button" data-password-toggle aria-controls="add-user-password" aria-label="Show password" aria-pressed="false">
                <x-icon name="eye" data-eye-open />
                <x-icon name="eye-off" data-eye-closed hidden />
            </button>
        </div>
    </x-form.field>
    <x-form.field scope="add-user" name="password_confirmation" label="Confirm password" required id="add-user-password-confirm">
        <div class="user-password-wrap">
            <input class="ui-control" id="add-user-password-confirm" name="password_confirmation" type="password" required autocomplete="new-password" placeholder="Re-enter password">
            <button class="user-password-toggle" type="button" data-password-toggle aria-controls="add-user-password-confirm" aria-label="Show password" aria-pressed="false">
                <x-icon name="eye" data-eye-open />
                <x-icon name="eye-off" data-eye-closed hidden />
            </button>
        </div>
    </x-form.field>
</x-dialog-form>

@foreach ($users as $user)
    @php($scope = 'edit-user-'.$user->id)
    <x-dialog-form :id="$scope" class="user-modal-form" title="Edit employee" :description="$user->name.' · '.$user->email" :action="route('admin.users.update', $user)" method="PUT">
        <div class="user-modal-section user-modal-section-first ui-field-full">
            <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="profile" /></span>
            <strong>Contact</strong>
        </div>
        <x-form.field :scope="$scope" name="email" label="Gmail address" type="email" :value="$user->email" required maxlength="255" autocomplete="off" placeholder="name@gmail.com" />
        <x-form.field :scope="$scope" name="phone" label="Phone number" type="tel" :value="$user->phone" placeholder="+959..." />

        <div class="user-modal-section ui-field-full">
            <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="settings" /></span>
            <strong>User role permission & access</strong>
        </div>
        <x-form.field :scope="$scope" name="role_id" label="Role permission" type="select" :options="$roleOptions" placeholder="Select role permission" :value="$user->role_id" hint="Controls system access and permissions." />
        <x-form.field :scope="$scope" name="is_active" label="Access" type="select" :options="$activeOptions" :value="$user->is_active ? '1' : '0'" />

        <div class="user-modal-section ui-field-full">
            <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="departments" /></span>
            <strong>Job title & department</strong>
        </div>
        <x-form.field :scope="$scope" name="job_title_id" label="Job title" type="select" :options="$activeJobTitleOptions + ($user->employee?->jobTitle ? [$user->employee->job_title_id => $user->employee->jobTitle->name] : [])" placeholder="Not assigned" :value="$user->employee?->job_title_id" hint="Company position only. Does not affect access." />
        <x-form.field :scope="$scope" name="department_id" label="Department" type="select" :options="$activeDepartmentOptions + ($user->employee?->department ? [$user->employee->department_id => $user->employee->department->name] : [])" placeholder="Not assigned" :value="$user->employee?->department_id" />
        @if ($user->employee)
            <x-form.field :scope="$scope" name="employee_code" label="Employee code" :value="$user->employee->employee_code" required maxlength="255" />
            <x-form.field :scope="$scope" name="employment_status" label="Employment status" type="select" :options="['active' => 'Active', 'inactive' => 'Inactive']" :value="$user->employee->employment_status" required />
        @endif
    </x-dialog-form>
@endforeach

<script>
(() => {
    const dropzone = document.querySelector('[data-employee-dropzone]');
    const input = document.querySelector('[data-employee-file-input]');
    const label = document.querySelector('[data-employee-filename]');
    if (!dropzone || !input || !label) return;

    const updateName = () => {
        const file = input.files?.[0];
        label.textContent = file ? file.name : 'Choose a CSV or Excel file';
        dropzone.classList.toggle('has-file', Boolean(file));
    };

    input.addEventListener('change', updateName);
    ['dragenter', 'dragover'].forEach((type) => {
        dropzone.addEventListener(type, (event) => {
            event.preventDefault();
            dropzone.classList.add('is-dragging');
        });
    });
    ['dragleave', 'drop'].forEach((type) => {
        dropzone.addEventListener(type, (event) => {
            event.preventDefault();
            dropzone.classList.remove('is-dragging');
        });
    });
    dropzone.addEventListener('drop', (event) => {
        const files = event.dataTransfer?.files;
        if (!files?.length) return;
        input.files = files;
        updateName();
    });
})();
</script>
