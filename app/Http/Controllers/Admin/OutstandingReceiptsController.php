<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\Purchasing\SupplierPayableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * JSON list of the unpaid receipts of a supplier in one branch (empty branch = head office),
 * for the allocation table of the payment form.
 */
class OutstandingReceiptsController extends Controller
{
    public function __construct(private readonly SupplierPayableService $payables)
    {
    }

    public function __invoke(Request $request, Supplier $supplier): JsonResponse
    {
        Gate::authorize('create', SupplierPayment::class);

        $branchId = $request->filled('branch_id') ? (int) $request->query('branch_id') : null;

        return response()->json($this->payables->outstandingReceipts($supplier->getKey(), $branchId));
    }
}
