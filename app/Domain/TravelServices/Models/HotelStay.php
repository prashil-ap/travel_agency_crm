<?php

namespace App\Domain\TravelServices\Models;

class HotelStay extends ServiceDetail
{
    protected $fillable = ['service_booking_id', 'hotel_name', 'city', 'country', 'rooms', 'room_type', 'board_basis', 'adults', 'children', 'confirmation_number'];

    protected function casts(): array
    {
        return ['rooms' => 'integer', 'adults' => 'integer', 'children' => 'integer'];
    }
}
