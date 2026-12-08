<?php

namespace App\Enums;

/**
 * How printed rims coming back from an outside press were printed; each takes its own share of waste.
 */
enum PrintColour: string
{
    case FourColour = 'four';
    case SingleColour = 'single';

    public function label(): string
    {
        return match ($this) {
            self::FourColour => __('Four colour'),
            self::SingleColour => __('Single colour'),
        };
    }

    /**
     * Waste as a percent of the rims returned.
     */
    public function wastePercent(): float
    {
        return match ($this) {
            self::FourColour => 3.0,
            self::SingleColour => 2.0,
        };
    }
}
