<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SupplierController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeManage($request);
        $supplierId = $request->query('supplier_id');
        abort_if($supplierId !== null && $supplierId !== '' && (! \is_string($supplierId) || ! ctype_digit($supplierId) || ! Supplier::query()->whereKey($supplierId)->exists()), 404);
        $status = $request->query('status', 'all');
        abort_unless(\in_array($status, ['all', 'active', 'inactive'], true), 404);

        return view('operations.suppliers', [
            'suppliers' => Supplier::query()->withCount('purchaseMasters')
                ->when($supplierId, fn ($query) => $query->whereKey($supplierId))
                ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
                ->orderBy('name')->paginate(20)->withQueryString(),
            'supplierOptions' => Supplier::query()->orderBy('name')->pluck('name', 'id')->all(),
            'selectedSupplierId' => $supplierId,
            'status' => $status,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        Supplier::query()->create($this->validated($request));

        return to_route('operations.suppliers')->with('status', 'Supplier created.');
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $supplier->update($this->validated($request, $supplier));

        return to_route('operations.suppliers')->with('status', 'Supplier updated.');
    }

    public function toggle(Request $request, Supplier $supplier): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $supplier->update(['is_active' => ! $supplier->is_active]);

        return to_route('operations.suppliers')->with('status', $supplier->is_active ? 'Supplier activated.' : 'Supplier deactivated.');
    }

    private function validated(Request $request, ?Supplier $supplier = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'is_active' => ['required', 'boolean'],
        ]);
        $data['name'] = trim(preg_replace('/\s+/u', ' ', $data['name']));
        $data['normalized_name'] = Supplier::normalize($data['name']);
        if ($data['normalized_name'] === '') {
            throw ValidationException::withMessages(['name' => 'Enter a supplier name.']);
        }
        if (Supplier::query()->where('normalized_name', $data['normalized_name'])
            ->when($supplier, fn ($query) => $query->where('id', '!=', $supplier->getKey()))->exists()) {
            throw ValidationException::withMessages(['name' => 'This supplier already exists.']);
        }

        return $data;
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()->hasPermission('assets.manage'), 403);
    }
}
