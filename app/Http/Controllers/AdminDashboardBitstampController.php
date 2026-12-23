<?php

namespace App\Http\Controllers;

use App\Services\BitstampDashboardValue;
use App\Services\BitstampException;
use Illuminate\Http\JsonResponse;

class AdminDashboardBitstampController extends Controller
{
    public function show(BitstampDashboardValue $portfolio): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];

        try {
            return response()->json(['bitstamp' => $portfolio->current()], headers: $headers);
        } catch (BitstampException) {
            return response()->json(['message' => 'Bitstamp-Wert derzeit nicht verfügbar.'], 503, $headers);
        }
    }
}
