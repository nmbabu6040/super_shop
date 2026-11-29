<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\SupplierPaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Accounting\JournalActionRequest;
use App\Http\Requests\Admin\Purchasing\SupplierPaymentAllocationRequest;
use App\Http\Requests\Admin\Purchasing\SupplierPaymentRequest;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\Purchasing\SupplierPayableService;
use App\Services\Purchasing\SupplierPaymentService;
use App\Support\Branch\BranchContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SupplierPaymentController extends Controller
{
    public function __construct(
        private readonly SupplierPaymentService $paymentService,
        private readonly SupplierPayableService $payables,
        private readonly BranchContext $branchContext,
    ) {
    }

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', SupplierPayment::class);

        $searchTerm = trim((string) $request->query('search', ''));
        $supplierFilter = (int) $request->query('supplier_id', 0);
        $methodFilter = SupplierPaymentMethod::tryFrom((string) $request->query('method', ''));
        $statusFilter = (string) $request->query('status', '');
        $fromDate = $this->validDate($request->query('from'));
        $toDate = $this->validDate($request->query('to'));

        $payments = SupplierPayment::query()
            ->with(['supplier', 'branch'])
            ->when($searchTerm !== '', function (Builder $query) use ($searchTerm): void {
                $query->where(function (Builder $searchQuery) use ($searchTerm): void {
                    $searchQuery->where('payment_number', 'like', "%{$searchTerm}%")
                        ->orWhere('reference', 'like', "%{$searchTerm}%");
                });
            })
            ->when($supplierFilter > 0, fn (Builder $query) => $query->where('supplier_id', $supplierFilter))
            ->when($methodFilter !== null, fn (Builder $query) => $query->where('method', $methodFilter->value))
            ->when($statusFilter === 'voided', fn (Builder $query) => $query->whereNotNull('voided_at'))
            ->when($statusFilter === 'valid', fn (Builder $query) => $query->whereNull('voided_at'))
            ->when($fromDate !== null, fn (Builder $query) => $query->whereDate('payment_date', '>=', $fromDate))
            ->when($toDate !== null, fn (Builder $query) => $query->whereDate('payment_date', '<=', $toDate))
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.purchasing.payments.index', [
            'payments' => $payments,
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'methods' => SupplierPaymentMethod::cases(),
            'searchTerm' => $searchTerm,
            'supplierFilter' => $supplierFilter,
            'methodFilter' => $methodFilter?->value,
            'statusFilter' => $statusFilter,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', SupplierPayment::class);

        return view('admin.purchasing.payments.form', [
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'methods' => SupplierPaymentMethod::cases(),
            'branches' => $request->user()->accessibleBranchesQuery()->orderBy('name')->get(['id', 'name']),
            'canChooseBranch' => $this->branchContext->restrictedBranchIds() === null,
            'defaultBranchId' => $this->branchContext->activeBranchId(),
            'preselectedSupplierId' => (int) $request->query('supplier_id', 0),
            'defaultDate' => now()->format('Y-m-d'),
        ]);
    }

    public function store(SupplierPaymentRequest $request): RedirectResponse
    {
        $payment = $this->paymentService->create($request->toData(), $request->user());

        return redirect()
            ->route('admin.supplier-payments.show', $payment)
            ->with('success', __('payments.messages.created'));
    }

    public function show(SupplierPayment $supplierPayment): View
    {
        Gate::authorize('view', $supplierPayment);

        $supplierPayment->load(['supplier', 'branch', 'creator', 'voider', 'journalEntry', 'allocations.goodsReceipt']);

        $canAllocate = ! $supplierPayment->isVoided()
            && bccomp($supplierPayment->unallocatedAmount(), '0', 2) === 1
            && Gate::allows('allocate', $supplierPayment);

        return view('admin.purchasing.payments.show', [
            'payment' => $supplierPayment,
            'canAllocate' => $canAllocate,
            'receipts' => $canAllocate
                ? $this->payables->outstandingReceipts((int) $supplierPayment->supplier_id, $supplierPayment->branch_id === null ? null : (int) $supplierPayment->branch_id)
                : collect(),
        ]);
    }

    public function allocate(SupplierPaymentAllocationRequest $request, SupplierPayment $supplierPayment): RedirectResponse
    {
        Gate::authorize('allocate', $supplierPayment);

        $this->paymentService->allocateAdvance($supplierPayment, (array) $request->validated('allocations'), $request->user());

        return redirect()->route('admin.supplier-payments.show', $supplierPayment)->with('success', __('payments.messages.allocated'));
    }

    public function void(JournalActionRequest $request, SupplierPayment $supplierPayment): RedirectResponse
    {
        Gate::authorize('void', $supplierPayment);

        $this->paymentService->void($supplierPayment, $request->user(), $request->validated('reason'));

        return redirect()->route('admin.supplier-payments.show', $supplierPayment)->with('success', __('payments.messages.voided'));
    }

    private function validDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
