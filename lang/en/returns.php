<?php

declare(strict_types=1);

return [
    'menu' => 'Purchase returns',
    'title' => 'Purchase returns',
    'subtitle' => 'Goods sent back to suppliers. A return waits for approval; approving takes the stock out and lowers what you owe.',
    'create_title' => 'Return goods to the supplier',
    'search_placeholder' => 'Return number',
    'reason_help' => 'For example: damaged on arrival, wrong item, near expiry.',
    'lines_help' => 'Enter the quantity you send back for each item (leave empty for items you keep). Goods go back from the batch they came in with.',
    'nothing_returnable' => 'Everything on this receipt has already been returned.',
    'return_goods' => 'Return goods',
    'submit' => 'Submit for approval',
    'confirm_approve' => 'Take the goods out of stock and post the credit note to the accounts?',
    'journal_description' => 'Purchase return :number',

    'messages' => [
        'created' => 'The return was submitted for approval.',
        'approved' => 'The return was approved: stock and accounts are updated.',
        'rejected' => 'The return was rejected.',
    ],

    'fields' => [
        'number' => 'Return no.',
        'return_date' => 'Return date',
        'receipt' => 'Goods receipt',
        'reason' => 'Reason',
        'notes' => 'Notes',
        'status' => 'Status',
        'creator' => 'Created by',
        'reviewer' => 'Reviewed by',
        'lines' => 'Items',
        'batch' => 'Batch',
        'received' => 'Received',
        'already_returned' => 'Already returned',
        'can_return' => 'Can still return',
        'return_now' => 'Return now',
        'credit_before_vat' => 'Credit before VAT',
        'total' => 'Credit note total',
    ],

    'errors' => [
        'future_date' => 'The return date cannot be in the future.',
        'before_receipt' => 'The return date cannot be before the receipt date.',
        'reason_required' => 'Say why the goods are returned.',
        'nothing_to_return' => 'Enter a quantity for at least one item.',
        'invalid_quantity' => 'The quantity ":quantity" is not valid (more than zero, at most four decimals).',
        'line_missing' => 'A line does not belong to this receipt.',
        'over_return' => ':product: only :remaining can still be returned, but :quantity was entered.',
    ],
];
