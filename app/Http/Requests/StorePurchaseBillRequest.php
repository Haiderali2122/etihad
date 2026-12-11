<?php

namespace App\Http\Requests;

use App\Enums\PartyKind;
use App\Models\Party;
use App\Support\OtherOption;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Add purchase: one supplier's bill with any number of rows (item, quantity, rate). Every row goes into stock.
 */
class StorePurchaseBillRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The supplier is typed or picked (a new name is added to Parties as a supplier); empty rows are dropped.
     */
    protected function prepareForValidation(): void
    {
        $supplier = trim((string) preg_replace('/\s+/u', ' ', (string) $this->input('supplier_name')));
        if ($supplier !== '') {
            $this->merge(['party_id' => OtherOption::findOrCreate(Party::class, $supplier, ['kind' => PartyKind::Supplier, 'is_active' => true])->getKey()]);
        }

        $rows = collect((array) $this->input('items', []))
            ->filter(fn ($row) => is_array($row) && collect(['item', 'quantity', 'rate'])->contains(fn ($f) => trim((string) ($row[$f] ?? '')) !== ''))
            ->map(fn (array $row) => ['item' => trim((string) preg_replace('/\s+/u', ' ', (string) ($row['item'] ?? '')))] + $row)
            ->values()->all();
        $this->merge(['items' => $rows]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'purchased_on' => ['required', 'date', 'before_or_equal:today'],
            'party_id' => ['required', 'exists:parties,id'],
            'bill_no' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:255'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:8192'],
            'paid_now' => ['nullable', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item' => ['required', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.rate' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'party_id.required' => __('Type or pick the supplier.'),
            'items.required' => __('Add at least one item with its quantity and rate.'),
            'items.*.item.required' => __('Row :position: type or pick the item.'),
            'items.*.quantity.required' => __('Row :position: enter the quantity.'),
            'items.*.quantity.min' => __('Row :position: enter the quantity.'),
            'items.*.rate.required' => __('Row :position: enter the rate.'),
        ];
    }
}
