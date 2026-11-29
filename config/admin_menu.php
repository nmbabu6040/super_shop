<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockLevel;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/*
 | Sidebar entries. "can" is an ability checked through policies, so the sidebar and the
 | backend use the same rules. Hiding a link is only a convenience: every route is protected
 | on the server as well. "label" is a translation key; "active" is a route name pattern.
 */

return [
    [
        'label' => 'admin.menu.dashboard',
        'route' => 'admin.dashboard',
        'icon' => 'home',
        'can' => null,
        'active' => 'admin.dashboard',
    ],
    [
        'label' => 'admin.menu.branches',
        'route' => 'admin.branches.index',
        'icon' => 'briefcase',
        'can' => ['viewAny', Branch::class],
        'active' => 'admin.branches.*',
    ],
    [
        'label' => 'admin.menu.warehouses',
        'route' => 'admin.warehouses.index',
        'icon' => 'package',
        'can' => ['viewAny', Warehouse::class],
        'active' => 'admin.warehouses.*',
    ],
    [
        'label' => 'products.menu',
        'route' => 'admin.products.index',
        'icon' => 'shopping-bag',
        'can' => ['viewAny', Product::class],
        'active' => 'admin.products.*',
    ],
    [
        'label' => 'inventory.menu.stock',
        'route' => 'admin.stock.index',
        'icon' => 'package',
        'can' => ['viewAny', StockLevel::class],
        'active' => 'admin.stock.*',
    ],
    [
        'label' => 'inventory.menu.adjustments',
        'route' => 'admin.stock-adjustments.index',
        'icon' => 'sliders',
        'can' => ['viewAny', StockAdjustment::class],
        'active' => 'admin.stock-adjustments.*',
    ],
    [
        'label' => 'purchasing.menu.suppliers',
        'route' => 'admin.suppliers.index',
        'icon' => 'users',
        'can' => ['viewAny', Supplier::class],
        'active' => 'admin.suppliers.*',
    ],
    [
        'label' => 'purchasing.menu.orders',
        'route' => 'admin.purchase-orders.index',
        'icon' => 'shopping-bag',
        'can' => ['viewAny', PurchaseOrder::class],
        'active' => 'admin.purchase-orders.*',
    ],
    [
        'label' => 'receipts.menu',
        'route' => 'admin.goods-receipts.index',
        'icon' => 'package',
        'can' => ['viewAny', GoodsReceipt::class],
        'active' => 'admin.goods-receipts.*',
    ],
    [
        'label' => 'returns.menu',
        'route' => 'admin.purchase-returns.index',
        'icon' => 'rotate',
        'can' => ['viewAny', PurchaseReturn::class],
        'active' => 'admin.purchase-returns.*',
    ],
    [
        'label' => 'payments.menu.payments',
        'route' => 'admin.supplier-payments.index',
        'icon' => 'book',
        'can' => ['viewAny', SupplierPayment::class],
        'active' => 'admin.supplier-payments.*',
    ],
    [
        'label' => 'payments.menu.aging',
        'route' => 'admin.reports.payables-aging',
        'icon' => 'calendar',
        'can' => ['viewReports', JournalEntry::class],
        'active' => 'admin.reports.payables-aging',
    ],
    [
        'label' => 'catalog.menu.categories',
        'route' => 'admin.categories.index',
        'icon' => 'layers',
        'can' => ['viewAny', Category::class],
        'active' => 'admin.categories.*',
    ],
    [
        'label' => 'catalog.menu.brands',
        'route' => 'admin.brands.index',
        'icon' => 'tag',
        'can' => ['viewAny', Brand::class],
        'active' => 'admin.brands.*',
    ],
    [
        'label' => 'catalog.menu.units',
        'route' => 'admin.units.index',
        'icon' => 'sliders',
        'can' => ['viewAny', Unit::class],
        'active' => 'admin.units.*',
    ],
    [
        'label' => 'tax.menu',
        'route' => 'admin.tax-rates.index',
        'icon' => 'percent',
        'can' => ['viewAny', TaxRate::class],
        'active' => 'admin.tax-rates.*',
    ],
    [
        'label' => 'accounting.menu.accounts',
        'route' => 'admin.accounts.index',
        'icon' => 'book',
        'can' => ['viewAny', Account::class],
        'active' => 'admin.accounts.*',
    ],
    [
        'label' => 'journal.menu.entries',
        'route' => 'admin.journal-entries.index',
        'icon' => 'list',
        'can' => ['viewAny', JournalEntry::class],
        'active' => 'admin.journal-entries.*',
    ],
    [
        'label' => 'journal.menu.trial_balance',
        'route' => 'admin.reports.trial-balance',
        'icon' => 'sliders',
        'can' => ['viewReports', JournalEntry::class],
        'active' => 'admin.reports.trial-balance*',
    ],
    [
        'label' => 'journal.menu.general_ledger',
        'route' => 'admin.reports.general-ledger',
        'icon' => 'book',
        'can' => ['viewReports', JournalEntry::class],
        'active' => 'admin.reports.general-ledger*',
    ],
    [
        'label' => 'accounting.menu.fiscal_years',
        'route' => 'admin.fiscal-years.index',
        'icon' => 'calendar',
        'can' => ['viewAny', FiscalYear::class],
        'active' => 'admin.fiscal-years.*',
    ],
    [
        'label' => 'users.menu',
        'route' => 'admin.users.index',
        'icon' => 'users',
        'can' => ['viewAny', User::class],
        'active' => 'admin.users.*',
    ],
    [
        'label' => 'roles.menu',
        'route' => 'admin.roles.index',
        'icon' => 'shield',
        'can' => ['viewAny', Role::class],
        'active' => 'admin.roles.*',
    ],
    [
        'label' => 'audit.menu',
        'route' => 'admin.audit-logs.index',
        'icon' => 'list',
        'can' => ['viewAny', Activity::class],
        'active' => 'admin.audit-logs.*',
    ],
    [
        'label' => 'settings.menu',
        'route' => 'admin.settings.index',
        'icon' => 'settings',
        'can' => ['viewAny', Setting::class],
        'active' => 'admin.settings.*',
    ],
];
