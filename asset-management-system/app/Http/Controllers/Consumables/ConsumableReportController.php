<?php

namespace App\Http\Controllers\Consumables;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Services\Consumables\ConsumableReportService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ConsumableReportController extends Controller
{
    public function __construct(private readonly ConsumableReportService $reports) {}

    public function __invoke(Request $request): View
    {
        abort_unless($request->user()->hasAnyPermission(['consumables.view', 'consumables.manage']), 403);

        $filters = $request->validate([
            'report' => ['nullable', Rule::in(['stock', 'in', 'out', 'low', 'adjustment', 'usage', 'value'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'export' => ['nullable', Rule::in(['pdf'])],
        ]);
        $report = $filters['report'] ?? 'stock';
        ['headers' => $headers, 'rows' => $rows] = $this->reports->build($report, $filters);
        $currency = CompanySetting::query()->value('currency') ?: 'USD';

        return view(
            ($filters['export'] ?? null) === 'pdf' ? 'operations.consumables.reports-pdf' : 'operations.consumables.reports',
            compact('headers', 'rows', 'filters', 'report', 'currency'),
        );
    }
}
