<?php

namespace App\Http\Modules\Pilas\Models;

use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** Avance de excavación de una jornada: cota alcanzada y avance neto. */
class PileProgressLog extends Model
{
    protected $table = 'pile_progress_logs';

    protected $fillable = [
        'pile_id', 'date', 'depth_start', 'depth_end', 'advance', 'notes', 'user_id',
        'material_id', 'stone_removal', 'mining_inches', 'mochos', 'support_path', 'support_name',
        'photo_path', 'photo_name',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'depth_start' => 'float',
        'depth_end' => 'float',
        'advance' => 'float',
        'stone_removal' => 'float',
        'mining_inches' => 'float',
        'mochos' => 'boolean',
    ];

    public function pile()
    {
        return $this->belongsTo(Pile::class);
    }

    public function material()
    {
        return $this->belongsTo(PileMaterial::class, 'material_id');
    }

    public function supportUrl(): ?string
    {
        return $this->support_path ? Storage::disk('public')->url($this->support_path) : null;
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
