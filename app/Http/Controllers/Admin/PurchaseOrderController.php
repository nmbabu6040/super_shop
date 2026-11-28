<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Accounting\JournalActionRequest;
use App\Http\Requests\Admin\Purchasing\PurchaseOrderRequest;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Purchasing\PurchaseOrderService;
use App\Support\Branch\BranchContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PurchaseOrderController extends Controller
{
    public function __construct(
        private readonly PurchaseOrderService $orderService,
        private readonly BranchContext $branchContext,
    ) {
    }

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', PurchaseOrder::class);

        $searchTerm = trim((string) $request->query('search', ''));
        $statusFilter = PurchaseOrderStatus::tryFrom((string) $request->query('status', ''));
        $supplierFilter = (int) $request->query('supplier_id', 0);
        $warehouseFilter = (int) $request->query('warehouse_id', 0);
        $fromDate = $this->validDate($request->query('from'));
        $toDate = $this->validDate($request->query('to'));

        $orders = PurchaseOrder::query()
            ->with(['supplier', 'warehouse', 'creator'])
            ->when($searchTerm !== '', fn (Builder $query) => $query->where('po_number', 'like', "%{$searchTerm}%"))
            ->when($statusFilter !== null, fn (Builder $query) => $query->where('status', $statusFilter->value))
            ->when($supplierFilter > 0, fn (Builder $query) => $query->where('supplier_id', $supplierFilter))
            ->when($warehouseFilter > 0, fn (Builder $query) => $query->where('warehouse_id', $warehouseFilter))
            ->when($fromDate !== null, fn (Builder $query) => $query->whereDate('order_date', '>=', $fromDate))
            ->when($toDate !== null, fn (Builder $query) => $query->whereDate('order_date', '<=', $toDate))
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.purchasing.orders.index', [
            'orders' => $orders,
            'statuses' => PurchaseOrderStatus::cases(),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::query()->orderBy('name')->get(['id', 'name']),
            'searchTerm' => $searchTerm,
            'statusFilter' => $statusFilter?->value,
            'supplierFilter' => $supplierFilter,
            'warehouseFilter' => $warehouseFilter,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', PurchaseOrder::class);

        $restrictedBranchIds = $this->branchContext->restrictedBranchIds();

        return view('admin.purchasing.orders.form', [
            'suppliers' => Supplier::query()->active()->orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::query()
                ->where('is_active', true)
                ->when($restrictedBranchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $restrictedBranchIds))
                ->orderBy('name')
                ->get(['id', 'name']),
            'initialLines' => $this->initialLines(),
            'defaultDate' => now()->format('Y-m-d'),
        ]);
    }

    public function store(PurchaseOrderRequest $request): RedirectResponse
    {
        $order = $this->orderService->create($request->validated(), $request->user());

        return redirect()
            ->route('admin.purchase-orders.show', $order)
            ->with('success', __('purchasing.orders.messages.created'));
    }

    public function show(PurchaseOrder $purchaseOrder): View
    {
        Gate::authorize('view', $purchaseOrder);

        $purchaseOrder->load(['supplier', 'warehouse', 'creator', 'reviewer', 'canceller', 'lines.variant.product', 'goodsReceipts']);

        return view('admin.purchasing.orders.show', ['order' => $purchaseOrder]);
    }

    public function approve(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('approve', $purchaseOrder);

        $this->orderService->approve($purchaseOrder, $request->user());

        return redirect()->route('admin.purchase-orders.show', $purchaseOrder)->with('success', __('purchasing.orders.messages.approved'));
    }

    public function reject(JournalActionRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('reject', $purchaseOrder);

        $this->orderService->reject($purchaseOrder, $request->user(), $request->validated('reason'));

        return redirect()->route('admin.purchase-orders.show', $purchaseOrder)->with('success', __('purchasing.orders.messages.rejected'));
    }

    public function cancel(JournalActionRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('update', $purchaseOrder);

        $this->orderService->cancel($purchaseOrder, $request->user(), $request->validated('reason'));

        return redirect()->route('admin.purchase-orders.show', $purchaseOrder)->with('success', __('purchasing.orders.messages.cancelled'));
    }

    /**
     * The lines of the form: typed-in lines again after a validation error, otherwise one empty line.
     *
     * @return list<array<string, mixed>>
     */
    private function initialLines(): array
    {
        $oldLines = array_values((array) old('lines', []));

        if ($oldLines === []) {
            return [$this->blankLine(1)];
        }

        $variants = ProductVariant::query()
            ->with('product.unit')
            ->whereIn('id', array_map(static fn (array $line): int => (int) ($line['variant_id'] ?? 0), $oldLines))
            ->get()
            ->keyBy('id');

        return array_map(function (array $line, int $index) use ($variants): array {
            $variant = $variants->get((int) ($line['variant_id'] ?? 0));

            return [
                ...$this->blankLine($index + 1),
                'variant_id' => $variant?->getKey() ?? '',
                'label' => $variant === null ? '' : $variant->product->name . ($variant->options ? ' — ' . implode(' / ', $variant->options) : '') . ' · ' . $variant->sku,
                'unit' => $variant?->product->unit?->symbol ?? '',
                'quantity' => (string) ($line['quantity'] ?? ''),
                'unit_cost' => (string) ($line['unit_cost'] ?? ''),
                'discount_amount' => (string) ($line['discount_amount'] ?? ''),
                'tax_rate' => (string) ($line['tax_rate'] ?? ''),
            ];
        }, $oldLines, array_keys($oldLines));
    }

    /**
     * @return array<string, mixed>
     */
    private function blankLine(int $uid): array
    {
        return [
            'uid' => $uid,
            'variant_id' => '',
            'label' => '',
            'unit' => '',
            'quantity' => '',
            'unit_cost' => '',
            'discount_amount' => '',
            'tax_rate' => '',
            'query' => '',
            'results' => [],
            'open' => false,
        ];
    }

    private function validDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
