<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MasterConveyorRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Nama conveyor milik e-Kanban (unik di antara conveyor yang belum dihapus)
            // dan status aktif diatur di sini. Kapasitas tetap milik SIREP dan hanya
            // ditulis oleh Sync Conveyor SIREP.
            'conveyor' => [
                'required', 'string', 'max:255',
                Rule::unique('master_conveyor', 'conveyor')
                    ->ignore($this->route('master_conveyor'))
                    ->whereNull('deleted_at'),
            ],
            'is_active' => ['required', 'boolean'],
            'master_area_id' => ['nullable', 'exists:master_area,id'],
            'sirep_conveyor_code' => ['nullable', 'string', 'max:50'],
            'pallet_qty' => ['nullable', 'integer', 'min:1'],
            'shift_start' => ['required', 'integer', 'in:1,2'],
            'family_ids' => ['nullable', 'array'],
            'family_ids.*' => ['exists:master_family,id'],
        ];
    }

    /** Nama dibersihkan dari spasi di tepi sebelum diperiksa keunikannya. */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'conveyor' => trim((string) $this->input('conveyor')),
            'sirep_conveyor_code' => $this->filled('sirep_conveyor_code') ? trim((string) $this->input('sirep_conveyor_code')) : null,
        ]);
    }

    /**
     * Get custom attributes for validator errors.
     */
    public function attributes(): array
    {
        return [
            'conveyor' => 'Conveyor',
            'is_active' => 'Status',
            'master_area_id' => 'Area',
            'sirep_conveyor_code' => 'Nama di SIREP',
            'pallet_qty' => 'Pallet Qty',
            'shift_start' => 'Mulai Shift',
            'family_ids' => 'Family',
        ];
    }
}
