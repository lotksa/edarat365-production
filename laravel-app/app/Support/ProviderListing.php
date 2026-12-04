<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProviderListing
{
    public static function filters(Request $request, array $rules = []): array
    {
        return $request->validate($rules + [
            'search' => 'nullable|string|max:160',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);
    }

    public static function response(Builder $query, array $filters, callable $serialize, array $stats): JsonResponse
    {
        $page = $query->paginate($filters['per_page'] ?? 10);

        return response()->json([
            'data' => $page->getCollection()->map($serialize)->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
            'stats' => $stats,
        ]);
    }
}
