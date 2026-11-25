<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Platform reference data (currencies, airlines, airports). Safe in production and idempotent:
 * inserts missing records, never overwrites records an administrator has edited, and never
 * touches tenant custom records (tenant_id NOT NULL).
 */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        foreach (require database_path('data/currencies.php') as [$code, $name, $symbol, $decimals]) {
            DB::table('currencies')->insertOrIgnore([
                'code' => $code, 'name' => $name, 'symbol' => $symbol, 'decimal_places' => $decimals,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $existing = DB::table('airlines')->whereNull('tenant_id')->pluck('iata_code')->flip();
        foreach (require database_path('data/airlines.php') as [$name, $iata, $icao, $country]) {
            if (! isset($existing[$iata])) {
                DB::table('airlines')->insert([
                    'tenant_id' => null, 'name' => $name, 'iata_code' => $iata, 'icao_code' => $icao, 'country' => $country,
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        $existing = DB::table('airports')->whereNull('tenant_id')->pluck('iata_code')->flip();
        foreach (require database_path('data/airports.php') as [$name, $iata, $icao, $city, $country, $tz]) {
            if (! isset($existing[$iata])) {
                DB::table('airports')->insert([
                    'tenant_id' => null, 'name' => $name, 'iata_code' => $iata, 'icao_code' => $icao, 'city' => $city,
                    'country' => $country, 'timezone' => $tz, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
