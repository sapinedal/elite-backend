<?php

namespace App\Http\Modules\Pilas\Models;

use App\Http\Modules\Configuracion\Models\Tower;
use Illuminate\Database\Eloquent\Model;

/** Planta de cimentación de una torre: ejes y profundidades por defecto. */
class PileLayout extends Model
{
    protected $table = 'pile_layouts';

    protected $fillable = ['tower_id', 'axes_x', 'axes_y', 'default_target_depth', 'default_bell_start_depth', 'template'];

    protected $casts = [
        'axes_x' => 'array',
        'axes_y' => 'array',
        'default_target_depth' => 'float',
        'default_bell_start_depth' => 'float',
    ];

    public function tower()
    {
        return $this->belongsTo(Tower::class);
    }
}
