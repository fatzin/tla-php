<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
class StoreOrder extends FormRequest
{
    public function authorize(): bool { return !$this->user()->is_blocked; }
    public function rules(): array { return ['items' => ['required', 'array', 'min:1'], 'items.*' => ['integer', 'min:1']]; }
    public function messages(): array { return ['items.required' => 'Nothing was ordered.']; }
}
