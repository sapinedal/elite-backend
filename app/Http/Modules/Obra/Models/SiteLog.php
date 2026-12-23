<?php

namespace App\Http\Modules\Obra\Models;

use App\Http\Modules\Auditoria\Concerns\Auditable;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Registro diario de la bitácora de obra de un centro de costos. */
class SiteLog extends Model
{
    use Auditable;

    public const WEATHER = [
        'soleado' => 'Soleado',
        'parcialmente_nublado' => 'Parcialmente nublado',
        'nublado' => 'Nublado',
        'lluvia_ligera' => 'Lluvia ligera',
        'lluvia_fuerte' => 'Lluvia fuerte',
    ];

    protected $fillable = ['tower_id', 'date', 'weather', 'personnel', 'personnel_total', 'activities', 'news', 'observations', 'user_id'];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'personnel' => 'array',
        'personnel_total' => 'integer',
    ];

    public function tower()
    {
        return $this->belongsTo(Tower::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function attachments()
    {
        return $this->hasMany(SiteLogAttachment::class)->orderBy('id');
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'bitacora_obra'; }

    public function auditNoun(): string { return 'la bitácora de obra del'; }

    public function auditLabel(): string { return $this->date->toDateString(); }

    public function auditFieldLabels(): array
    {
        return [
            'date' => 'Fecha', 'weather' => 'Clima', 'personnel_total' => 'Personal en obra', 'activities' => 'Actividades',
            'news' => 'Novedades', 'observations' => 'Observaciones',
        ];
    }

    public function auditFormat(string $field, mixed $value): ?string
    {
        return $field === 'weather' ? (self::WEATHER[$value] ?? null) : null;
    }

    public function auditContext(): array
    {
        return ['project_id' => $this->tower?->project_id, 'tower_id' => $this->tower_id];
    }
}
