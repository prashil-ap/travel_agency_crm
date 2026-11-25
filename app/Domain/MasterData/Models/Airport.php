<?php

namespace App\Domain\MasterData\Models;

use App\Domain\MasterData\Concerns\SharedCatalogue;
use Illuminate\Database\Eloquent\Model;

class Airport extends Model
{
    use SharedCatalogue;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'iata_code', 'icao_code', 'city', 'country', 'timezone', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected function setIataCodeAttribute(?string $value): void
    {
        $this->attributes['iata_code'] = $value ? strtoupper(trim($value)) : null;
    }

    protected function setIcaoCodeAttribute(?string $value): void
    {
        $this->attributes['icao_code'] = $value ? strtoupper(trim($value)) : null;
    }

    /** "MCT – Muscat International Airport, Muscat" */
    public function label(): string
    {
        return ($this->iata_code ? "{$this->iata_code} – " : '')."{$this->name}, {$this->city}";
    }
}
