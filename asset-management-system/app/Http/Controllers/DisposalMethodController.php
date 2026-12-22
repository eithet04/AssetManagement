<?php

namespace App\Http\Controllers;

use App\Models\DisposalMethod;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DisposalMethodController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeManage($request);
        $search = trim((string) $request->query('q', ''));
        $status = $request->query('status', 'all');
        abort_unless(in_array($status, ['all', 'active', 'inactive'], true), 404);

        return view('operations.disposal-methods', [
            'methods' => DisposalMethod::query()
                ->withCount('disposals')
                ->when($search !== '', fn ($q) => $q->where('normalized_name', 'like', '%'.DisposalMethod::normalize($search).'%'))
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
        DisposalMethod::query()->create($data);

        return to_route('operations.disposal-methods')->with('status', 'Disposal method created.');
    }

    public function update(Request $request, DisposalMethod $disposalMethod): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $data = $this->validated($request, $disposalMethod);
        $disposalMethod->update($data);

        return to_route('operations.disposal-methods')->with('status', 'Disposal method updated.');
    }

    public function toggle(Request $request, DisposalMethod $disposalMethod): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $disposalMethod->update(['is_active' => ! $disposalMethod->is_active]);

        return to_route('operations.disposal-methods')->with(
            'status',
            $disposalMethod->is_active ? 'Disposal method activated.' : 'Disposal method deactivated.',
        );
    }

    private function validated(Request $request, ?DisposalMethod $method = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
        ]);
        $data['name'] = trim(preg_replace('/\s+/u', ' ', $data['name']) ?? '');
        $data['normalized_name'] = DisposalMethod::normalize($data['name']);
        if ($data['normalized_name'] === '') {
            throw ValidationException::withMessages(['name' => 'Enter a disposal method name.']);
        }
        if (DisposalMethod::query()
            ->where('normalized_name', $data['normalized_name'])
            ->when($method, fn ($q) => $q->where('id', '!=', $method->id))
            ->exists()) {
            throw ValidationException::withMessages(['name' => 'This disposal method already exists.']);
        }

        return $data;
    }

    private function uniqueCodeFor(string $name): string
    {
        $base = Str::slug($name, '_') ?: 'disposal_method';
        $code = $base;
        $suffix = 2;
        while (DisposalMethod::query()->where('code', $code)->exists()) {
            $code = $base.'_'.$suffix++;
        }

        return $code;
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
    }
}
