<?php

namespace App\Http\Modules\Configuracion\Models;

use Illuminate\Database\Eloquent\Model;

class Tower extends Model
{
    use \App\Http\Modules\Auditoria\Concerns\Auditable;

    protected $table = 'towers';

    protected $fillable = [
        'project_id',
        'name',
        'code',
        'is_indirect',
        'description',
        'floors',
        'apartments_per_floor',
    ];

    protected $casts = [
        'is_indirect' => 'boolean',
        'floors' => 'integer',
        'apartments_per_floor' => 'integer',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /** Pilas de cimentación de la torre (Seguimiento de pilas). */
    public function piles()
    {
        return $this->hasMany(\App\Http\Modules\Pilas\Models\Pile::class, 'tower_id');
    }

    /** La torre tiene pisos y apartamentos configurados (las etapas como Urbanismo no). */
    public function hasUnits(): bool
    {
        return $this->floors > 0 && $this->apartments_per_floor > 0;
    }

    /** Número del apartamento: piso × 100 + consecutivo (piso 12, apto 1 → "1201"). */
    public static function unitNumber(int $floor, int $index): string
    {
        return (string) ($floor * 100 + $index);
    }

    public function hasUnit(int $floor, string $apartment): bool
    {
        if (!$this->hasUnits() || $floor < 1 || $floor > $this->floors) {
            return false;
        }

        $index = (int) $apartment - $floor * 100;

        return ctype_digit($apartment) && $index >= 1 && $index <= $this->apartments_per_floor;
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'configuracion'; }

    public function auditNoun(): string { return 'el centro de costos'; }

    public function auditLabel(): string { return (string) $this->name; }

    public function auditFieldLabels(): array
    {
        return [
            'name' => 'Nombre', 'code' => 'Código', 'is_indirect' => 'Indirecto', 'description' => 'Descripción',
            'floors' => 'Pisos', 'apartments_per_floor' => 'Apartamentos por piso',
        ];
    }

    public function auditContext(): array { return ['project_id' => $this->project_id, 'tower_id' => $this->id]; }
}
