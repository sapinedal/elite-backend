<?php

namespace App\Http\Modules\Pilas\Models;

use Illuminate\Database\Eloquent\Model;

/** Material (elemento del suelo) del catálogo que se elige al registrar una jornada de excavación. */
class PileMaterial extends Model
{
    protected $table = 'pile_materials';

    protected $fillable = ['name', 'color', 'description', 'is_active', 'sort'];

    protected $casts = [
        'is_active' => 'boolean',
        'sort' => 'integer',
    ];

    public function logs()
    {
        return $this->hasMany(PileProgressLog::class, 'material_id');
    }
}
