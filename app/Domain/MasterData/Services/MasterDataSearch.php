<?php

namespace App\Domain\MasterData\Services;

use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\MasterData\Models\MasterDataUsage;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Fast server-side autocomplete for airlines and airports (no external APIs).
 * Ranking: exact IATA > exact ICAO > name/city prefix > contains, boosted by how often this
 * tenant has selected the record.
 */
class MasterDataSearch
{
    public const AIRLINE = 'airline';

    public const AIRPORT = 'airport';

    private const CANDIDATES = 60;

    public function __construct(private TenantContext $context) {}

    /** @return array<int, string> id => label */
    public function airlines(string $term, int $limit = 15): array
    {
        return $this->search(self::AIRLINE, Airline::query(), $term, $limit, ['name']);
    }

    /** @return array<int, string> id => label */
    public function airports(string $term, int $limit = 15): array
    {
        return $this->search(self::AIRPORT, Airport::query(), $term, $limit, ['name', 'city']);
    }

    public function recordUsage(Model $record): void
    {
        $type = $record instanceof Airline ? self::AIRLINE : ($record instanceof Airport ? self::AIRPORT : null);
        if (! $type || ! $this->context->has()) {
            return;
        }

        DB::table('master_data_usage')->upsert(
            [['tenant_id' => $this->context->id(), 'type' => $type, 'record_id' => $record->getKey(), 'uses' => 1, 'last_used_at' => now()]],
            ['tenant_id', 'type', 'record_id'],
            ['uses' => DB::raw('uses + 1'), 'last_used_at' => now()],
        );
    }

    /** @param list<string> $textColumns */
    private function search(string $type, Builder $query, string $term, int $limit, array $textColumns): array
    {
        $term = trim($term);
        $upper = strtoupper($term);
        $query->where('is_active', true);

        if ($term === '') {
            $usage = $this->usageMap($type);
            arsort($usage);
            $ids = array_slice(array_keys($usage), 0, $limit);
            $records = $ids ? (clone $query)->whereKey($ids)->get()->sortBy(fn ($r) => array_search($r->id, $ids)) : collect();
            if ($records->count() < $limit) {
                $records = $records->concat((clone $query)->whereKeyNot($ids)->orderBy('name')->limit($limit - $records->count())->get());
            }

            return $records->mapWithKeys(fn ($r) => [$r->id => $r->label()])->all();
        }

        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);

        $candidates = $query->where(function (Builder $q) use ($upper, $like, $textColumns) {
            $q->where('iata_code', $upper)->orWhere('icao_code', $upper);
            foreach ($textColumns as $column) {
                $q->orWhere($column, 'like', "%{$like}%");
            }
        })->limit(self::CANDIDATES)->get();

        $usage = $this->usageMap($type, $candidates->pluck('id')->all());
        $lower = mb_strtolower($term);

        return $candidates
            ->map(function ($r) use ($upper, $lower, $usage, $textColumns) {
                $score = 0;
                if ($r->iata_code === $upper) {
                    $score += 1000;
                } elseif ($r->icao_code === $upper) {
                    $score += 900;
                }
                foreach ($textColumns as $column) {
                    $value = mb_strtolower((string) $r->{$column});
                    if (str_starts_with($value, $lower)) {
                        $score += 300;
                    } elseif (str_contains($value, $lower)) {
                        $score += 100;
                    }
                }
                $score += min($usage[$r->id] ?? 0, 100) * 3;

                return ['record' => $r, 'score' => $score];
            })
            ->sortBy([['score', 'desc'], [fn ($a, $b) => strcmp($a['record']->name, $b['record']->name)]])
            ->take($limit)
            ->mapWithKeys(fn ($x) => [$x['record']->id => $x['record']->label()])
            ->all();
    }

    /** @return array<int, int> record id => uses */
    private function usageMap(string $type, ?array $ids = null): array
    {
        if (! $this->context->has()) {
            return [];
        }

        return MasterDataUsage::where('type', $type)
            ->when($ids !== null, fn ($q) => $q->whereIn('record_id', $ids))
            ->when($ids === null, fn ($q) => $q->orderByDesc('uses')->limit(100))
            ->pluck('uses', 'record_id')->all();
    }
}
