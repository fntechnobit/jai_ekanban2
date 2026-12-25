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
        // Edit dari halaman versi lama yang masih terbuka belum mengirim nama dan status.
        $wajib = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];

        return [
            // Nama conveyor milik e-Kanban, unik di antara conveyor yang belum dihapus.
            'conveyor' => [
                ...$wajib, 'string', 'max:255',
                Rule::unique('master_conveyor', 'conveyor')
                    ->ignore($this->route('master_conveyor'))
                    ->whereNull('deleted_at'),
            ],
            'is_active' => [...$wajib, 'boolean'],
            'master_area_id' => ['nullable', 'exists:master_area,id'],
            'sirep_conveyor_code' => ['nullable', 'string', 'max:50'],
            // Diisi manual di sini atau ditarik lewat Sync SIREP. Kosong = tidak bisa dijadwalkan.
            'capacity' => ['nullable', 'required_with:overtime_capacity', 'integer', 'min:1', 'max:1000000'],
            'overtime_capacity' => array_merge(
                ['nullable', 'integer', 'min:1', 'max:1000000'],
                is_numeric($this->input('capacity')) ? ['gte:capacity'] : []
            ),
            'pallet_qty' => ['nullable', 'integer', 'min:1'],
            'shift_start' => ['required', 'integer', 'in:1,2'],
            'family_ids' => ['nullable', 'array'],
            'family_ids.*' => ['exists:master_family,id'],
        ];
    }

    /** Nama dibersihkan dari spasi di tepi sebelum diperiksa keunikannya. */
    protected function prepareForValidation(): void
    {
        if ($this->has('conveyor')) {
            $this->merge(['conveyor' => trim((string) $this->input('conveyor'))]);
        }

        $this->merge([
            'sirep_conveyor_code' => $this->filled('sirep_conveyor_code') ? trim((string) $this->input('sirep_conveyor_code')) : null,
        ]);
    }

    public function messages(): array
    {
        return [
            'capacity.required_with' => 'Kapasitas normal wajib diisi bila kapasitas lembur diisi.',
            'overtime_capacity.gte'  => 'Kapasitas lembur tidak boleh lebih kecil dari kapasitas normal.',
        ];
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
            'capacity' => 'Kapasitas normal',
            'overtime_capacity' => 'Kapasitas lembur',
            'pallet_qty' => 'Pallet Qty',
            'shift_start' => 'Mulai Shift',
            'family_ids' => 'Family',
        ];
    }
}
