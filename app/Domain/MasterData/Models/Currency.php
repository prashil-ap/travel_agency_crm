<?php

namespace App\Domain\MasterData\Models;

use Illuminate\Database\Eloquent\Model;

/** Global ISO 4217 currency list (platform-managed). */
class Currency extends Model
{
    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['code', 'name', 'symbol', 'decimal_places', 'is_active'];

    protected function casts(): array
    {
        return ['decimal_places' => 'integer', 'is_active' => 'boolean'];
    }

    public static function decimalsFor(string $code): int
    {
        static $cache = [];

        return $cache[$code] ??= (int) (static::query()->whereKey($code)->value('decimal_places') ?? 2);
    }

    /** @return array<string, string> code => "OMR – Omani Rial" */
    public static function options(): array
    {
        return static::where('is_active', true)->orderBy('code')->get()
            ->mapWithKeys(fn (Currency $c) => [$c->code => "{$c->code} – {$c->name}"])->all();
    }
}
