<?php

namespace App\Modules\Crm\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Nombres y apellidos por separado. person_name (todo junto) queda para quien aún lo
            // mande así: la base lo guarda entero en el apellido paterno y marca el lead «por revisar».
            'given_names' => ['nullable', 'string', 'max:255'],
            'paternal_surname' => ['nullable', 'string', 'max:255'],
            'maternal_surname' => ['nullable', 'string', 'max:255'],
            'person_name' => ['nullable', 'string', 'max:255'],
            'organization_name' => ['nullable', 'string', 'max:255'],
            'position' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'interest' => ['nullable', 'string', 'max:255'],
            'source_id' => ['required', 'uuid'],
            'campaign_id' => ['nullable', 'uuid'],
            'campaign_consent' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.email' => 'Correo inválido.',
            'source_id.required' => 'Indica la fuente.',
        ];
    }
}
