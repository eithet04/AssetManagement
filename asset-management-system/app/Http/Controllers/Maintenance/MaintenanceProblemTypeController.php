<?php

namespace App\Http\Controllers\Maintenance;

use App\Http\Controllers\Controller;
use App\Models\MaintenanceProblemType;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Manages industry-agnostic maintenance problem types (e.g. Hardware, Calibration, Electrical).
 */
class MaintenanceProblemTypeController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeManage($request);
        $search = trim((string) $request->query('q', ''));
        $status = $request->query('status', 'all');
        abort_unless(in_array($status, ['all', 'active', 'inactive'], true), 404);

        return view('operations.problem-types', [
            'problemTypes' => MaintenanceProblemType::query()
                ->withCount('maintenanceRecords')
                ->when($search !== '', fn ($q) => $q->where('normalized_name', 'like', '%'.MaintenanceProblemType::normalize($search).'%'))
                ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
                ->orderBy('name')
                ->paginate(20)
                ->withQueryString(),
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $this->validated($request);
        $data['code'] = $this->uniqueCodeFor($data['name']);
        MaintenanceProblemType::query()->create($data);

        return to_route('operations.problem-types')->with('status', 'Problem type created.');
    }

    public function update(Request $request, MaintenanceProblemType $problemType): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $data = $this->validated($request, $problemType);
        $problemType->update($data);

        return to_route('operations.problem-types')->with('status', 'Problem type updated.');
    }

    public function toggle(Request $request, MaintenanceProblemType $problemType): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $problemType->update(['is_active' => ! $problemType->is_active]);

        return to_route('operations.problem-types')->with(
            'status',
            $problemType->is_active ? 'Problem type activated.' : 'Problem type deactivated.',
        );
    }

    /**
     * @return array{name: string, normalized_name: string, description: string|null, is_active: bool}
     */
    private function validated(Request $request, ?MaintenanceProblemType $ignore = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'is_active' => ['required', 'boolean'],
        ]);

        $data['name'] = trim(preg_replace('/\s+/u', ' ', $data['name']) ?? '');
        $data['normalized_name'] = MaintenanceProblemType::normalize($data['name']);

        if ($data['normalized_name'] === '') {
            throw ValidationException::withMessages(['name' => 'Enter a problem type name.']);
        }

        if (MaintenanceProblemType::query()
            ->where('normalized_name', $data['normalized_name'])
            ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore->id))
            ->exists()) {
            throw ValidationException::withMessages(['name' => 'This problem type already exists.']);
        }

        return [
            'name' => $data['name'],
            'normalized_name' => $data['normalized_name'],
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'is_active' => (bool) $data['is_active'],
        ];
    }

    private function uniqueCodeFor(string $name): string
    {
        $base = Str::slug($name, '_') ?: 'problem_type';
        $code = $base;
        $suffix = 2;

        while (MaintenanceProblemType::query()->where('code', $code)->exists()) {
            $code = $base.'_'.$suffix++;
        }

        return $code;
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()->hasPermission('assets.manage'), 403);
    }
}
