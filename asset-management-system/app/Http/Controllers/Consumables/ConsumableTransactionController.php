<?php

namespace App\Http\Controllers\Consumables;

use App\Http\Controllers\Controller;
use App\Http\Requests\Consumables\StoreConsumableTransactionRequest;
use App\Models\ConsumableItem;
use App\Services\Consumables\ConsumableInventoryService;
use Illuminate\Http\RedirectResponse;

class ConsumableTransactionController extends Controller
{
    public function __construct(private readonly ConsumableInventoryService $inventory) {}

    public function store(StoreConsumableTransactionRequest $request, ConsumableItem $consumable): RedirectResponse
    {
        $validated = $request->validated();
        $this->inventory->recordTransaction($consumable, $validated, $request->user());

        return back()->with(
            'status',
            $validated['type'] === 'out' ? 'Items given out and the recipient notified.' : 'Stock transaction recorded.',
        );
    }
}
