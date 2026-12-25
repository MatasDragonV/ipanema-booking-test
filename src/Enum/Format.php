<?php

namespace App\Enum;

enum Format: string
{
    case Individual = 'individual';
    case Group = 'group';

    public function label(): string
    {
        return self::Group === $this ? 'Групповое' : 'Индивидуальное';
    }
}
