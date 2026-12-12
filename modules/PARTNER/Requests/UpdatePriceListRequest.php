<?php

namespace Modules\PARTNER\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePriceListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // SQA-094 — update() reused the store request, whose plain unique rule rejects the
        // list's own code, so no pricelist could ever be edited without renaming it. Ignoring
        // self keeps the code unique across lists while letting a list keep its own.
        $rules = (new StorePriceListRequest)->rules();
        $rules['code'] = ['required', 'string', 'max:20', Rule::unique('price_lists', 'code')->ignore($this->route('priceList'))];

        return $rules;
    }
}
