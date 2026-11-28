<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Purchasing\SupplierRequest;
use App\Models\Supplier;
use App\Services\Purchasing\SupplierService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SupplierController extends Controller
{
    public function __construct(private readonly SupplierService $supplierService)
    {
    }

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Supplier::class);

        $searchTerm = trim((string) $request->query('search', ''));
        $activeFilter = (string) $request->query('active', '');
        $canSeeDeleted = $request->user()->hasAnyPermission(['suppliers.restore', 'suppliers.manage']);
        $showDeleted = $canSeeDeleted && $request->boolean('trashed');

        $suppliers = Supplier::query()
            ->when($searchTerm !== '', function (Builder $query) use ($searchTerm): void {
                $query->where(function (Builder $searchQuery) use ($searchTerm): void {
                    $searchQuery->where('name', 'like', "%{$searchTerm}%")
                        ->orWhere('code', 'like', "%{$searchTerm}%")
                        ->orWhere('phone', 'like', "%{$searchTerm}%")
                        ->orWhere('contact_person', 'like', "%{$searchTerm}%");
                });
            })
            ->when(in_array($activeFilter, ['0', '1'], true), fn (Builder $query) => $query->where('is_active', $activeFilter === '1'))
            ->when($showDeleted, fn (Builder $query) => $query->onlyTrashed())
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('admin.purchasing.suppliers.index', [
            'suppliers' => $suppliers,
            'searchTerm' => $searchTerm,
            'activeFilter' => $activeFilter,
            'canSeeDeleted' => $canSeeDeleted,
            'showDeleted' => $showDeleted,
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', Supplier::class);

        return view('admin.purchasing.suppliers.form', ['supplier' => null]);
    }

    public function store(SupplierRequest $request): RedirectResponse
    {
        $this->supplierService->create($request->validated());

        return redirect()->route('admin.suppliers.index')->with('success', __('purchasing.suppliers.created'));
    }

    public function edit(Supplier $supplier): View
    {
        Gate::authorize('update', $supplier);

        return view('admin.purchasing.suppliers.form', ['supplier' => $supplier]);
    }

    public function update(SupplierRequest $request, Supplier $supplier): RedirectResponse
    {
        $this->supplierService->update($supplier, $request->validated());

        return redirect()->route('admin.suppliers.index')->with('success', __('purchasing.suppliers.updated'));
    }

    public function destroy(Supplier $supplier): RedirectResponse
    {
        Gate::authorize('delete', $supplier);

        $this->supplierService->delete($supplier);

        return redirect()->route('admin.suppliers.index')->with('success', __('purchasing.suppliers.deleted'));
    }

    public function restore(Supplier $supplier): RedirectResponse
    {
        Gate::authorize('restore', $supplier);

        $this->supplierService->restore($supplier);

        return redirect()->route('admin.suppliers.index')->with('success', __('purchasing.suppliers.restored'));
    }
}
