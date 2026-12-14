<?php

namespace App\Enums;

enum StatutAttachement: string
{
    use EnumHelpers;

    case Brouillon = 'brouillon';
    case Valide = 'valide';

    public function label(): string
    {
        return match ($this) {
            self::Brouillon => 'Brouillon',
            self::Valide => 'Validé',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Brouillon => 'amber',
            self::Valide => 'green',
        };
    }
}
