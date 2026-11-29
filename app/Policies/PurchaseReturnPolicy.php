<?php

declare(strict_types=1);

namespace App\Policies;

/**
 * Purchase returns follow the "purchase_returns" permissions plus branch access (approve and reject
 * come from ModulePolicy). There is no update or delete: a return is final.
 */
class PurchaseReturnPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'purchase_returns';
    }
}
