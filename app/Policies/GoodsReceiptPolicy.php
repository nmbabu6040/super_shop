<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Goods receipts follow the "purchase_orders" permissions: viewing needs purchase_orders.view,
 * receiving goods needs purchase_orders.receive. A receipt is final, so there is no update or delete.
 */
class GoodsReceiptPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'purchase_orders';
    }

    public function create(User $user): bool
    {
        return $this->hasModulePermission($user, 'receive');
    }
}
