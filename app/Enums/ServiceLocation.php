<?php

namespace App\Enums;

enum ServiceLocation: string
{
    case OnSite = 'on_site';
    case HomeService = 'home_service';
    case HotelService = 'hotel_service';

    public function label(): string
    {
        return match ($this) {
            self::OnSite => 'On-Site',
            self::HomeService => 'Home Service',
            self::HotelService => 'Hotel Service',
        };
    }
}