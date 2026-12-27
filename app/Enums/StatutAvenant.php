<?php

namespace App\Enums;

enum StatutAvenant: string
{
    use EnumHelpers;

    case Brouillon = 'brouillon';
    case Signe = 'signe';

    public function label(): string
    {
        return match ($this) {
            self::Brouillon => 'Brouillon',
            self::Signe => 'Signé',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Brouillon => 'amber',
            self::Signe => 'green',
        };
    }
}
