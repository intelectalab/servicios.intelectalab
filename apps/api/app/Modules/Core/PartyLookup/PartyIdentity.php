<?php

namespace App\Modules\Core\PartyLookup;

/**
 * Datos públicos de un RUC o un DNI, tal como los devuelve el padrón.
 *
 * Son datos de consulta, no un alta: quien los pide todavía tiene que guardar el cliente o el
 * proveedor. Por eso esto no es un modelo ni toca la base de datos.
 */
class PartyIdentity
{
    public function __construct(
        /** RUC o DNI consultado, ya sin espacios ni guiones. */
        public readonly string $documentNumber,
        /** `RUC` o `DNI`. */
        public readonly string $documentType,
        /** Razón social de la empresa, o el nombre completo de la persona. */
        public readonly string $name,
        /** Nombre comercial, solo si el padrón lo trae y es distinto de la razón social. */
        public readonly ?string $tradeName = null,
        /** Dirección fiscal, si el padrón la trae. */
        public readonly ?string $address = null,
        /** Estado en el padrón: ACTIVO, BAJA DE OFICIO, etc. Texto del padrón, sin traducir. */
        public readonly ?string $status = null,
        /** Condición de domicilio: HABIDO, NO HABIDO, etc. */
        public readonly ?string $condition = null,
        /** Nombres y apellidos por separado, solo para DNI (el alta de persona los pide así). */
        public readonly ?string $givenNames = null,
        /** Los dos apellidos juntos («Paterno Materno»). */
        public readonly ?string $familyName = null,
        /** Cada apellido en su caja, como la ficha de persona. */
        public readonly ?string $paternalSurname = null,
        public readonly ?string $maternalSurname = null,
    ) {}

    /**
     * Lo que ve la pantalla. `name` siempre viene; el resto puede faltar según el proveedor.
     */
    public function toArray(): array
    {
        return array_filter([
            'document_type' => $this->documentType,
            'document_number' => $this->documentNumber,
            'name' => $this->name,
            'trade_name' => $this->tradeName,
            'address' => $this->address,
            'status' => $this->status,
            'condition' => $this->condition,
            'given_names' => $this->givenNames,
            'family_name' => $this->familyName,
            'paternal_surname' => $this->paternalSurname,
            'maternal_surname' => $this->maternalSurname,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Si conviene avisar antes de facturarle: de baja en el padrón o con domicilio no habido.
     *
     * No bloquea nada — la decisión es del área contable — pero la pantalla lo muestra, porque
     * una factura a un RUC de baja es un problema que se descubre tarde.
     */
    public function hasTaxWarning(): bool
    {
        $status = strtoupper((string) $this->status);
        $condition = strtoupper((string) $this->condition);

        return ($status !== '' && ! str_contains($status, 'ACTIVO'))
            || ($condition !== '' && str_contains($condition, 'NO HABIDO'));
    }
}
