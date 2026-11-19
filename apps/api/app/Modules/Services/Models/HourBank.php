<?php

namespace App\Modules\Services\Models;

use Illuminate\Database\Eloquent\Model;

/** Bolsa de horas (para filtrar por el alcance del rol con AccessScope). */
class HourBank extends Model
{
    protected $table = 'hour_banks';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];
}
