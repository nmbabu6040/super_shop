<?php

declare(strict_types=1);

namespace App\Policies;

/**
 * Purchase orders follow the "purchase_orders" permissions plus branch access (approve and reject
 * come from ModulePolicy). Cancelling an approved order needs the update ability.
 */
class PurchaseOrderPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'purchase_orders';
    }
}
