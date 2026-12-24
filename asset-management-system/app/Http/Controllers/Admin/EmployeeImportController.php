<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\EmployeeAccountCredentials;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use App\Support\EmployeeSpreadsheetReader;
use App\Support\InitialEmployeePassword;
use App\Support\MyanmarPhoneNumber;
use App\Support\XlsxTemplateBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bulk employee import with upload preview, row-level validation, auto-normalization,
 * and duplicate detection (employee_code, email, phone).
 *
 * Policy: PARTIAL IMPORT — valid rows are created and invalid/duplicate rows are skipped
 * with a per-row error report.
 */
class EmployeeImportController extends Controller
{
    private const DIRECTORY = 'employee-imports';

    public function index(Request $request, EmployeeSpreadsheetReader $reader): View
    {
        $token = $request->query('token');
        $preview = null;

        if (is_string($token) && Str::isUuid($token)) {
            $staged = $this->staged($request, $token);
            if ($staged && Storage::disk('local')->exists($staged['path'])) {
                try {
                    $file = new UploadedFile(
                        Storage::disk('local')->path($staged['path']),
                        $staged['original_name'] ?? basename($staged['path']),
                        null,
                        null,
                        true,
                    );
                    $rows = $reader->rows($file);
                    $preview = $this->parseRows($rows);
                } catch (RuntimeException $exception) {
                    $preview = ['rows' => [], 'fileErrors' => [$exception->getMessage()]];
                }
            }
        }

        return view('admin.employees-import', compact('preview', 'token'));
    }

    public function preview(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'employee_file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'extensions:csv,xlsx', 'max:10240'],
        ]);

        $token = (string) Str::uuid();
        $extension = strtolower($validated['employee_file']->getClientOriginalExtension() ?: 'csv');
        $path = Storage::disk('local')->putFileAs(self::DIRECTORY, $validated['employee_file'], $token.'.'.$extension);
        abort_unless(is_string($path), 500, 'The file could not be stored for preview.');

        $request->session()->put('employee_csv_imports.'.$token, [
            'path' => $path,
            'original_name' => $validated['employee_file']->getClientOriginalName(),
            'user_id' => $request->user()->id,
        ]);

        return to_route('admin.users.import.index', ['token' => $token]);
    }

    public function confirm(Request $request, EmployeeSpreadsheetReader $reader): RedirectResponse
    {
        $validated = $request->validate(['token' => ['required', 'uuid']]);
        $token = $validated['token'];
        $staged = $this->staged($request, $token);
        abort_unless($staged && Storage::disk('local')->exists($staged['path']), 404);

        try {
            $file = new UploadedFile(
                Storage::disk('local')->path($staged['path']),
                $staged['original_name'] ?? basename($staged['path']),
                null,
                null,
                true,
            );
            $rows = $reader->rows($file);
        } catch (RuntimeException $exception) {
            return to_route('admin.users.import.index', ['token' => $token])
                ->withErrors(['employee_file' => $exception->getMessage()]);
        }

        $parsed = $this->parseRows($rows);
        if ($parsed['fileErrors'] !== []) {
            return to_route('admin.users.import.index', ['token' => $token])
                ->withErrors(['employee_file' => implode(' ', $parsed['fileErrors'])]);
        }

        $result = $this->persistValidRows($parsed);
        Storage::disk('local')->delete($staged['path']);
        $request->session()->forget('employee_csv_imports.'.$token);

        return to_route('admin.users')
            ->with('status', "Import finished: {$result['total']} employees processed, {$result['created']} accounts created, {$result['failed']} failed.")
            ->with('import_failures', $result['errors']);
    }

    public function import(Request $request, EmployeeSpreadsheetReader $reader): RedirectResponse
    {
        $validated = $request->validate([
            'employee_file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'extensions:csv,xlsx', 'max:10240'],
        ]);

        try {
            $rows = $reader->rows($validated['employee_file']);
        } catch (RuntimeException $exception) {
            return back()
                ->withInput(['_dialog' => 'import-employees', '_form_modal' => '1'])
                ->withErrors(['employee_file' => $exception->getMessage()]);
        }

        $parsed = $this->parseRows($rows);
        if ($parsed['fileErrors'] !== []) {
            return back()
                ->withInput(['_dialog' => 'import-employees', '_form_modal' => '1'])
                ->withErrors(['employee_file' => implode(' ', $parsed['fileErrors'])]);
        }

        $result = $this->persistValidRows($parsed);

        return to_route('admin.users')
            ->with('status', "Import finished: {$result['total']} employees processed, {$result['created']} accounts created, {$result['failed']} failed.")
            ->with('import_failures', $result['errors']);
    }

    public function template(): StreamedResponse
    {
        $departments = Department::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $jobTitles = JobTitle::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $roles = Role::query()->orderBy('name')->get(['name', 'slug']);

        $sampleDepartment = $departments[0] ?? '';
        $sampleJobTitle = $jobTitles[0] ?? '';

        return XlsxTemplateBuilder::download(
            filename: 'employee-import-template.xlsx',
            dataSheetName: 'Employees',
            headers: ['employee_code', 'full_name', 'email', 'phone', 'department', 'job_title', 'role'],
            sampleRows: [
                ['EMP-0001', 'Aye Min', 'aye.min@gmail.com', '+959785671086', $sampleDepartment, $sampleJobTitle, 'Employee'],
            ],
            guideTitle: 'Employee Import — Format Guide & Validation Rules',
            columnGuide: [
                ['column' => 'employee_code', 'required' => 'Required', 'format' => 'Auto-trimmed & converted to UPPERCASE. Unique, 2–50 chars (A–Z, 0–9, -, _).', 'example' => 'EMP-0001'],
                ['column' => 'full_name', 'required' => 'Required', 'format' => 'Employee full name (matches Add Employee form). Letters required, max 255 chars. Cannot start with = or @.', 'example' => 'Aye Min'],
                ['column' => 'email', 'required' => 'Required', 'format' => 'Auto-trimmed & converted to lowercase valid Gmail address (@gmail.com). Used for login & credentials email.', 'example' => 'aye.min@gmail.com'],
                ['column' => 'phone', 'required' => 'Optional', 'format' => 'Unique Myanmar mobile number (09... or +959..., 9–11 digits). Keep cell as Text.', 'example' => '+959785671086'],
                ['column' => 'department', 'required' => 'Optional', 'format' => 'Matched case-insensitively against active Departments listed below.', 'example' => $sampleDepartment ?: 'Finance'],
                ['column' => 'job_title', 'required' => 'Optional', 'format' => 'Matched case-insensitively against active Job Titles listed below.', 'example' => $sampleJobTitle ?: 'Accountant'],
                ['column' => 'role', 'required' => 'Optional', 'format' => 'Matched case-insensitively by Role name or slug listed below. Defaults to Employee if left blank.', 'example' => 'Employee'],
            ],
            referenceLists: [
                'Active Departments' => $departments,
                'Active Job Titles' => $jobTitles,
                'Available Roles (Name / slug)' => $roles->map(fn (Role $r) => "{$r->name} ({$r->slug})")->all(),
            ],
        );
    }

    /**
     * Validate and auto-normalize parsed employee rows for preview or import.
     *
     * @param  list<array<string, string|int>>  $rows
     * @return array{
     *     rows: list<array{
     *         number: int,
     *         values: array<string, mixed>,
     *         prepared: ?array<string, mixed>,
     *         errors: list<string>,
     *         duplicate: bool
     *     }>,
     *     fileErrors: list<string>
     * }
     */
    private function parseRows(array $rows): array
    {
        $employeeRole = Role::query()->where('slug', User::ROLE_EMPLOYEE)->first();
        if (! $employeeRole) {
            return ['rows' => [], 'fileErrors' => ['The Employee role is missing. Run the role seeder before importing.']];
        }

        $allRoles = Role::query()->get();
        $rolesByLower = [];
        foreach ($allRoles as $role) {
            $rolesByLower[mb_strtolower($role->slug)] = $role;
            $rolesByLower[mb_strtolower(trim($role->name))] = $role;
        }

        $departmentsByLower = Department::query()
            ->where('is_active', true)
            ->get()
            ->keyBy(fn (Department $department) => mb_strtolower(trim($department->name)));

        $jobTitlesByNormalized = JobTitle::query()
            ->where('is_active', true)
            ->get()
            ->keyBy(fn (JobTitle $jobTitle) => $jobTitle->normalized_name);

        $seenCodes = [];
        $seenEmails = [];
        $seenPhones = [];
        $parsedRows = [];

        foreach ($rows as $index => $row) {
            $line = (int) ($row['_row_number'] ?? ($index + 2));
            $rowErrors = [];
            $isDuplicate = false;

            $code = mb_strtoupper(trim((string) ($row['employee_code'] ?? '')));
            $usingFullName = array_key_exists('full_name', $row) || array_key_exists('name', $row);
            $fullName = trim(preg_replace('/\s+/u', ' ', (string) ($row['full_name'] ?? $row['name'] ?? '')) ?? '');
            $firstName = trim(preg_replace('/\s+/u', ' ', (string) ($row['first_name'] ?? '')) ?? '');
            $lastName = trim(preg_replace('/\s+/u', ' ', (string) ($row['last_name'] ?? '')) ?? '');
            $email = mb_strtolower(trim((string) ($row['email'] ?? '')));
            $phoneInput = trim((string) ($row['phone'] ?? ''));
            $phone = $phoneInput === '' ? null : (MyanmarPhoneNumber::normalize($phoneInput) ?? $phoneInput);
            $departmentRaw = trim(preg_replace('/\s+/u', ' ', (string) ($row['department'] ?? '')) ?? '');
            $department = $departmentRaw === '' ? null : $departmentsByLower->get(mb_strtolower($departmentRaw));
            $jobTitleRaw = trim(preg_replace('/\s+/u', ' ', (string) ($row['job_title'] ?? '')) ?? '');
            $jobTitle = $jobTitleRaw === '' ? null : $jobTitlesByNormalized->get(JobTitle::normalize($jobTitleRaw));
            $roleRaw = trim(preg_replace('/\s+/u', ' ', (string) ($row['role'] ?? '')) ?? '');
            $assignedRole = $roleRaw === '' ? $employeeRole : ($rolesByLower[mb_strtolower($roleRaw)] ?? null);

            if ($code === '' || mb_strlen($code) > 50 || ! preg_match('/^[A-Z0-9][A-Z0-9_-]{1,49}$/', $code)) {
                $rowErrors[] = 'employee_code must be 2–50 characters using letters, numbers, hyphens, or underscores (e.g. EMP-0001).';
            }

            if ($usingFullName) {
                if ($fullName === '' || mb_strlen($fullName) > 255 || ! preg_match('/\p{L}/u', $fullName) || preg_match('/^[=@]/', $fullName)) {
                    $rowErrors[] = "full_name is required, must include letters, and cannot start with '=' or '@'.";
                } else {
                    $nameParts = preg_split('/\s+/u', $fullName, 2) ?: [];
                    $firstName = $nameParts[0] ?? $fullName;
                    $lastName = $nameParts[1] ?? '';
                }
            } else {
                if ($firstName === '' || mb_strlen($firstName) > 255 || ! preg_match('/\p{L}/u', $firstName) || preg_match('/^[=@]/', $firstName)) {
                    $rowErrors[] = "first_name is required, must include letters, and cannot start with '=' or '@'.";
                }
                if ($lastName === '' || mb_strlen($lastName) > 255 || ! preg_match('/\p{L}/u', $lastName) || preg_match('/^[=@]/', $lastName)) {
                    $rowErrors[] = "last_name is required, must include letters, and cannot start with '=' or '@'.";
                }
                if (mb_strlen(trim($firstName.' '.$lastName)) > 255) {
                    $rowErrors[] = 'first_name and last_name together must be under 256 characters.';
                }
            }

            if ($jobTitleRaw !== '' && ! $jobTitle) {
                $rowErrors[] = "job_title '{$jobTitleRaw}' was not found in active Job Titles master data.";
            }
            if ($roleRaw !== '' && ! $assignedRole) {
                $rowErrors[] = "role '{$roleRaw}' is not a valid user role permission.";
            }
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_ends_with($email, '@gmail.com')) {
                $rowErrors[] = 'email must be a valid Gmail address.';
            }
            if ($phone !== null && ! preg_match('/^\+959[2-9]\d{6,8}$/', $phone)) {
                $rowErrors[] = 'phone must be a valid Myanmar mobile number.';
            }
            if ($departmentRaw !== '' && ! $department) {
                $rowErrors[] = "department '{$departmentRaw}' was not found or is inactive.";
            }

            if ($code !== '') {
                $codeKey = mb_strtolower($code);
                if (isset($seenCodes[$codeKey]) || Employee::query()->whereRaw('LOWER(employee_code) = ?', [$codeKey])->exists()) {
                    $rowErrors[] = "employee_code '{$code}' already exists.";
                    $isDuplicate = true;
                }
                $seenCodes[$codeKey] = true;
            }
            if ($email !== '') {
                $emailKey = mb_strtolower($email);
                if (isset($seenEmails[$emailKey]) || User::query()->whereRaw('LOWER(email) = ?', [$emailKey])->exists() || Employee::query()->whereRaw('LOWER(email) = ?', [$emailKey])->exists()) {
                    $rowErrors[] = "email '{$email}' already exists.";
                    $isDuplicate = true;
                }
                $seenEmails[$emailKey] = true;
            }
            if ($phone !== null) {
                if (isset($seenPhones[$phone]) || User::query()->where('phone', $phone)->exists() || Employee::query()->where('phone', $phone)->exists()) {
                    $rowErrors[] = "phone '{$phone}' already exists.";
                    $isDuplicate = true;
                }
                $seenPhones[$phone] = true;
            }

            $displayName = trim($firstName.' '.$lastName);
            $parsedRows[] = [
                'number' => $line,
                'values' => [
                    'employee_code' => $code ?: '—',
                    'full_name' => $displayName ?: ($fullName ?: '—'),
                    'email' => $email ?: '—',
                    'phone' => $phone ?? '—',
                    'department' => $department?->name ?? ($departmentRaw ?: '—'),
                    'job_title' => $jobTitle?->name ?? ($jobTitleRaw ?: '—'),
                    'role' => $assignedRole?->name ?? ($roleRaw ?: 'Employee'),
                ],
                'prepared' => $rowErrors === []
                    ? compact('line', 'code', 'firstName', 'lastName', 'email', 'phone', 'department', 'jobTitle', 'assignedRole')
                    : null,
                'errors' => $rowErrors,
                'duplicate' => $isDuplicate,
            ];
        }

        return ['rows' => $parsedRows, 'fileErrors' => []];
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, fileErrors: list<string>}  $parsed
     * @return array{total: int, created: int, failed: int, errors: list<string>}
     */
    private function persistValidRows(array $parsed): array
    {
        $errors = [];
        $prepared = [];

        foreach ($parsed['rows'] as $row) {
            foreach ($row['errors'] as $message) {
                $errors[] = "Row {$row['number']}: {$message}";
            }
            if ($row['prepared'] !== null) {
                $prepared[] = $row['prepared'];
            }
        }

        $mailer = (string) config('mail.default');
        if (! $this->canEmailInitialCredentials($mailer)) {
            foreach ($prepared as $employee) {
                $errors[] = "Row {$employee['line']}: no safe email delivery transport is configured; no account was created.";
            }
            $prepared = [];
        }

        $created = 0;
        foreach ($prepared as $employee) {
            $password = InitialEmployeePassword::generate();

            try {
                DB::transaction(function () use ($employee, $password, $mailer): void {
                    $name = trim($employee['firstName'].' '.$employee['lastName']);
                    $user = User::query()->create([
                        'name' => $name,
                        'email' => $employee['email'],
                        'phone' => $employee['phone'],
                        'password' => $password,
                        'role_id' => $employee['assignedRole']->id,
                        'is_active' => true,
                        'must_change_password' => true,
                    ]);
                    Employee::query()->create([
                        'user_id' => $user->id,
                        'department_id' => $employee['department']?->id,
                        'job_title_id' => $employee['jobTitle']?->id,
                        'employee_code' => $employee['code'],
                        'first_name' => $employee['firstName'],
                        'last_name' => $employee['lastName'],
                        'email' => $employee['email'],
                        'phone' => $employee['phone'],
                        'job_title' => $employee['jobTitle']?->name,
                        'employment_status' => 'active',
                    ]);
                    Mail::mailer($mailer)->to($employee['email'], $name)->send(new EmployeeAccountCredentials(
                        employeeName: $name,
                        email: $employee['email'],
                        defaultPassword: $password,
                        loginUrl: route('login'),
                    ));
                });
                $created++;
            } catch (\Throwable) {
                $errors[] = "Row {$employee['line']}: credentials could not be emailed to {$employee['email']}; no account was created.";
            }
        }

        $total = count($parsed['rows']);

        return [
            'total' => $total,
            'created' => $created,
            'failed' => $total - $created,
            'errors' => $errors,
        ];
    }

    /** @return array{path: string, original_name?: string, user_id: int}|null */
    private function staged(Request $request, string $token): ?array
    {
        $staged = $request->session()->get('employee_csv_imports.'.$token);

        return is_array($staged) && (int) ($staged['user_id'] ?? 0) === $request->user()->id ? $staged : null;
    }

    private function canEmailInitialCredentials(string $mailer, array $visited = []): bool
    {
        if (isset($visited[$mailer])) {
            return false;
        }
        $visited[$mailer] = true;
        $config = config("mail.mailers.{$mailer}");
        $transport = $config['transport'] ?? null;

        if (in_array($transport, ['log', 'array'], true)) {
            return false;
        }
        if ($transport === 'smtp'
            && ! in_array(strtolower((string) ($config['scheme'] ?? '')), ['tls', 'smtps', 'ssl'], true)
            && ! in_array((int) ($config['port'] ?? 0), [465, 587], true)) {
            return false;
        }
        if ($transport === 'failover') {
            $mailers = $config['mailers'] ?? [];

            return $mailers !== [] && collect($mailers)->every(fn (string $child) => $this->canEmailInitialCredentials($child, $visited));
        }

        return is_string($transport) && $transport !== '';
    }
}
