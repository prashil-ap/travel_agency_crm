<?php

namespace App\Domain\TravelServices;

use App\Domain\Modules\Module;
use App\Domain\TravelServices\Models\HotelStay;
use App\Domain\TravelServices\Models\InsurancePolicy;
use App\Domain\TravelServices\Models\PackageBooking;
use App\Domain\TravelServices\Models\Transfer;
use App\Domain\TravelServices\Models\VisaApplication;
use InvalidArgumentException;

/**
 * Registry of optional travel service modules. Adding a module = one entry here + a detail
 * model/table + a resource; the financial core, history and permissions are shared.
 */
final class ServiceTypes
{
    /** @var array<string, ServiceType>|null */
    private static ?array $types = null;

    /** @return array<string, ServiceType> keyed by Module value */
    public static function all(): array
    {
        return self::$types ??= [
            Module::Hotels->value => new ServiceType(
                Module::Hotels, 'Hotel booking', 'hotel', 'HTL-', 'hotels', 'hotelStay', HotelStay::class,
                rules: [
                    'hotel_name' => 'required|string|max:255', 'city' => 'required|string|max:120', 'country' => 'nullable|string|size:2',
                    'rooms' => 'required|integer|min:1|max:99', 'room_type' => 'nullable|string|max:100',
                    'board_basis' => 'nullable|in:RO,BB,HB,FB,AI', 'adults' => 'required|integer|min:1|max:99',
                    'children' => 'nullable|integer|min:0|max:99', 'confirmation_number' => 'nullable|string|max:60',
                ],
                endDateRequired: true, endDateLabel: 'Check-out must be after check-in.', endAfterStart: true,
            ),
            Module::Visas->value => new ServiceType(
                Module::Visas, 'Visa application', 'visa', 'VIS-', 'visas', 'visaApplication', VisaApplication::class,
                rules: [
                    'traveller_id' => 'nullable|integer', 'applicant_name' => 'required|string|max:255',
                    'applicant_nationality' => 'nullable|string|size:2', 'passport_number' => 'nullable|alpha_num|max:20',
                    'destination_country' => 'required|string|size:2', 'visa_type' => 'required|string|max:60',
                    'entry_type' => 'required|in:single,multiple', 'duration_days' => 'nullable|integer|min:1|max:3650',
                    'application_date' => 'required|date', 'government_reference' => 'nullable|string|max:60',
                    'valid_from' => 'nullable|date', 'valid_until' => 'nullable|date|after_or_equal:valid_from',
                    'required_documents' => 'nullable|array', 'required_documents.*.name' => 'required|string|max:120',
                    'required_documents.*.received' => 'boolean',
                ],
            ),
            Module::Tours->value => new ServiceType(
                Module::Tours, 'Tour package', 'tour', 'TUR-', 'tours', 'package', PackageBooking::class,
                rules: self::packageRules(), endDateRequired: true, endDateLabel: 'End date cannot be before the start date.',
            ),
            Module::Holidays->value => new ServiceType(
                Module::Holidays, 'Holiday package', 'holiday', 'HOL-', 'holidays', 'package', PackageBooking::class,
                rules: self::packageRules(), endDateRequired: true, endDateLabel: 'Return date cannot be before departure.',
            ),
            Module::Insurance->value => new ServiceType(
                Module::Insurance, 'Travel insurance', 'insurance', 'INS-', 'insurance', 'insurancePolicy', InsurancePolicy::class,
                rules: [
                    'policy_number' => 'nullable|string|max:60', 'plan_name' => 'required|string|max:255',
                    'coverage_area' => 'nullable|string|max:60', 'insured_count' => 'required|integer|min:1|max:99',
                ],
                endDateRequired: true, endDateLabel: 'Cover end date cannot be before the start date.',
            ),
            Module::Transport->value => new ServiceType(
                Module::Transport, 'Transfer', 'transfer', 'TRF-', 'transport', 'transfer', Transfer::class,
                rules: [
                    'pickup_location' => 'required|string|max:255', 'dropoff_location' => 'required|string|max:255|different:pickup_location',
                    'pickup_at' => 'required|date', 'vehicle_type' => 'nullable|string|max:60',
                    'passengers' => 'required|integer|min:1|max:99', 'driver_details' => 'nullable|string|max:255',
                ],
            ),
        ];
    }

    public static function get(Module|string $module): ServiceType
    {
        $key = $module instanceof Module ? $module->value : $module;

        return self::all()[$key] ?? throw new InvalidArgumentException("{$key} is not a travel service module.");
    }

    /** @return list<string> */
    public static function permissionPrefixes(): array
    {
        return array_values(array_map(fn (ServiceType $t) => $t->permissionPrefix, self::all()));
    }

    private static function packageRules(): array
    {
        return [
            'package_name' => 'required|string|max:255', 'destination' => 'required|string|max:255', 'country' => 'nullable|string|size:2',
            'adults' => 'required|integer|min:1|max:99', 'children' => 'nullable|integer|min:0|max:99',
            'inclusions' => 'nullable|string|max:5000', 'itinerary' => 'nullable|string|max:20000',
        ];
    }
}
