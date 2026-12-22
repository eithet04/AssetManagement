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
            'employee_file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:10240'],
        ]);

        try {
            $rows = $reader->rows($validated['employee_file']);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['employee_file' => $exception->getMessage()]);
        }

        $employeeRole = Role::query()->where('slug', User::ROLE_EMPLOYEE)->first();
        if (! $employeeRole) {
            return back()->withErrors(['employee_file' => 'The Employee role is missing. Run the role seeder before importing.']);
        }

        $rolesByKey = Role::query()->get()->reduce(function (array $carry, Role $role): array {
            $carry[mb_strtolower($role->slug)] = $role;
            $carry[mb_strtolower(trim($role->name))] = $role;

            return $carry;
        }, []);
        $departments = Department::query()->where('is_active', true)->get()
            ->keyBy(fn (Department $department) => mb_strtolower(trim($department->name)));
        $jobTitles = JobTitle::query()->where('is_active', true)->get()
            ->keyBy(fn (JobTitle $title) => $title->normalized_name);

        $errors = [];
        $seenCodes = [];
        $seenEmails = [];
        $seenPhones = [];
        $prepared = [];

        foreach ($rows as $index => $row) {
            $line = $index + 2;
            $errorsBeforeRow = count($errors);
            $code = mb_strtoupper(trim($row['employee_code'] ?? ''));
            $firstName = trim(preg_replace('/\s+/u', ' ', (string) ($row['first_name'] ?? '')) ?? '');
            $lastName = trim(preg_replace('/\s+/u', ' ', (string) ($row['last_name'] ?? '')) ?? '');
            $email = mb_strtolower(trim($row['email'] ?? ''));
            $phoneInput = trim($row['phone'] ?? '');
            $phone = $phoneInput === '' ? null : (MyanmarPhoneNumber::normalize($phoneInput) ?? $phoneInput);
            $departmentRaw = trim($row['department'] ?? '');
            $department = $departmentRaw === '' ? null : $departments->get(mb_strtolower($departmentRaw));
            $jobTitleRaw = trim(preg_replace('/\s+/u', ' ', (string) ($row['job_title'] ?? '')) ?? '');
            $jobTitle = $jobTitleRaw === '' ? null : $jobTitles->get(JobTitle::normalize($jobTitleRaw));
            $roleRaw = trim($row['role'] ?? '');
            $assignedRole = $roleRaw === '' ? $employeeRole : ($rolesByKey[mb_strtolower($roleRaw)] ?? null);

            if ($code === '' || mb_strlen($code) > 50 || ! preg_match('/^[A-Z0-9][A-Z0-9_-]{1,49}$/', $code)) {
                $errors[] = "Row {$line}: employee_code must be 2–50 characters using letters, numbers, hyphens, or underscores.";
            }
            if ($firstName === '' || mb_strlen($firstName) > 255 || ! preg_match('/\p{L}/u', $firstName) || preg_match('/^[=@]/', $firstName)) {
                $errors[] = "Row {$line}: first_name is required, must include letters, and cannot start with '=' or '@'.";
            }
            if ($lastName === '' || mb_strlen($lastName) > 255 || ! preg_match('/\p{L}/u', $lastName) || preg_match('/^[=@]/', $lastName)) {
                $errors[] = "Row {$line}: last_name is required, must include letters, and cannot start with '=' or '@'.";
            }
            if (mb_strlen(trim($firstName.' '.$lastName)) > 255) {
                $errors[] = "Row {$line}: first_name and last_name together must be under 256 characters.";
            }
            if ($jobTitleRaw !== '' && ! $jobTitle) {
                $errors[] = "Row {$line}: job_title '{$jobTitleRaw}' was not found in active Job Titles master data.";
            }
            if ($roleRaw !== '' && ! $assignedRole) {
                $errors[] = "Row {$line}: role '{$roleRaw}' is not a valid user role permission.";
            }
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_ends_with($email, '@gmail.com')) {
                $errors[] = "Row {$line}: email must be a valid Gmail address.";
            }
            if ($phone !== null && ! preg_match('/^\+959[2-9]\d{6,8}$/', $phone)) {
                $errors[] = "Row {$line}: phone must be a valid Myanmar mobile number.";
            }
            if ($departmentRaw !== '' && ! $department) {
                $errors[] = "Row {$line}: department '{$departmentRaw}' was not found or is inactive.";
            }

            if ($code !== '') {
                if (isset($seenCodes[$code]) || Employee::query()->where('employee_code', $code)->exists()) {
                    $errors[] = "Row {$line}: employee_code '{$code}' already exists.";
                }
                $seenCodes[$code] = true;
            }
            if ($email !== '') {
                if (isset($seenEmails[$email]) || User::query()->where('email', $email)->exists() || Employee::query()->where('email', $email)->exists()) {
                    $errors[] = "Row {$line}: email '{$email}' already exists.";
                }
                $seenEmails[$email] = true;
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
        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['employee_code', 'first_name', 'last_name', 'email', 'phone', 'department', 'job_title', 'role']);
            fputcsv($output, ['EMP-0001', 'Aye', 'Min', 'aye.min@gmail.com', '', 'Finance', 'Accountant', 'employee']);
            fclose($output);
        }, 'employee-import-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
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
