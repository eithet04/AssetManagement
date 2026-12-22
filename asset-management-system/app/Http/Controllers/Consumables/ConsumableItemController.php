<?php

namespace App\Http\Controllers\Consumables;

use App\Http\Controllers\Controller;
use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use App\Models\Employee;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ConsumableItemController extends Controller
{
    private const MANAGERS = [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER];

    private const VIEWERS = [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER, User::ROLE_FINANCE_OFFICER];

    public function index(Request $request): View
    {
        abort_unless(in_array($request->user()->role?->slug, self::VIEWERS, true), 403);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:items,id'],
            'stock_status' => ['nullable', Rule::in(['healthy', 'low', 'out'])],
            'active' => ['nullable', Rule::in(['1', '0'])],
        ]);

        $query = ConsumableItem::query()->with(['masterItem', 'category', 'brand', 'storageLocation']);
        if (filled($filters['q'] ?? null)) {
            $term = $filters['q'];
            $query->where(fn (Builder $q) => $q->whereHas('masterItem', fn (Builder $master) => $master->where('name', 'like', "%{$term}%"))
                ->orWhereHas('brand', fn (Builder $brand) => $brand->where('name', 'like', "%{$term}%")));
        }
        if (filled($filters['category_id'] ?? null)) {
            $query->where(fn (Builder $q) => $q->where('category_id', $filters['category_id'])->orWhere('item_id', $filters['category_id']));
        }
        if (isset($filters['active'])) {
            $query->where('is_active', $filters['active'] === '1');
        }
        if (isset($filters['stock_status'])) {
            match ($filters['stock_status']) {
                'out' => $query->where('current_stock', 0),
                'low' => $query->where('current_stock', '>', 0)->whereColumn('current_stock', '<=', 'minimum_stock'),
                'healthy' => $query->whereColumn('current_stock', '>', 'minimum_stock'),
            };
        }

        $all = ConsumableItem::query()->with('category')->get();
        $recent = ConsumableTransaction::query()->with(['item', 'recordedBy', 'recipientEmployee', 'recipientLocation'])
            ->latest('occurred_at')->latest('id')->limit(12)->get();
        $monthly = ConsumableTransaction::query()->whereIn('type', ['in', 'out'])
            ->where('occurred_at', '>=', now()->subMonths(5)->startOfMonth())->get()
            ->groupBy(fn (ConsumableTransaction $transaction) => $transaction->occurred_at->format('Y-m'));

        return view('operations.consumables.index', [
            'items' => $query->orderBy('name')->paginate(20)->withQueryString(),
            'filters' => $filters,
            'totalItems' => $all->count(),
            'totalStock' => $all->sum('current_stock'),
            'lowStock' => $all->filter(fn (ConsumableItem $item) => $item->current_stock <= $item->minimum_stock)->count(),
            'outOfStock' => $all->filter(fn (ConsumableItem $item) => $item->stockStatus() === 'out')->count(),
            'knownValue' => $all->filter(fn (ConsumableItem $item) => $item->unit_cost !== null)
                ->sum(fn (ConsumableItem $item) => $item->current_stock * (float) $item->unit_cost),
            'unknownValueCount' => $all->filter(fn (ConsumableItem $item) => $item->current_stock > 0 && $item->unit_cost === null)->count(),
            'byCategory' => $all->groupBy(fn (ConsumableItem $item) => $item->category?->name ?? 'Unknown')
                ->map(fn ($items) => $items->sum('current_stock'))->sortDesc(),
            'recent' => $recent,
            'recentIn' => $recent->where('type', 'in')->count(),
            'recentOut' => $recent->where('type', 'out')->count(),
            'monthly' => collect(range(5, 0))->map(function (int $offset) use ($monthly): array {
                $date = now()->subMonths($offset);
                $rows = $monthly->get($date->format('Y-m'), collect());

                return [
                    'label' => $date->format('M Y'),
                    'in' => $rows->where('type', 'in')->sum('quantity_change'),
                    'out' => abs($rows->where('type', 'out')->sum('quantity_change')),
                ];
            }),
            'purchaseLines' => AssetPurchaseRecord::query()->with('purchaseMaster')->where('inventory_type', 'consumable')->orderByDesc('id')->get()->filter(fn ($line) => $line->remainingToRegister() > 0),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'brands' => Brand::query()->where('is_active', true)->orderBy('name')->get(),
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(),
            'employees' => Employee::query()->where('employment_status', 'active')
                ->whereHas('user', fn (Builder $q) => $q->where('is_active', true))
                ->orderBy('first_name')->orderBy('last_name')->get(),
            'managers' => User::query()->where('is_active', true)
                ->whereHas('role', fn (Builder $q) => $q->where('slug', User::ROLE_MANAGER))
                ->orderBy('name')->get(),
            'canManage' => in_array($request->user()->role?->slug, self::MANAGERS, true),
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
        ]);
    }

    public function show(Request $request, ConsumableItem $consumable): View
    {
        abort_unless(in_array($request->user()->role?->slug, self::VIEWERS, true), 403);
        $consumable->load(['category', 'brand', 'storageLocation']);

        return view('operations.consumables.show', [
            'item' => $consumable,
            'transactions' => $consumable->transactions()
                ->with(['purchaseRecord.purchaseMaster', 'recordedBy', 'recipientEmployee', 'recipientLocation', 'recipientManager', 'storageLocation'])
                ->latest('occurred_at')->latest('id')->paginate(25),
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(in_array($request->user()->role?->slug, self::MANAGERS, true), 403);
        $data = $this->validateItemData($request);
        $item = ConsumableItem::query()->create([...$data, 'current_stock' => 0, 'is_active' => true]);

        return to_route('operations.consumables.index', ['q' => $item->name, 'purchase' => $request->input('purchase')])
            ->with('status', 'Item created. Use Stock in on its row to record the first delivery.');
    }

    public function update(Request $request, ConsumableItem $consumable): RedirectResponse
    {
        abort_unless(in_array($request->user()->role?->slug, self::MANAGERS, true), 403);
        $data = $this->validateItemData($request);
        if ($consumable->transactions()->exists()) {
            foreach (['item_id', 'brand_id', 'unit_of_measure'] as $field) {
                if (array_key_exists($field, $data) && (string) ($data[$field] ?? '') !== (string) ($consumable->{$field} ?? '')) {
                    throw ValidationException::withMessages([$field => 'An item with stock history must retain its Item, brand, and unit. Create another inventory entry.']);
                }
            }
        }
        $consumable->update($data);

        return back()->with('status', 'Consumable item updated.');
    }

    public function status(Request $request, ConsumableItem $consumable): RedirectResponse
    {
        abort_unless(in_array($request->user()->role?->slug, self::MANAGERS, true), 403);
        $consumable->update(['is_active' => ! $consumable->is_active]);

        return back()->with('status', $consumable->is_active ? 'Item activated.' : 'Item deactivated.');
    }

    private function validateItemData(Request $request): array
    {
        return $request->validate([
            'item_id' => ['nullable', 'integer', Rule::exists('items', 'id')->where('is_active', true)],
            'name' => [Rule::requiredIf(! $request->filled('item_id')), 'string', 'max:255'],
            'category_id' => [Rule::requiredIf(! $request->filled('item_id')), 'nullable', 'integer', 'exists:items,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'description' => ['nullable', 'string', 'max:5000'],
            'unit_of_measure' => ['required', 'string', 'max:40'],
            'minimum_stock' => ['required', 'integer', 'min:0', 'max:100000000'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'storage_location_id' => ['nullable', 'integer', 'exists:locations,id'],
        ]);
    }
}
