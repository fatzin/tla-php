<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use TlaPhp\Php\Model;

class StoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        Model::record('steps', 'authorize');

        return $this->user()?->can('create', \App\Models\Order::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        Model::record('steps', 'prepare');
        $this->merge(['quantity' => (int) $this->input('quantity', 1)]);
    }

    public function rules(): array
    {
        Model::record('steps', 'rules');

        return [
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'quantity' => ['required', 'integer', 'min:1', 'max:5'],
            'note' => ['nullable', 'string', 'max:20'],
            'coupon' => ['sometimes', 'string'],
        ];
    }

    public function messages(): array
    {
        return ['quantity.max' => 'At most :max per order.'];
    }

    public function attributes(): array
    {
        return ['product_id' => 'product'];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            Model::record('steps', 'after');
            $product = Product::find($this->input('product_id'));
            if ($product !== null && $product->stock < $this->integer('quantity')) {
                $validator->errors()->add('quantity', 'Not enough stock.');
            }
        }];
    }

    public function passedValidation(): void
    {
        Model::record('steps', 'passed');
    }

    public function failedValidation(Validator $validator): void
    {
        Model::record('steps', 'failed');

        throw new \Illuminate\Validation\ValidationException($validator);
    }
}
