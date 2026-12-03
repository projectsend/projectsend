<?php

declare(strict_types=1);

namespace App\Support\Concerns;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

trait ValidatesIntegerRouteKeys
{
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $key = (string) $value;
        $column = Str::afterLast($field ?? $this->getRouteKeyName(), '.');

        if ($column === $this->getKeyName() && $this->getConnection()->getDriverName() === 'pgsql'
            && (! ctype_digit($key) || filter_var(ltrim($key, '0') ?: '0', FILTER_VALIDATE_INT) === false)) {
            throw (new ModelNotFoundException)->setModel(static::class, [$value]);
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }
}
