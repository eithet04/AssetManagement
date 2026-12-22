{{--
    Phase 10 one-page asset actions: one form per action, shared by every row.
    The row's button fills it in (data-fill-* in resources/js/shell.js): the asset id,
    the label shown at the top and, for a return, the employee's reason.

    @include('operations.partials.asset-action-dialogs', [
        'actionDialogs' => ['assign', 'return', 'transfer', 'send'],
        'redirectTo' => 'assets',            // page to come back to: assets or status
        'actionEmployees' => $employees,     // active employees (a manager sees only their department's)
        'actionDepartments' => $departments,
        'actionLocations' => $locations,     // transfer only
        'actionTechnicians' => $technicians, // send to IT only
    ])
--}}
@php
    $employeeOptions = $actionEmployees->mapWithKeys(fn ($employee) => [$employee->id => trim($employee->first_name.' '.$employee->last_name).($employee->department ? ' — '.$employee->department->name : '')])->all();
    $oldAsset = fn (string $dialog) => old('_dialog') === $dialog ? old('asset_id') : '';
@endphp

@if (in_array('assign', $actionDialogs, true))
    <x-dialog-form id="asset-assign" class="asset-action-form" title="Assign asset" :action="route('operations.assignments.store')" submit="Assign">
        <input type="hidden" name="asset_id" value="{{ $oldAsset('asset-assign') }}">
        <input type="hidden" name="redirect_to" value="{{ $redirectTo }}">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="assets" /></span>
            <div class="asset-action-target-meta">
                <span>Asset</span>
                <strong data-fill-text="asset">{{ $oldAsset('asset-assign') ? 'Selected asset' : '' }}</strong>
            </div>
        </div>
        <x-form.field scope="asset-assign" name="assignment_type" label="Assign to" type="select" :options="['employee' => 'Employee', 'location' => 'Location']" required />
        <div class="ui-field-full" data-assignment-target="employee">
            <x-form.field scope="asset-assign" name="employee_id" label="Employee" type="select" :options="$employeeOptions" placeholder="Select an employee" :wide="true" data-searchable />
        </div>
        <div class="ui-field-full" data-assignment-target="location" hidden>
            <x-form.field scope="asset-assign" name="location_id" label="Location" type="select" :options="($actionLocations ?? $locations)->pluck('name', 'id')->all()" placeholder="Select a location" :wide="true" data-searchable />
        </div>
        <x-form.field scope="asset-assign" name="assigned_at" label="Assignment date" type="date" :value="now()->toDateString()" required :wide="true" />
        <x-form.field scope="asset-assign" name="remarks" label="Remarks" type="textarea" rows="2" maxlength="5000" placeholder="Optional remarks" :wide="true" />
    </x-dialog-form>
@endif

@if (in_array('return', $actionDialogs, true))
    <x-dialog-form id="asset-return" class="asset-action-form" title="Record return" :action="route('operations.returns.store-for-asset')" submit="Record return">
        <input type="hidden" name="asset_id" value="{{ $oldAsset('asset-return') }}">
        <input type="hidden" name="redirect_to" value="{{ $redirectTo }}">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="assets" /></span>
            <div class="asset-action-target-meta">
                <span>Asset</span>
                <strong data-fill-text="asset"></strong>
            </div>
        </div>
        <div class="ui-field ui-field-full" data-fill-part="reason" hidden><span class="ui-label">Employee says</span><p class="ui-note" data-fill-text="reason"></p></div>
        <x-form.field scope="asset-return" name="returned_at" label="Return date" type="date" :value="now()->toDateString()" required />
        <x-form.field scope="asset-return" name="return_location_id" label="Return location" type="select" :options="($actionLocations ?? $locations)->pluck('name', 'id')->all()" placeholder="Select location" required />
        <x-form.field scope="asset-return" name="returned_condition" label="Condition" type="select" :options="array_intersect_key($conditionOptions, array_flip(['good', 'fair', 'damaged']))" required />
        <x-form.field scope="asset-return" name="next_status" label="What happens next" type="select" required placeholder="Choose next step"
            :options="['available' => 'Available: no active assignment', 'send_to_it' => 'Report for maintenance review']" />
        <x-form.field scope="asset-return" name="remarks" label="Remarks" maxlength="5000" placeholder="Optional remarks" :wide="true" />
    </x-dialog-form>
@endif

@if (in_array('transfer', $actionDialogs, true))
    <x-dialog-form id="asset-transfer" class="asset-action-form" title="Transfer asset" :action="route('operations.transfers.store')" submit="Transfer">
        <input type="hidden" name="asset_id" value="{{ $oldAsset('asset-transfer') }}">
        <input type="hidden" name="redirect_to" value="{{ $redirectTo }}">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="transfers" /></span>
            <div class="asset-action-target-meta">
                <span>Asset</span>
                <strong data-fill-text="asset"></strong>
            </div>
        </div>
        <x-form.field scope="asset-transfer" name="to_employee_id" label="New employee" type="select" :options="$employeeOptions" placeholder="Assign to location (no employee)" :wide="true" data-searchable />
        <x-form.field scope="asset-transfer" name="to_location_id" label="New location" type="select" :options="$actionLocations->pluck('name', 'id')->all()" placeholder="Select location" />
        <x-form.field scope="asset-transfer" name="transferred_at" label="Transfer date" type="date" :value="now()->toDateString()" required />
        <x-form.field scope="asset-transfer" name="reason" label="Reason" type="textarea" rows="2" placeholder="Enter reason for transfer" required maxlength="5000" :wide="true" />
    </x-dialog-form>
@endif

@if (in_array('send', $actionDialogs, true))
    <x-dialog-form id="asset-send" class="asset-action-form" title="Start maintenance" :action="route('operations.maintenance.store')" submit="Start maintenance" :files="true">
        <input type="hidden" name="asset_id" value="{{ $oldAsset('asset-send') }}">
        <input type="hidden" name="redirect_to" value="{{ $redirectTo }}">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="maintenance" /></span>
            <div class="asset-action-target-meta">
                <span>Asset</span>
                <strong data-fill-text="asset"></strong>
            </div>
        </div>
        <x-form.field scope="asset-send" name="description" label="Problem description" type="textarea" rows="2" placeholder="Describe the issue" required maxlength="5000" :wide="true" />
        <x-form.field scope="asset-send" name="photo" label="Photo (optional)" type="file" accept="image/jpeg,image/png,image/webp" :wide="true" />
    </x-dialog-form>
@endif

@include('operations.partials.assignment-target-script')
