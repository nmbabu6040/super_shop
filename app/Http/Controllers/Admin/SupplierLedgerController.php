<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Purchasing\SupplierLedgerRequest;
use App\Models\Supplier;
use App\Services\Purchasing\SupplierLedgerService;
use App\Services\Purchasing\SupplierPayableService;
use Illuminate\Contracts\View\View;

class SupplierLedgerController extends Controller
{
    public function show(SupplierLedgerRequest $request, Supplier $supplier, SupplierLedgerService $ledger, SupplierPayableService $payables): View
    {
        $statement = $ledger->statement($supplier, $request->from(), $request->to());

        return view('admin.purchasing.suppliers.ledger', [
            'supplier' => $supplier,
            'statement' => $statement,
            'from' => $request->from()->format('Y-m-d'),
            'to' => $request->to()->format('Y-m-d'),
            'advance' => $payables->unallocatedAdvance($supplier->getKey()),
        ]);
    }
}
