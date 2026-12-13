<?php

namespace App\Http\Modules\Auditoria\Concerns;

use App\Http\Modules\Auditoria\Service\AuditService;
use Illuminate\Database\Eloquent\Model;

/**
 * Registra en la auditoría la creación, modificación y eliminación del modelo, con los valores
 * anteriores y nuevos. El modelo define:
 *  - auditModule(): string                módulo (contratacion, configuracion…)
 *  - auditNoun(): string                  «el contrato», «la torre»…
 *  - auditLabel(): string                 cómo se nombra el registro (código, nombre)
 *  - auditFieldLabels(): array            campos que se auditan => etiqueta
 *  - auditContext(): array                project_id, tower_id y parent (registro padre)
 *  - auditFormat($field, $value): ?string (opcional) texto de un valor (p. ej. nombre de la torre)
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn (Model $m) => $m->writeAudit('created', "Creó {$m->auditNoun()} {$m->auditLabel()}"));

        static::updated(function (Model $m) {
            $changes = AuditService::diff($m, $m->auditFieldLabels(), fn ($f, $v) => $m->auditFormat($f, $v));
            if ($changes) {
                $m->writeAudit('updated', "Modificó {$m->auditNoun()} {$m->auditLabel()}", $changes);
            }
        });

        static::deleted(fn (Model $m) => $m->writeAudit('deleted', "Eliminó {$m->auditNoun()} {$m->auditLabel()}"));

        if (method_exists(static::class, 'restored')) {
            static::restored(fn (Model $m) => $m->writeAudit('restored', "Restauró {$m->auditNoun()} {$m->auditLabel()}"));
        }
    }

    protected function writeAudit(string $action, string $description, ?array $changes = null): void
    {
        AuditService::record($this->auditModule(), $action, $description, $this, [
            ...$this->auditContext(),
            'subject_label' => $this->auditLabel(),
        ], $changes);
    }

    public function auditFormat(string $field, mixed $value): ?string
    {
        return null;
    }

    public function auditContext(): array
    {
        return [];
    }
}
