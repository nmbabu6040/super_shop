<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Support\Branch\BranchContext;

class SupplierPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'suppliers';
    }

    /**
     * Paying suppliers is financial control: suppliers.manage.
     */
    public function pay(User $user): bool
    {
        return $user->hasAnyPermission(['suppliers.manage']);
    }

    /**
     * What we owe a supplier is a company-level figure: only users who are not limited to some
     * branches (and may manage suppliers) see the whole ledger.
     */
    public function viewLedger(User $user): bool
    {
        return $this->pay($user) && app(BranchContext::class)->restrictedBranchIds() === null;
    }
}
