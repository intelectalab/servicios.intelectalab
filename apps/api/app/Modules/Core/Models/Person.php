<?php

namespace App\Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

class Person extends Model
{
    protected $table = 'persons';

    protected $primaryKey = 'party_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'party_id',
        'given_names',
        'family_name',
        'paternal_surname',
        'maternal_surname',
        'names_need_review',
        'document_type',
        'document_number',
        'birth_date',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
        'birth_date' => 'date',
        'names_need_review' => 'boolean',
    ];

    /**
     * Nombre al estilo peruano: «Paterno Materno, Nombres». Para listados, exportaciones y
     * documentos; los saludos usan el orden de siempre («Nombres Paterno»).
     */
    public static function formalName(?string $given, ?string $family): string
    {
        $given = trim((string) $given);
        $family = trim((string) $family);

        return $family === '' ? $given : ($given === '' ? $family : "{$family}, {$given}");
    }

    public function getFormalNameAttribute(): string
    {
        return self::formalName($this->given_names, $this->family_name);
    }

    public function party()
    {
        return $this->belongsTo(Party::class, 'party_id');
    }
}