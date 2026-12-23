{{--
    A labelled form control with its hint and validation error.

    <x-form.field name="serial_number" label="Serial number" />
    <x-form.field name="condition" label="Condition" type="select" :options="['good' => 'Good', 'fair' => 'Fair']" />
    <x-form.field name="notes" label="Notes" type="textarea" />

    For anything custom, put your own control in the slot; it is used instead.
    Extra attributes (required, maxlength, min, placeholder...) go on the control.

    scope: inside an <x-dialog-form>, pass the dialog id. The field then only
    refills typed input and shows errors when that dialog was the one submitted,
    so one failed Edit doesn't leak into every other form on the page.
--}}
@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
    'options' => [],
    'placeholder' => null,
    'hint' => null,
    'id' => null,
    'scope' => null,
    'wide' => false,
])

@php
    $fieldId = $id ?? 'field-'.($scope ? $scope.'-' : '').\Illuminate\Support\Str::slug(str_replace(['[', ']'], '-', $name));
    $errorKey = trim(str_replace(['[', ']'], ['.', ''], $name), '.');
    $isSubmittedForm = old('_dialog') === $scope;
    $hasError = $isSubmittedForm && $errors->has($errorKey);
    $current = $isSubmittedForm ? old($errorKey, $value) : $value;
    $describedBy = $hasError ? $fieldId.'-error' : null;
    $isNoteField = \App\Support\TextLimits::isNoteField($name);
    $noteMax = $isNoteField ? \App\Support\TextLimits::NOTE_MAX : null;
    $currentLength = $noteMax !== null ? mb_strlen((string) ($current ?? '')) : 0;

    $mergedDefaults = [
        'id' => $fieldId,
        'name' => $name,
        'class' => 'ui-control',
        'aria-invalid' => $hasError ? 'true' : null,
        'aria-describedby' => $describedBy ?: null,
    ];
    $controlAttributes = $attributes->merge($mergedDefaults);
    if ($noteMax !== null) {
        $controlAttributes = $controlAttributes->except('maxlength')->merge(['maxlength' => $noteMax]);
    }
@endphp

<div @class(['ui-field', 'ui-field-full' => $wide, 'has-error' => $hasError])>
    <div class="ui-label-row">
        <label class="ui-label" for="{{ $fieldId }}">
            {{ $label }}
            @if ($attributes->has('required'))
                <span class="ui-required" aria-hidden="true">*</span>
            @endif
        </label>
        @if ($noteMax !== null && $slot->isEmpty() && $type !== 'select')
            <span class="ui-char-count" data-char-count-for="{{ $fieldId }}" data-char-max="{{ $noteMax }}">{{ $currentLength }}/{{ $noteMax }}</span>
        @endif
    </div>

    @if ($slot->isNotEmpty())
        {{ $slot }}
    @elseif ($type === 'select')
        <select {{ $controlAttributes }}>
            @if ($placeholder !== null)
                <option value="">{{ $placeholder }}</option>
            @endif
            @foreach ($options as $optionValue => $optionLabel)
                <option value="{{ $optionValue }}" @selected((string) $current === (string) $optionValue)>{{ $optionLabel }}</option>
            @endforeach
        </select>
    @elseif ($type === 'textarea')
        <textarea {{ $controlAttributes->merge(['rows' => 3, 'placeholder' => $placeholder]) }}>{{ $current }}</textarea>
    @else
        <input {{ $controlAttributes->merge(['type' => $type, 'value' => in_array($type, ['password', 'file'], true) ? null : $current, 'placeholder' => $placeholder]) }}>
    @endif

    @if ($hint)
        <p class="ui-hint" id="{{ $fieldId }}-hint">{{ $hint }}</p>
    @endif
    @if ($hasError)
        <p class="ui-error" id="{{ $fieldId }}-error">{{ $errors->first($errorKey) }}</p>
    @endif
</div>
