<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\MasterData\SaveJobTitleRequest;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class JobTitleController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function index(): View
    {
        return view('admin.management', [
            'section' => 'job-titles',
            'pageTitle' => 'Job titles',
            'jobTitles' => JobTitle::query()->withCount('employees')->orderBy('name')->get(),
        ]);
    }

    public function store(SaveJobTitleRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        [$name, $normalized] = $this->masterData->ensureUniqueNormalizedName(
            JobTitle::class,
            $validated['name'],
            'Enter a job title name.',
            'This job title already exists.',
        );

        JobTitle::query()->create([
            'name' => $name,
            'normalized_name' => $normalized,
            'description' => $validated['description'] ?? null,
            'is_active' => true,
        ]);

        return to_route('admin.job-titles')->with('status', 'Job title created.');
    }

    public function update(SaveJobTitleRequest $request, JobTitle $jobTitle): RedirectResponse
    {
        $validated = $request->validated();
        [$name, $normalized] = $this->masterData->ensureUniqueNormalizedName(
            JobTitle::class,
            $validated['name'],
            'Enter a job title name.',
            'This job title already exists.',
            $jobTitle->id,
        );

        DB::transaction(function () use ($jobTitle, $name, $normalized, $validated): void {
            if ($jobTitle->is_active && ! (bool) $validated['is_active']) {
                $this->masterData->assertCanDeactivate(RecordDeletionGuard::jobTitleBlockingReason($jobTitle));
            }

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
        $this->masterData->assertCanDeactivate(RecordDeletionGuard::jobTitleBlockingReason($jobTitle));
        $jobTitle->update(['is_active' => false]);

        return to_route('admin.job-titles')->with('status', 'Job title deactivated.');
    }
}
