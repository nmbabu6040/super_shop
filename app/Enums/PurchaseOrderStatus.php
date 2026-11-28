<?php

declare(strict_types=1);

namespace App\Enums;

enum PurchaseOrderStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';

    public function label(): string
    {
        return __('purchasing.statuses.' . $this->value);
    }
}
