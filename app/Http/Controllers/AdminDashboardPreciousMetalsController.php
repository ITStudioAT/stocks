<?php

namespace App\Http\Controllers;

use App\Services\PreciousMetalQuotes;
use Illuminate\Http\JsonResponse;

class AdminDashboardPreciousMetalsController extends Controller
{
    public function show(PreciousMetalQuotes $quotes): JsonResponse
    {
        return response()->json(['quotes' => $quotes->current()]);
    }
}
