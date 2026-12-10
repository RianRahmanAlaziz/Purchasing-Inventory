<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Support;

use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class OperationalCalendarInput
{
    public static function calendarRules(bool $creating): array
    {
        return [
            ...($creating ? ['company_id' => ['required', 'integer', 'min:1']] : []),
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'working_days' => [$creating ? 'sometimes' : 'required', 'array', 'list', 'min:1', 'max:7'],
            'working_days.*' => ['required', 'integer', 'between:1,7', 'distinct'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    public static function holidayRules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:1000,9999'],
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'source_reference' => ['required', 'string', 'min:10', 'max:1000'],
            'verified_complete' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'holidays' => ['present', 'array', 'list', 'max:366'],
            'holidays.*' => ['required', 'array:holiday_date,name'],
            'holidays.*.holiday_date' => ['required', 'string', 'date_format:Y-m-d', 'distinct'],
            'holidays.*.name' => ['required', 'string', 'max:200'],
        ];
    }

    public static function validate(array $data, array $rules): array
    {
        foreach (array_keys($data) as $key) {
            if (! array_key_exists($key, $rules)) {
                throw ValidationException::withMessages([$key => ['Field ini tidak boleh dikirim.']]);
            }
        }
        foreach (['reason', 'source_reference'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        if (isset($data['holidays']) && is_array($data['holidays'])) {
            foreach ($data['holidays'] as $index => $row) {
                if (is_array($row) && isset($row['name']) && is_string($row['name'])) {
                    $data['holidays'][$index]['name'] = trim($row['name']);
                }
            }
        }

        return Validator::make($data, $rules)->validate();
    }

    public static function assertFuture(string $date): void
    {
        if ((int) substr($date, 0, 4) < 1000 || (int) substr($date, 0, 4) > 9999) {
            throw ValidationException::withMessages(['effective_from' => ['Tanggal efektif di luar rentang yang didukung.']]);
        }

        if ($date <= CarbonImmutable::now('Asia/Jakarta')->toDateString()) {
            throw new OperationalCalendarConflict('Tanggal efektif harus setelah hari ini (WIB).');
        }
    }
}
