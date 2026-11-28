<?php

declare(strict_types=1);

return [
    'menu' => 'Goods receipts',
    'title' => 'Goods receipts',
    'subtitle' => 'Goods that arrived against purchase orders. A receipt adds stock and records what you owe the supplier.',
    'create_title' => 'Receive goods',
    'search_placeholder' => 'Receipt or invoice number',
    'lines_help' => 'Enter the quantity that arrived for each item (leave empty for items that did not arrive). For batch products you can split one item over several batches.',
    'invoice_help' => 'The supplier\'s own invoice number. The same invoice can only be booked once.',
    'add_batch' => 'Another batch',
    'submit' => 'Receive goods',
    'journal_description' => 'Goods receipt :number (order :order)',

    'messages' => [
        'created' => 'The goods were received: stock and accounts are updated.',
    ],

    'fields' => [
        'number' => 'Receipt no.',
        'receipt_date' => 'Receipt date',
        'order' => 'Purchase order',
        'invoice_number' => 'Supplier invoice no.',
        'invoice_date' => 'Invoice date',
        'due_date' => 'Payment due',
        'notes' => 'Notes',
        'created_by' => 'Received by',
        'lines' => 'Items',
        'ordered' => 'Ordered',
        'already_received' => 'Already received',
        'outstanding' => 'Outstanding',
        'receive_now' => 'Received now',
        'batch' => 'Batch',
        'expiry' => 'Expiry date',
    ],

    'errors' => [
        'not_receivable' => 'Goods can only be received against an approved order that is not complete yet.',
        'future_date' => 'The date cannot be in the future.',
        'before_order' => 'The receipt date cannot be before the order date.',
        'invoice_exists' => 'The supplier invoice :number was already booked.',
        'nothing_to_receive' => 'Enter a quantity for at least one item.',
        'invalid_quantity' => 'The quantity ":quantity" is not valid (more than zero, at most four decimals).',
        'line_missing' => 'A line does not belong to this order.',
        'expiry_required' => 'Batch :batch needs an expiry date.',
        'over_receipt' => ':product: only :outstanding is outstanding, but :quantity was entered.',
    ],
];
