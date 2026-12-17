<?php

namespace App\Http\Modules\Pilas\Models;

use Illuminate\Database\Eloquent\Model;

/** Material (elemento del suelo) del catálogo que se elige al registrar una jornada de excavación. */
class PileMaterial extends Model
{
    protected $table = 'pile_materials';

    public const PATTERNS = ['solid', 'lines', 'dots', 'sand', 'diagonal', 'cross'];

    protected $fillable = ['name', 'color', 'pattern', 'description', 'is_active', 'sort'];

    protected $casts = [
        'is_active' => 'boolean',
        'sort' => 'integer',
    ];

    public function logs()
    {
        return $this->hasMany(PileProgressLog::class, 'material_id');
    }
}
