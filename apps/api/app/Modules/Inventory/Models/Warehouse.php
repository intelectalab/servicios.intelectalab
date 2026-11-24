<?php

namespace App\Modules\Inventory\Models;

use App\Models\Concerns\ScopedByAccess;
use Illuminate\Database\Eloquent\Model;

/**
 * Almacén (Inventario → Almacenes). Se consulta por este modelo para que el alcance del rol se
 * aplique solo: lo propio es el almacén que la persona custodia (el móvil del técnico) o creó; la
 * sede, los almacenes de su sede. El stock, el kárdex, los traslados y las tomas se filtran por
 * los almacenes que la persona alcanza. Las escrituras van por la base (DB::table).
 */
class Warehouse extends Model
{
    use ScopedByAccess;

    public const ACCESS_RESOURCE = 'inventory';

    protected $table = 'inv_warehouses';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['active' => 'boolean'];
}
