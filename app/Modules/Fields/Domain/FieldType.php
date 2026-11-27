<?php

declare(strict_types=1);

namespace App\Modules\Fields\Domain;

/** spec 8.3: the seven custom field types. */
enum FieldType: string
{
    case Text = 'text';
    case Number = 'number';
    case Select = 'select';
    case MultiSelect = 'multi_select';
    case Date = 'date';
    case Person = 'person';
    case Checkbox = 'checkbox';

    public function hasOptions(): bool
    {
        return $this === self::Select || $this === self::MultiSelect;
    }
}
