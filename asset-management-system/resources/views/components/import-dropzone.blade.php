@props([
    'action',
    'cancelUrl',
    'fieldName' => 'csv_file',
    'inputId' => 'import-file-input',
    'hint' => '.XLSX or .CSV · Dates in YYYY-MM-DD (e.g. 2026-12-24)',
])

<section class="ui-card purchase-import-card purchase-import-upload-card" aria-labelledby="{{ $inputId }}-title">
    <div class="purchase-entry-heading">
        <div class="purchase-entry-heading-main">
            <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="upload" /></span>
            <div><h2 id="{{ $inputId }}-title">Upload Excel or CSV</h2></div>
        </div>
        <span class="purchase-entry-item-count">Max 10 MB · 5,000 rows</span>
    </div>

    <form class="purchase-import-form" method="POST" action="{{ $action }}" enctype="multipart/form-data">
        @csrf
        <label class="purchase-import-dropzone @error($fieldName) has-error @enderror" for="{{ $inputId }}" data-import-dropzone>
            <input
                class="purchase-import-file-input"
                id="{{ $inputId }}"
                type="file"
                name="{{ $fieldName }}"
                accept=".xlsx,.csv,text/csv"
                required
                data-import-input
            >
            <span class="purchase-import-dropzone-icon" aria-hidden="true"><x-icon name="upload" /></span>
            <strong class="purchase-import-dropzone-title" data-import-filename>Drag and drop an Excel (.xlsx) or CSV file here, or click to browse</strong>
            <span class="purchase-import-dropzone-meta">{{ $hint }}</span>
        </label>
        @error($fieldName)
            <p class="ui-error">{{ $message }}</p>
        @enderror

        <div class="purchase-import-actions">
            <a class="ui-btn ui-btn-ghost" href="{{ $cancelUrl }}">Cancel</a>
            <button class="ui-btn ui-btn-primary" type="submit">
                Preview file <x-icon name="arrow-right" />
            </button>
        </div>
    </form>
</section>

<script>
(() => {
    const dropzone = document.querySelector('[data-import-dropzone]');
    const input = document.querySelector('[data-import-input]');
    const label = document.querySelector('[data-import-filename]');
    if (!dropzone || !input || !label) return;

    const defaultText = label.textContent;
    const updateName = () => {
        const file = input.files?.[0];
        label.textContent = file ? file.name : defaultText;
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
