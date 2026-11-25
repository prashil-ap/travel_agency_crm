<?php

namespace App\Domain\MasterData\Models;

use App\Domain\MasterData\Concerns\SharedCatalogue;
use Illuminate\Database\Eloquent\Model;

class Airline extends Model
{
    use SharedCatalogue;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'iata_code', 'icao_code', 'country', 'is_active'];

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

    /** "Oman Air (WY)" */
    public function label(): string
    {
        return $this->iata_code ? "{$this->name} ({$this->iata_code})" : $this->name;
    }
}
