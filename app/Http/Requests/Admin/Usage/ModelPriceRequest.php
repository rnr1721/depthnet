<?php

namespace App\Http\Requests\Admin\Usage;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class ModelPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Stored to the minute: "same start" must mean the same row
        try {
            $this->merge(['effective_from' => Carbon::parse($this->input('effective_from'))->format('Y-m-d H:i:00')]);
        } catch (\Throwable) {
            // left as is, the date rule reports it
        }
    }

    /** A translation key: the form shows it in the interface language. */
    public function messages(): array
    {
        return ['effective_from.unique' => 'usage_price_exists'];
    }

    public function rules(): array
    {
        $money = ['numeric', 'min:0', 'max:100000'];
        $time  = 'regex:/^([01]\d|2[0-3]):[0-5]\d$/';

        return [
            'provider'          => ['required', 'string', 'max:60'],
            'model'             => ['required', 'string', 'max:191'],
            'effective_from'    => [
                'required',
                'date',
                Rule::unique('model_prices')
                    ->where('provider', $this->input('provider'))
                    ->where('model', $this->input('model'))
                    ->ignore($this->route('price')),
            ],
            'input'             => ['required', ...$money],
            'output'            => ['required', ...$money],
            'cache_read'        => ['nullable', ...$money],
            'cache_write'       => ['nullable', ...$money],
            'peak'              => ['nullable', 'array:timezone,days,windows,except,multiplier'],
            'peak.timezone'     => ['required_with:peak', 'timezone:all'],
            'peak.days'         => ['required_with:peak', 'array', 'min:1'],
            'peak.days.*'       => ['integer', 'between:1,7', 'distinct'],
            'peak.windows'      => ['required_with:peak', 'array', 'min:1', 'max:12'],
            'peak.windows.*'    => ['array', 'size:2'],
            'peak.windows.*.0'  => ['required', $time],
            'peak.windows.*.1'  => ['required', $time, 'different:peak.windows.*.0'],
            'peak.except'       => ['nullable', 'array', 'max:400'],
            'peak.except.*'     => ['date_format:Y-m-d'],
            'peak.multiplier'   => ['required_with:peak', 'numeric', 'gt:0', 'max:100'],
        ];
    }
}
