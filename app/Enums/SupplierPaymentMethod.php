<?php

declare(strict_types=1);

namespace App\Enums;

enum SupplierPaymentMethod: string
{
    case Cash = 'cash';
    case Bank = 'bank';
    case MobileBanking = 'mobile_banking';

    /**
     * The account the money leaves from.
     */
    public function systemAccount(): SystemAccount
    {
        return match ($this) {
            self::Cash => SystemAccount::Cash,
            self::Bank => SystemAccount::Bank,
            self::MobileBanking => SystemAccount::MobileBanking,
        };
    }

    public function label(): string
    {
        return __('payments.methods.' . $this->value);
    }
}
