<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Purchasing\GoodsReceiptRequest;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Purchasing\GoodsReceiptService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class GoodsReceiptController extends Controller
{
    public function __construct(private readonly GoodsReceiptService $receiptService)
    {
    }

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', GoodsReceipt::class);

        $searchTerm = trim((string) $request->query('search', ''));
        $supplierFilter = (int) $request->query('supplier_id', 0);
        $warehouseFilter = (int) $request->query('warehouse_id', 0);
        $fromDate = $this->validDate($request->query('from'));
        $toDate = $this->validDate($request->query('to'));

        $receipts = GoodsReceipt::query()
            ->with(['supplier', 'warehouse', 'purchaseOrder'])
            ->when($searchTerm !== '', function (Builder $query) use ($searchTerm): void {
                $query->where(function (Builder $searchQuery) use ($searchTerm): void {
                    $searchQuery->where('grn_number', 'like', "%{$searchTerm}%")
                        ->orWhere('supplier_invoice_number', 'like', "%{$searchTerm}%");
                });
            })
            ->when($supplierFilter > 0, fn (Builder $query) => $query->where('supplier_id', $supplierFilter))
            ->when($warehouseFilter > 0, fn (Builder $query) => $query->where('warehouse_id', $warehouseFilter))
            ->when($fromDate !== null, fn (Builder $query) => $query->whereDate('receipt_date', '>=', $fromDate))
            ->when($toDate !== null, fn (Builder $query) => $query->whereDate('receipt_date', '<=', $toDate))
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.purchasing.receipts.index', [
            'receipts' => $receipts,
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::query()->orderBy('name')->get(['id', 'name']),
            'searchTerm' => $searchTerm,
            'supplierFilter' => $supplierFilter,
            'warehouseFilter' => $warehouseFilter,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
        ]);
    }

    public function create(PurchaseOrder $purchaseOrder): View
    {
        Gate::authorize('view', $purchaseOrder);
        Gate::authorize('create', GoodsReceipt::class);

        $this->receiptService->assertReceivable($purchaseOrder);

        $purchaseOrder->load(['supplier', 'warehouse', 'lines.variant.product.unit']);

        return view('admin.purchasing.receipts.form', [
            'order' => $purchaseOrder,
            'initialRows' => $this->initialRows($purchaseOrder),
            'defaultDate' => now()->format('Y-m-d'),
        ]);
    }

    public function store(GoodsReceiptRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('view', $purchaseOrder);

        $receipt = $this->receiptService->receive($purchaseOrder, $request->validated(), $request->user());

        return redirect()
            ->route('admin.goods-receipts.show', $receipt)
            ->with('success', __('receipts.messages.created'));
    }

    public function show(GoodsReceipt $goodsReceipt): View
    {
        Gate::authorize('view', $goodsReceipt);

        $goodsReceipt->load(['supplier', 'warehouse', 'purchaseOrder', 'creator', 'journalEntry', 'lines.variant.product', 'lines.batch', 'purchaseReturns']);

        return view('admin.purchasing.receipts.show', ['receipt' => $goodsReceipt]);
    }

    /**
     * One row per order line that still has goods outstanding, filled with the full outstanding quantity
     * (or with what was typed before, after a validation error).
     *
     * @return list<array<string, mixed>>
     */
    private function initialRows(PurchaseOrder $order): array
    {
        $baseRows = [];

        foreach ($order->lines as $line) {
            $outstanding = bcsub((string) $line->quantity, (string) $line->received_quantity, 4);

            if (bccomp($outstanding, '0', 4) !== 1) {
                continue;
            }

            $baseRows[$line->getKey()] = [
                'purchase_order_line_id' => $line->getKey(),
                'label' => $line->variant->product->name . ($line->variant->options ? ' — ' . implode(' / ', $line->variant->options) : '') . ' · ' . $line->variant->sku,
                'unit' => $line->variant->product->unit?->symbol ?? '',
                'ordered' => (string) $line->quantity,
                'received' => (string) $line->received_quantity,
                'outstanding' => $outstanding,
                'track_batches' => (bool) $line->variant->product->track_batches,
                'track_expiry' => (bool) $line->variant->product->track_expiry,
            ];
        }

        $oldRows = array_values((array) old('lines', []));
        $rows = [];

        if ($oldRows === []) {
            foreach ($baseRows as $baseRow) {
                $rows[] = [...$baseRow, 'quantity' => $baseRow['outstanding'], 'batch_number' => '', 'expiry_date' => ''];
            }
        } else {
            foreach ($oldRows as $oldRow) {
                $base = $baseRows[(int) ($oldRow['purchase_order_line_id'] ?? 0)] ?? null;

                if ($base === null) {
                    continue;
                }

                $rows[] = [
                    ...$base,
                    'quantity' => (string) ($oldRow['quantity'] ?? ''),
                    'batch_number' => (string) ($oldRow['batch_number'] ?? ''),
                    'expiry_date' => (string) ($oldRow['expiry_date'] ?? ''),
                ];
            }
        }

        return array_map(static fn (array $row, int $index): array => [...$row, 'uid' => $index + 1], $rows, array_keys($rows));
    }

    private function validDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
