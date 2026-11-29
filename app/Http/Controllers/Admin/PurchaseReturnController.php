<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\JournalEntryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Accounting\JournalActionRequest;
use App\Http\Requests\Admin\Purchasing\PurchaseReturnRequest;
use App\Models\GoodsReceipt;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Services\Purchasing\PurchaseReturnService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PurchaseReturnController extends Controller
{
    public function __construct(private readonly PurchaseReturnService $returnService)
    {
    }

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', PurchaseReturn::class);

        $searchTerm = trim((string) $request->query('search', ''));
        $statusFilter = JournalEntryStatus::tryFrom((string) $request->query('status', ''));
        $supplierFilter = (int) $request->query('supplier_id', 0);
        $fromDate = $this->validDate($request->query('from'));
        $toDate = $this->validDate($request->query('to'));

        $returns = PurchaseReturn::query()
            ->with(['supplier', 'goodsReceipt', 'creator'])
            ->when($searchTerm !== '', fn (Builder $query) => $query->where('return_number', 'like', "%{$searchTerm}%"))
            ->when($statusFilter !== null, fn (Builder $query) => $query->where('status', $statusFilter->value))
            ->when($supplierFilter > 0, fn (Builder $query) => $query->where('supplier_id', $supplierFilter))
            ->when($fromDate !== null, fn (Builder $query) => $query->whereDate('return_date', '>=', $fromDate))
            ->when($toDate !== null, fn (Builder $query) => $query->whereDate('return_date', '<=', $toDate))
            ->orderByDesc('return_date')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.purchasing.returns.index', [
            'returns' => $returns,
            'statuses' => JournalEntryStatus::cases(),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'searchTerm' => $searchTerm,
            'statusFilter' => $statusFilter?->value,
            'supplierFilter' => $supplierFilter,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
        ]);
    }

    public function create(GoodsReceipt $goodsReceipt): View
    {
        Gate::authorize('create', PurchaseReturn::class);

        $goodsReceipt->load(['supplier', 'warehouse']);

        $returnable = $this->returnService->returnableLines($goodsReceipt);

        return view('admin.purchasing.returns.form', [
            'receipt' => $goodsReceipt,
            'rows' => $returnable,
            'defaultDate' => now()->format('Y-m-d'),
        ]);
    }

    public function store(PurchaseReturnRequest $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        $return = $this->returnService->create($goodsReceipt, $request->validated(), $request->user());

        return redirect()
            ->route('admin.purchase-returns.show', $return)
            ->with('success', __('returns.messages.created'));
    }

    public function show(PurchaseReturn $purchaseReturn): View
    {
        Gate::authorize('view', $purchaseReturn);

        $purchaseReturn->load(['supplier', 'warehouse', 'goodsReceipt', 'creator', 'reviewer', 'journalEntry', 'lines.variant.product', 'lines.batch']);

        return view('admin.purchasing.returns.show', ['return' => $purchaseReturn]);
    }

    public function approve(Request $request, PurchaseReturn $purchaseReturn): RedirectResponse
    {
        Gate::authorize('approve', $purchaseReturn);

        $this->returnService->approve($purchaseReturn, $request->user());

        return redirect()->route('admin.purchase-returns.show', $purchaseReturn)->with('success', __('returns.messages.approved'));
    }

    public function reject(JournalActionRequest $request, PurchaseReturn $purchaseReturn): RedirectResponse
    {
        Gate::authorize('reject', $purchaseReturn);

        $this->returnService->reject($purchaseReturn, $request->user(), $request->validated('reason'));

        return redirect()->route('admin.purchase-returns.show', $purchaseReturn)->with('success', __('returns.messages.rejected'));
    }

    private function validDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
