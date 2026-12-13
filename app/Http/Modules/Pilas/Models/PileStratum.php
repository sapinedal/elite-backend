<?php

namespace App\Http\Modules\Pilas\Models;

use Illuminate\Database\Eloquent\Model;

/** Estrato del perfil geotécnico de una torre. */
class PileStratum extends Model
{
    protected $table = 'pile_strata';

    protected $fillable = ['tower_id', 'name', 'depth_start', 'depth_end', 'color', 'pattern', 'sort'];

    protected $casts = [
        'depth_start' => 'float',
        'depth_end' => 'float',
        'sort' => 'integer',
    ];
}
