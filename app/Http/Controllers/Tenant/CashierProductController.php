<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\ApiErrorCode;
use App\Exceptions\ShiftException;
use App\Http\Controllers\Controller;
use App\Services\CashierCatalogService;
use App\Services\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Item lookup for the cashier screen, scoped to the warehouse of the open shift of whoever is asking: a search by name,
 * SKU or barcode, or the current state of the units already in the cart (`?units[]=`). With `?for=tinting` (the tinting
 * window, and the tinted lines of the cart) a search finds only the tinting category, and items are offered even when
 * none of their units is sold directly.
 */
class CashierProductController extends Controller
{
    /** A search that is still not found after this many pages needs a better term, not more pages. */
    private const MAX_PAGE = 25;

    public function __invoke(Request $request, ShiftService $shiftService, CashierCatalogService $catalog): JsonResponse
    {
        $shift = $shiftService->openShiftOfRequester($request);

        if ($shift === null) {
            return response()->json([
                'code' => ApiErrorCode::ShiftNotOpen->value,
                'message' => 'Buka shift dulu sebelum mencari barang. '.ShiftException::AWAITING_REVIEW_HINT,
                'more_info' => 'Pencarian barang kasir memakai gudang dari shift yang sedang terbuka.',
            ], Response::HTTP_CONFLICT);
        }

        $warehouseId = $shift->register->warehouse_id;
        $isForTinting = $request->query('for') === 'tinting';

        // Units asked for by id are the cart being brought up to date; otherwise it is a search.
        if ($request->has('units')) {
            return response()->json(['data' => $catalog->forUnits($warehouseId, array_map('intval', (array) $request->input('units')), $isForTinting)]);
        }

        $found = $catalog->search($warehouseId, $request->string('q')->toString(), $isForTinting, min($request->integer('page', 1), self::MAX_PAGE), $request->string('sort')->limit(40, '')->toString());

        return response()->json(['data' => $found['items'], 'has_more' => $found['has_more']]);
    }
}
