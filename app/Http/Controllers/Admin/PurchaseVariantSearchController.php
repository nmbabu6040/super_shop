<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * JSON search of product variants for the line editor of purchase orders. It also returns the
 * variant's usual cost and VAT rate, so it is limited to those who may create purchase orders.
 */
class PurchaseVariantSearchController extends Controller
{
    private const RESULT_LIMIT = 20;

    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize('create', PurchaseOrder::class);

        $searchTerm = trim((string) $request->query('q', ''));

        if (mb_strlen($searchTerm) < 2) {
            return response()->json([]);
        }

        // % and _ typed by the user are text, not wildcards.
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($searchTerm, 0, 60)) . '%';

        $variants = ProductVariant::query()
            ->with(['product.unit', 'product.taxRate', 'primaryBarcode'])
            ->whereHas('product', fn (Builder $query) => $query->where('is_active', true))
            ->where('is_active', true)
            ->where(function (Builder $query) use ($like): void {
                $query->where('sku', 'like', $like)
                    ->orWhereHas('barcodes', fn (Builder $barcodeQuery) => $barcodeQuery->where('barcode', 'like', $like))
                    ->orWhereHas('product', function (Builder $productQuery) use ($like): void {
                        $productQuery->where('name->en', 'like', $like)->orWhere('name->bn', 'like', $like);
                    });
            })
            ->orderBy('sku')
            ->limit(self::RESULT_LIMIT)
            ->get();

        return response()->json($variants->map(fn (ProductVariant $variant): array => [
            'id' => $variant->getKey(),
            'sku' => $variant->sku,
            'label' => $variant->product->name . ($variant->options ? ' — ' . implode(' / ', $variant->options) : '') . ' · ' . $variant->sku,
            'barcode' => $variant->primaryBarcode?->barcode,
            'unit' => $variant->product->unit?->symbol,
            'cost_price' => bcadd((string) $variant->cost_price, '0', 4),
            'tax_rate' => bcadd((string) ($variant->product->taxRate?->rate ?? '0'), '0', 2),
        ])->values());
    }
}
