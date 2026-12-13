<?php

namespace App\Http\Modules\Auditoria\Models;

use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Un movimiento de la auditoría. Solo se crea, nunca se edita. */
class AuditLog extends Model
{
    protected $table = 'audit_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'module', 'action', 'auditable_type', 'auditable_id', 'parent_type', 'parent_id',
        'project_id', 'tower_id', 'subject_label', 'description', 'changes', 'user_id', 'ip_address',
    ];

    protected $casts = [
        'changes' => 'array',
        'created_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function auditable()
    {
        return $this->morphTo();
    }
}
