<?php

declare(strict_types=1);

namespace App\Policies;

class SupplierPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'suppliers';
    }
}
