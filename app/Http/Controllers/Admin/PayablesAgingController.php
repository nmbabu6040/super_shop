<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Services\Purchasing\PayablesAgingService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PayablesAgingController extends Controller
{
    public function __invoke(Request $request, PayablesAgingService $aging): View
    {
        Gate::authorize('viewReports', JournalEntry::class);

        $asOfText = $request->query('as_of');
        $asOf = is_string($asOfText) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOfText) === 1
            ? CarbonImmutable::parse($asOfText)
            : CarbonImmutable::today();

        return view('admin.purchasing.payments.aging', [
            'report' => $aging->report($asOf),
            'asOf' => $asOf->format('Y-m-d'),
            'buckets' => PayablesAgingService::BUCKETS,
        ]);
    }
}
