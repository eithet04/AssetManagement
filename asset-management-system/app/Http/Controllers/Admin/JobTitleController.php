<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\JobTitle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class JobTitleController extends Controller
{
    public function index(): View
    {
        return view('admin.management', [
            'section' => 'job-titles',
            'pageTitle' => 'Job titles',
            'jobTitles' => JobTitle::query()->withCount('employees')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        [$name, $normalized] = $this->validateUniqueName($validated['name']);

        JobTitle::query()->create([
            'name' => $name,
            'normalized_name' => $normalized,
            'description' => $validated['description'] ?? null,
            'is_active' => true,
        ]);

        return to_route('admin.job-titles')->with('status', 'Job title created.');
    }

    public function update(Request $request, JobTitle $jobTitle): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'is_active' => ['required', 'boolean'],
        ]);

        [$name, $normalized] = $this->validateUniqueName($validated['name'], $jobTitle);

        DB::transaction(function () use ($jobTitle, $name, $normalized, $validated): void {
            $jobTitle->update([
                'name' => $name,
                'normalized_name' => $normalized,
                'description' => $validated['description'] ?? null,
                'is_active' => (bool) $validated['is_active'],
            ]);
            Employee::query()->where('job_title_id', $jobTitle->id)->update(['job_title' => $name]);
        });

        return to_route('admin.job-titles')->with('status', 'Job title updated.');
    }

    public function destroy(JobTitle $jobTitle): RedirectResponse
    {
        $jobTitle->update(['is_active' => false]);

        return to_route('admin.job-titles')
            ->with('status', 'Job title deactivated. Existing employee records were retained.');
    }

    /** @return array{0: string, 1: string} */
    private function validateUniqueName(string $rawName, ?JobTitle $ignore = null): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $rawName) ?? '');
        $normalized = JobTitle::normalize($name);

        if ($normalized === '') {
            throw ValidationException::withMessages(['name' => 'Enter a job title name.']);
        }

        $exists = JobTitle::query()
            ->where('normalized_name', $normalized)
            ->when($ignore, fn ($query) => $query->where('id', '!=', $ignore->id))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['name' => 'This job title already exists.']);
        }

        return [$name, $normalized];
    }
}
