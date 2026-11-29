<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\Branch\BranchContext;

/**
 * Paying suppliers is financial control, so every ability needs suppliers.manage (there is no separate
 * payment permission yet). Branch rules: branch-bound users read and change payments of their own branches
 * only; head office payments (no branch) can be read by all but changed only by unrestricted users.
 */
class SupplierPaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['suppliers.manage']);
    }

    public function view(User $user, SupplierPayment $payment): bool
    {
        return $this->viewAny($user) && $this->canRead($payment);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function allocate(User $user, SupplierPayment $payment): bool
    {
        return $this->viewAny($user) && $this->canWrite($payment);
    }

    public function void(User $user, SupplierPayment $payment): bool
    {
        return $this->viewAny($user) && $this->canWrite($payment);
    }

    private function canRead(SupplierPayment $payment): bool
    {
        $restricted = app(BranchContext::class)->restrictedBranchIds();

        return $payment->branch_id === null || $restricted === null || in_array((int) $payment->branch_id, $restricted, true);
    }

    private function canWrite(SupplierPayment $payment): bool
    {
        $restricted = app(BranchContext::class)->restrictedBranchIds();

        return $payment->branch_id === null
            ? $restricted === null
            : $restricted === null || in_array((int) $payment->branch_id, $restricted, true);
    }
}
