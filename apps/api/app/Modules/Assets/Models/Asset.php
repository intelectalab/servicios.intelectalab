<?php

namespace App\Modules\Assets\Models;

use App\Models\Concerns\ScopedByAccess;
use Illuminate\Database\Eloquent\Model;

/**
 * Activo fijo (Finanzas → Activos fijos). Se consulta por este modelo para que el alcance del rol
 * (lo propio = lo que la persona tiene a su cargo o registró, su sede o toda la empresa) se aplique
 * solo. Las escrituras van por la base (DB::table) dentro de cada operación.
 */
class Asset extends Model
{
    use ScopedByAccess;

    /** Recurso cuyo alcance limita qué registros se ven. */
    public const ACCESS_RESOURCE = 'assets';

    protected $table = 'ast_assets';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];
}
