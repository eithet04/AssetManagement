{{--
    A dialog that holds one form: the usual way to add or edit a record.

    <x-dialog-form id="edit-asset-5" title="Edit asset" :action="route(...)" method="PUT">
        <x-form.field name="name" label="Name" :value="$asset->name" scope="edit-asset-5" />
    </x-dialog-form>

    Every form carries a hidden "_dialog" field with the dialog id. If the
    form comes back with errors, the same dialog opens again. Give each field
    scope="{dialog id}" so only that dialog refills what the user typed.
--}}
@props([
    'id',
    'title',
    'action',
    'method' => 'POST',
    'description' => null,
    'submit' => 'Save changes',
    'size' => 'md',
    'files' => false,
])

@php
    $reopen = old('_dialog') === $id && ($errors->any() || session('error'));
    $spoofMethod = strtoupper($method);
@endphp

<x-dialog :id="$id" :title="$title" :description="$description" :size="$size" :open="$reopen">
    <form method="POST" action="{{ $action }}" @if ($files) enctype="multipart/form-data" @endif {{ $attributes }}>
        @csrf
        @if ($spoofMethod !== 'POST')
            @method($spoofMethod)
        @endif
        <input type="hidden" name="_dialog" value="{{ $id }}">
        <input type="hidden" name="_form_modal" value="1">
        @if ($reopen && session('error'))
            <x-alert tone="danger" class="ui-dialog-alert" data-dialog-alert>{{ session('error') }}</x-alert>
        @endif
        @if ($reopen && $errors->any())
            <x-alert tone="danger" class="ui-dialog-alert" data-dialog-alert>
                @if ($errors->count() === 1)
                    {{ $errors->first() }}
                @else
                    <strong>Please correct the following:</strong>
                    <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                @endif
            </x-alert>
        @endif
        <div class="ui-form-grid">
            {{ $slot }}
        </div>
        <div class="ui-form-actions">
            <button class="ui-btn ui-btn-secondary" type="button" data-dialog-close>Cancel</button>
            <button class="ui-btn ui-btn-primary" type="submit">{{ $submit }}</button>
        </div>
    </form>
</x-dialog>
