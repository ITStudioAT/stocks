<?php

namespace App\Http\Controllers;

use App\Models\Depot;
use App\Services\DepotYearArchive;
use App\Services\DepotYearValuation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminDepotYearArchiveController extends Controller
{
    public function __construct(private readonly DepotYearArchive $archive) {}

    public function index(Request $request): JsonResponse
    {
        return $this->privateJson([
            'depots' => Depot::query()->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'is_active'])->all(),
            'current_year' => DepotYearValuation::currentYear(),
            'can_manage' => $request->user()->hasRole('super_admin'),
        ]);
    }

    public function years(Depot $depot): JsonResponse
    {
        return $this->privateJson(['years' => $this->archive->years($depot)]);
    }

    public function show(Depot $depot, int $year): JsonResponse
    {
        return $this->privateJson($this->archive->detail($depot, $year));
    }

    public function prepare(Request $request, Depot $depot, int $year): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $this->archive->prepare($depot, $year, $validated['reason'] ?? null);

        return $this->show($depot, $year);
    }

    public function approve(Request $request, Depot $depot, int $year): JsonResponse
    {
        $validated = $request->validate(['proposal_id' => ['required', 'integer', 'min:1']]);
        $this->archive->approve($depot, $year, (int) $validated['proposal_id'], $request->user());

        return $this->show($depot, $year);
    }

    /** @param array<string, mixed> $data */
    private function privateJson(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
