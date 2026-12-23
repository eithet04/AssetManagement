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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeImportController extends Controller
{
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

        $employeeRole = Role::query()->where('slug', User::ROLE_EMPLOYEE)->first();
        if (! $employeeRole) {
            return back()
                ->withInput(['_dialog' => 'import-employees', '_form_modal' => '1'])
                ->withErrors(['employee_file' => 'The Employee role is missing. Run the role seeder before importing.']);
        }

        $allRoles = Role::query()->get();
        $rolesExact = [];
        $rolesLower = [];
        foreach ($allRoles as $role) {
            $rolesExact[$role->slug] = $role;
            $rolesExact[trim($role->name)] = $role;
            $rolesLower[mb_strtolower($role->slug)] = $role->name;
            $rolesLower[mb_strtolower(trim($role->name))] = $role->name;
        }

        $activeDepartments = Department::query()->where('is_active', true)->get();
        $departmentsExact = $activeDepartments->keyBy(fn (Department $d) => trim($d->name));
        $departmentsLower = $activeDepartments->mapWithKeys(fn (Department $d) => [mb_strtolower(trim($d->name)) => trim($d->name)]);

        $activeJobTitles = JobTitle::query()->where('is_active', true)->get();
        $jobTitlesExact = $activeJobTitles->keyBy(fn (JobTitle $t) => trim($t->name));
        $jobTitlesLower = $activeJobTitles->mapWithKeys(fn (JobTitle $t) => [$t->normalized_name => trim($t->name)]);

        $errors = [];
        $seenCodes = [];
        $seenEmails = [];
        $seenPhones = [];
        $prepared = [];

        foreach ($rows as $index => $row) {
            $line = (int) ($row['_row_number'] ?? ($index + 2));
            $errorsBeforeRow = count($errors);
            $code = trim((string) ($row['employee_code'] ?? ''));
            $usingFullName = array_key_exists('full_name', $row) || array_key_exists('name', $row);
            $fullName = trim(preg_replace('/\s+/u', ' ', (string) ($row['full_name'] ?? $row['name'] ?? '')) ?? '');
            $firstName = trim(preg_replace('/\s+/u', ' ', (string) ($row['first_name'] ?? '')) ?? '');
            $lastName = trim(preg_replace('/\s+/u', ' ', (string) ($row['last_name'] ?? '')) ?? '');
            $email = trim((string) ($row['email'] ?? ''));
            $phoneInput = trim((string) ($row['phone'] ?? ''));
            $phone = $phoneInput === '' ? null : (MyanmarPhoneNumber::normalize($phoneInput) ?? $phoneInput);
            $departmentRaw = trim((string) ($row['department'] ?? ''));
            $department = $departmentRaw === '' ? null : $departmentsExact->get($departmentRaw);
            $jobTitleRaw = trim(preg_replace('/\s+/u', ' ', (string) ($row['job_title'] ?? '')) ?? '');
            $jobTitle = $jobTitleRaw === '' ? null : $jobTitlesExact->get($jobTitleRaw);
            $roleRaw = trim((string) ($row['role'] ?? ''));
            $assignedRole = $roleRaw === '' ? $employeeRole : ($rolesExact[$roleRaw] ?? null);

            if ($code === '' || mb_strlen($code) > 50 || ! preg_match('/^[A-Z0-9][A-Z0-9_-]{1,49}$/', $code)) {
                $errors[] = "Row {$line}: employee_code must be 2–50 characters using UPPERCASE letters, numbers, hyphens, or underscores (e.g. EMP-0001).";
            }

            if ($usingFullName) {
                if ($fullName === '' || mb_strlen($fullName) > 255 || ! preg_match('/\p{L}/u', $fullName) || preg_match('/^[=@]/', $fullName)) {
                    $errors[] = "Row {$line}: full_name is required, must include letters, and cannot start with '=' or '@'.";
                } else {
                    $nameParts = preg_split('/\s+/u', $fullName, 2) ?: [];
                    $firstName = $nameParts[0] ?? $fullName;
                    $lastName = $nameParts[1] ?? '';
                }
            } else {
                if ($firstName === '' || mb_strlen($firstName) > 255 || ! preg_match('/\p{L}/u', $firstName) || preg_match('/^[=@]/', $firstName)) {
                    $errors[] = "Row {$line}: first_name is required, must include letters, and cannot start with '=' or '@'.";
                }
                if ($lastName === '' || mb_strlen($lastName) > 255 || ! preg_match('/\p{L}/u', $lastName) || preg_match('/^[=@]/', $lastName)) {
                    $errors[] = "Row {$line}: last_name is required, must include letters, and cannot start with '=' or '@'.";
                }
                if (mb_strlen(trim($firstName.' '.$lastName)) > 255) {
                    $errors[] = "Row {$line}: first_name and last_name together must be under 256 characters.";
                }
            }

            if ($jobTitleRaw !== '' && ! $jobTitle) {
                $suggestion = $jobTitlesLower->get(JobTitle::normalize($jobTitleRaw));
                $errors[] = $suggestion
                    ? "Row {$line}: job_title '{$jobTitleRaw}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                    : "Row {$line}: job_title '{$jobTitleRaw}' was not found in active Job Titles master data.";
            }
            if ($roleRaw !== '' && ! $assignedRole) {
                $suggestion = $rolesLower[mb_strtolower($roleRaw)] ?? null;
                $errors[] = $suggestion
                    ? "Row {$line}: role '{$roleRaw}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                    : "Row {$line}: role '{$roleRaw}' is not a valid user role permission.";
            }
            if ($email !== mb_strtolower($email)) {
                $errors[] = "Row {$line}: email '{$email}' must use lowercase letters only (e.g. ".mb_strtolower($email).').';
            } elseif (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_ends_with($email, '@gmail.com')) {
                $errors[] = "Row {$line}: email must be a valid lowercase Gmail address.";
            }
            if ($phone !== null && ! preg_match('/^\+959[2-9]\d{6,8}$/', $phone)) {
                $errors[] = "Row {$line}: phone must be a valid Myanmar mobile number.";
            }
            if ($departmentRaw !== '' && ! $department) {
                $suggestion = $departmentsLower->get(mb_strtolower($departmentRaw));
                $errors[] = $suggestion
                    ? "Row {$line}: department '{$departmentRaw}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                    : "Row {$line}: department '{$departmentRaw}' was not found or is inactive.";
            }

            if ($code !== '') {
                $codeKey = mb_strtolower($code);
                if (isset($seenCodes[$codeKey]) || Employee::query()->whereRaw('LOWER(employee_code) = ?', [$codeKey])->exists()) {
                    $errors[] = "Row {$line}: employee_code '{$code}' already exists.";
                }
                $seenCodes[$codeKey] = true;
            }
            if ($email !== '') {
                $emailKey = mb_strtolower($email);
                if (isset($seenEmails[$emailKey]) || User::query()->whereRaw('LOWER(email) = ?', [$emailKey])->exists() || Employee::query()->whereRaw('LOWER(email) = ?', [$emailKey])->exists()) {
                    $errors[] = "Row {$line}: email '{$email}' already exists.";
                }
                $seenEmails[$emailKey] = true;
            }
            if ($phone !== null) {
                if (isset($seenPhones[$phone]) || User::query()->where('phone', $phone)->exists() || Employee::query()->where('phone', $phone)->exists()) {
                    $errors[] = "Row {$line}: phone '{$phone}' already exists.";
                }
                $seenPhones[$phone] = true;
            }

            if (count($errors) === $errorsBeforeRow) {
                $prepared[] = compact('line', 'code', 'firstName', 'lastName', 'email', 'phone', 'department', 'jobTitle', 'assignedRole');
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

        $total = count($rows);
        $failed = $total - $created;

        return to_route('admin.users')
            ->with('status', "Import finished: {$total} employees processed, {$created} accounts created, {$failed} failed.")
            ->with('import_failures', $errors);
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
                ['column' => 'employee_code', 'required' => 'Required', 'format' => 'Case-sensitive UPPERCASE. Unique, 2–50 chars (A–Z, 0–9, -, _).', 'example' => 'EMP-0001'],
                ['column' => 'full_name', 'required' => 'Required', 'format' => 'Employee full name (matches Add Employee form). Letters required, max 255 chars. Cannot start with = or @.', 'example' => 'Aye Min'],
                ['column' => 'email', 'required' => 'Required', 'format' => 'Case-sensitive lowercase valid Gmail address (@gmail.com). Used for login & credentials email.', 'example' => 'aye.min@gmail.com'],
                ['column' => 'phone', 'required' => 'Optional', 'format' => 'Unique Myanmar mobile number (09... or +959..., 9–11 digits). Keep cell as Text.', 'example' => '+959785671086'],
                ['column' => 'department', 'required' => 'Optional', 'format' => 'Case-sensitive! Must match exact capitalization of an active Department listed below.', 'example' => $sampleDepartment ?: 'Finance'],
                ['column' => 'job_title', 'required' => 'Optional', 'format' => 'Case-sensitive! Must match exact capitalization of an active Job Title listed below.', 'example' => $sampleJobTitle ?: 'Accountant'],
                ['column' => 'role', 'required' => 'Optional', 'format' => 'Case-sensitive! Exact Role name or slug listed below. Defaults to Employee if left blank.', 'example' => 'Employee'],
            ],
            referenceLists: [
                'Active Departments' => $departments,
                'Active Job Titles' => $jobTitles,
                'Available Roles (Name / slug)' => $roles->map(fn (Role $r) => "{$r->name} ({$r->slug})")->all(),
            ],
        );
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
