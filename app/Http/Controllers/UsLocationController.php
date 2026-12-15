<?php

namespace App\Http\Controllers;

use App\Models\UsCityPostalCode;
use App\Support\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UsLocationController extends Controller
{
    public function states(): JsonResponse
    {
        return response()->json($this->cachedStates());
    }

    public function citiesByState(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'state' => 'required|string|max:120',
        ]);

        $stateCode = $this->resolveStateCode((string) $validated['state']);

        return response()->json($stateCode === null ? [] : $this->cachedCities($stateCode));
    }

    public function postalCodeByCityState(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'city' => 'required|string|max:120',
            'state' => 'required|string|max:120',
        ]);

        $stateCode = $this->resolveStateCode((string) $validated['state']);
        $city = mb_strtolower(trim((string) $validated['city']));

        $record = $stateCode === null ? null : ($this->cachedPostalCodes($stateCode)[$city] ?? null);

        if (! $record) {
            return response()->json([
                'message' => 'No postal code found for the provided city/state.',
            ], 404);
        }

        return response()->json($record);
    }

    /** @return array<int, array{state_code: string, state_name: string}> */
    private function cachedStates(): array
    {
        return StorefrontCache::remember(UsCityPostalCode::class, 'locations.states', fn () => UsCityPostalCode::query()
            ->select(['state_code', 'state_name'])
            ->distinct()
            ->orderBy('state_name')
            ->get()
            ->map(static fn (UsCityPostalCode $row): array => [
                'state_code' => $row->state_code,
                'state_name' => $row->state_name,
            ])
            ->values());
    }

    /**
     * Code of the state given by its 2-letter code or its name, or null when no such state is stored
     * (then there is nothing to look up in MySQL).
     */
    private function resolveStateCode(string $state): ?string
    {
        $state = trim($state);

        foreach ($this->cachedStates() as $row) {
            $matches = strlen($state) === 2
                ? strtoupper($state) === strtoupper((string) $row['state_code'])
                : mb_strtolower($state) === mb_strtolower((string) $row['state_name']);

            if ($matches) {
                return (string) $row['state_code'];
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private function cachedCities(string $stateCode): array
    {
        return StorefrontCache::remember(UsCityPostalCode::class, 'locations.cities.' . $stateCode, fn () => UsCityPostalCode::query()
            ->select('city')
            ->distinct()
            ->where('state_code', $stateCode)
            ->orderBy('city')
            ->pluck('city')
            ->values());
    }

    /**
     * The state's cities (lower case) with their lowest postal code.
     *
     * @return array<string, array{city: string, state_code: string, state_name: string, postal_code: string}>
     */
    private function cachedPostalCodes(string $stateCode): array
    {
        return StorefrontCache::remember(UsCityPostalCode::class, 'locations.postal_codes.' . $stateCode, function () use ($stateCode): array {
            $records = [];

            UsCityPostalCode::query()
                ->where('state_code', $stateCode)
                ->orderBy('postal_code')
                ->get(['city', 'state_code', 'state_name', 'postal_code'])
                ->each(function (UsCityPostalCode $row) use (&$records): void {
                    $records[mb_strtolower((string) $row->city)] ??= [
                        'city' => $row->city,
                        'state_code' => $row->state_code,
                        'state_name' => $row->state_name,
                        'postal_code' => $row->postal_code,
                    ];
                });

            return $records;
        });
    }
}
