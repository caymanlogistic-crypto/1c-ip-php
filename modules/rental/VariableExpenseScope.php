<?php
declare(strict_types=1);

namespace Modules\Rental;

enum VariableExpenseScope: string
{
    case First = 'variable-1';
    case Second = 'variable-2';

    public static function fromInput(mixed $value): self
    {
        if ($value === null) return self::First;
        return is_string($value) && self::tryFrom($value)
            ? self::from($value)
            : throw new \RuntimeException('Часть переменных расходов не найдена.', 422);
    }

    public function namespace(string $namespace): string
    {
        return $this === self::First ? $namespace : $namespace.'_part_two';
    }

    public function title(): string
    {
        return $this === self::First ? 'Переменные расходы · часть 1' : 'Переменные расходы · часть 2';
    }
}
