<?php

namespace App\Http\Controllers;

use App\Models\ForecastRun;
use App\Models\Location;
use App\Weather\Providers\ProviderRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Read-only access to the collected forecasts.
 *
 * By default the daily and hourly endpoints return the latest successful run
 * of each provider; ?issued_on=YYYY-MM-DD returns the run of that day
 * instead. The history endpoint returns every run for one target day, which
 * is how providers and forecast changes are compared.
 */
class ForecastController extends Controller
{
    public function __construct(private readonly ProviderRegistry $providers) {}

    public function locations(): JsonResponse
    {
        return response()->json([
            'data' => Location::orderBy('id')->get(['id', 'name', 'latitude', 'longitude', 'timezone', 'is_active']),
        ]);
    }

    public function runs(Request $request, Location $location): JsonResponse
    {
        $filters = $request->validate([
            'provider' => ['nullable', Rule::in($this->providers->keys())],
            'status' => ['nullable', Rule::in([ForecastRun::STATUS_PENDING, ForecastRun::STATUS_SUCCEEDED, ForecastRun::STATUS_FAILED])],
            'limit' => ['nullable', 'integer', 'between:1,500'],
        ]);

        $runs = $location->forecastRuns()
            ->when($filters['provider'] ?? null, fn ($q, $p) => $q->where('provider', $p))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('issued_on')->orderBy('provider')
            ->limit($filters['limit'] ?? 60)
            ->get(['id', 'provider', 'issued_on', 'status', 'attempts', 'fetched_at', 'error']);

        return response()->json(['data' => $runs]);
    }

    public function daily(Request $request, Location $location): JsonResponse
    {
        $filters = $request->validate($this->runRules() + [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $rows = DB::table('daily_forecasts as d')
            ->join('forecast_runs as r', 'r.id', '=', 'd.forecast_run_id')
            ->whereIn('r.id', $this->selectedRunIds($location, $filters))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('d.valid_on', '>=', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('d.valid_on', '<=', $to))
            ->orderBy('d.valid_on')->orderBy('r.provider')
            ->get(['r.provider', 'r.issued_on', 'd.valid_on', 'd.temperature_min_c', 'd.temperature_max_c', 'd.precipitation_mm']);

        return response()->json(['location' => $this->locationSummary($location), 'data' => $rows->map($this->dailyRow(...))]);
    }

    public function hourly(Request $request, Location $location): JsonResponse
    {
        $filters = $request->validate($this->runRules() + [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $rows = DB::table('hourly_forecasts as h')
            ->join('forecast_runs as r', 'r.id', '=', 'h.forecast_run_id')
            ->whereIn('r.id', $this->selectedRunIds($location, $filters))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('h.valid_at', '>=', CarbonImmutable::parse($from)->utc()))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('h.valid_at', '<=', CarbonImmutable::parse($to)->utc()))
            ->orderBy('h.valid_at')->orderBy('r.provider')
            ->get(['r.provider', 'r.issued_on', 'h.valid_at', 'h.temperature_c', 'h.precipitation_mm']);

        return response()->json([
            'location' => $this->locationSummary($location),
            'data' => $rows->map(fn ($row) => [
                'provider' => $row->provider,
                'issued_on' => $this->date($row->issued_on),
                'valid_at' => CarbonImmutable::parse($row->valid_at, 'UTC')->utc()->toIso8601ZuluString(),
                'temperature_c' => $this->float($row->temperature_c),
                'precipitation_mm' => $this->float($row->precipitation_mm),
            ]),
        ]);
    }

    /**
     * Every forecast that was made for one local day: per provider and per
     * issue day, with the lead time in days. Shows both how much providers
     * disagree and how each one changed its forecast as the day got closer.
     */
    public function history(Request $request, Location $location, string $date): JsonResponse
    {
        $request->merge(['date' => $date])->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'provider' => ['nullable', Rule::in($this->providers->keys())],
        ]);

        $rows = DB::table('daily_forecasts as d')
            ->join('forecast_runs as r', 'r.id', '=', 'd.forecast_run_id')
            ->where('r.location_id', $location->id)
            ->where('r.status', ForecastRun::STATUS_SUCCEEDED)
            ->where('d.valid_on', $date)
            ->when($request->query('provider'), fn ($q, $p) => $q->where('r.provider', $p))
            ->orderBy('r.provider')->orderBy('r.issued_on')
            ->get(['r.provider', 'r.issued_on', 'd.valid_on', 'd.temperature_min_c', 'd.temperature_max_c', 'd.precipitation_mm']);

        $forecasts = $rows->map(function ($row) use ($date) {
            $issuedOn = $this->date($row->issued_on);

            return $this->dailyRow($row) + [
                'lead_days' => (int) CarbonImmutable::parse($issuedOn)->diffInDays(CarbonImmutable::parse($date), false),
            ];
        });

        return response()->json([
            'location' => $this->locationSummary($location),
            'valid_on' => $date,
            'data' => $forecasts->groupBy('provider')->map(fn (Collection $group) => $group->values()),
        ]);
    }

    private function runRules(): array
    {
        return [
            'provider' => ['nullable', Rule::in($this->providers->keys())],
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * The successful runs a daily/hourly request reads from: those issued on
     * ?issued_on, or else the latest successful run of each provider.
     */
    private function selectedRunIds(Location $location, array $filters): Collection
    {
        $runs = ForecastRun::query()
            ->succeeded()
            ->where('location_id', $location->id)
            ->when($filters['provider'] ?? null, fn ($q, $p) => $q->where('provider', $p));

        if ($issuedOn = $filters['issued_on'] ?? null) {
            return $runs->where('issued_on', $issuedOn)->pluck('id');
        }

        return $runs
            ->whereIn(DB::raw('(provider, issued_on)'), function ($q) use ($location) {
                $q->from('forecast_runs')
                    ->select('provider', DB::raw('max(issued_on)'))
                    ->where('location_id', $location->id)
                    ->where('status', ForecastRun::STATUS_SUCCEEDED)
                    ->groupBy('provider');
            })
            ->pluck('id');
    }

    private function locationSummary(Location $location): array
    {
        return $location->only(['id', 'name', 'latitude', 'longitude', 'timezone']);
    }

    private function dailyRow(object $row): array
    {
        return [
            'provider' => $row->provider,
            'issued_on' => $this->date($row->issued_on),
            'valid_on' => $this->date($row->valid_on),
            'temperature_min_c' => $this->float($row->temperature_min_c),
            'temperature_max_c' => $this->float($row->temperature_max_c),
            'precipitation_mm' => $this->float($row->precipitation_mm),
        ];
    }

    private function date(string $value): string
    {
        return substr($value, 0, 10);
    }

    private function float(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
