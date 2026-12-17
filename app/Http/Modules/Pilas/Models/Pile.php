<?php

namespace App\Http\Modules\Pilas\Models;

use App\Http\Modules\Configuracion\Models\Tower;
use Illuminate\Database\Eloquent\Model;

class Pile extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_DIGGING = 'digging';
    public const STATUS_CAMPANA = 'campana';
    public const STATUS_DONE = 'done';
    public const STATUS_STEEL = 'steel';
    public const STATUS_POURED = 'poured';

    public const STATUSES = [
        self::STATUS_PENDING => 'Sin iniciar',
        self::STATUS_DIGGING => 'En excavación',
        self::STATUS_CAMPANA => 'En campana',
        self::STATUS_DONE => 'Excavada',
        self::STATUS_STEEL => 'Acero instalado',
        self::STATUS_POURED => 'Vaciada',
    ];

    protected $table = 'piles';

    protected $fillable = [
        'tower_id', 'code', 'number', 'name', 'axis_x', 'axis_y', 'type', 'shaft_d', 'bell_d', 'casing_d', 'x', 'y',
        'target_depth', 'bell_start_depth', 'current_depth', 'status', 'started_at', 'steel_installed_at', 'steel_notes',
    ];

    protected $casts = [
        'shaft_d' => 'float',
        'bell_d' => 'float',
        'casing_d' => 'float',
        'x' => 'float',
        'y' => 'float',
        'target_depth' => 'float',
        'bell_start_depth' => 'float',
        'current_depth' => 'float',
        'started_at' => 'date:Y-m-d',
        'steel_installed_at' => 'date:Y-m-d',
    ];

    public function tower()
    {
        return $this->belongsTo(Tower::class);
    }

    public function logs()
    {
        return $this->hasMany(PileProgressLog::class)->orderBy('date')->orderBy('id');
    }

    public function pour()
    {
        return $this->hasOne(PilePour::class);
    }

    /**
     * Volumen teórico: fuste cilíndrico hasta el inicio de la campana + campana como tronco de cono.
     */
    public function theoreticalVolume(): float
    {
        $r1 = $this->shaft_d / 2;
        $r2 = ($this->bell_d ?: $this->shaft_d) / 2;
        $shaft = M_PI * $r1 ** 2 * $this->bell_start_depth;
        $bellH = max(0, $this->target_depth - $this->bell_start_depth);
        $bell = (M_PI * $bellH / 3) * ($r1 ** 2 + $r1 * $r2 + $r2 ** 2);

        return round($shaft + $bell, 2);
    }

    /** Nombre para mostrar: número de obra y código por ejes (P1 · B6). */
    public function label(): string
    {
        return $this->number ? "{$this->number} · {$this->code}" : $this->code;
    }

    /** Estado según la profundidad alcanzada, el acero instalado y si ya se vació. */
    public function statusFor(float $depth, bool $poured): string
    {
        if ($poured) {
            return self::STATUS_POURED;
        }
        if ($depth >= $this->target_depth) {
            return $this->steel_installed_at ? self::STATUS_STEEL : self::STATUS_DONE;
        }
        if ($depth >= $this->bell_start_depth) {
            return self::STATUS_CAMPANA;
        }

        return $depth > 0 ? self::STATUS_DIGGING : self::STATUS_PENDING;
    }
}
