<?php

namespace App\Http\Modules\Auditoria\Service;

use App\Http\Modules\Auditoria\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registro y consulta de la auditoría. Registrar nunca debe tumbar la operación del usuario:
 * si falla, se deja en el log del servidor y la acción continúa.
 */
class AuditService
{
    /** Etiqueta y tono de cada acción para mostrarla en el historial. */
    public const ACTIONS = [
        'created' => ['Creación', 'create'],
        'updated' => ['Modificación', 'update'],
        'deleted' => ['Eliminación', 'delete'],
        'restored' => ['Restauración', 'create'],
        'progress_added' => ['Avance registrado', 'create'],
        'progress_updated' => ['Avance corregido', 'update'],
        'progress_deleted' => ['Avance eliminado', 'delete'],
        'pour_added' => ['Vaciado registrado', 'create'],
        'pour_deleted' => ['Vaciado eliminado', 'delete'],
        'geometry_loaded' => ['Planta cargada', 'info'],
        'geometry_copied' => ['Planta copiada', 'info'],
        'geometry_cleared' => ['Planta borrada', 'delete'],
        'axes_updated' => ['Ejes actualizados', 'update'],
        'strata_updated' => ['Perfil geotécnico', 'update'],
        'depths_applied' => ['Profundidades', 'update'],
        'document_uploaded' => ['Documento cargado', 'create'],
        'document_deleted' => ['Documento eliminado', 'delete'],
        'folder_linked' => ['Carpeta vinculada', 'update'],
    ];

    /**
     * @param array{project_id?: int|null, tower_id?: int|null, subject_label?: string|null, parent?: Model|null} $context
     */
    public static function record(string $module, string $action, string $description, ?Model $subject = null, array $context = [], ?array $changes = null): void
    {
        try {
            $parent = $context['parent'] ?? null;
            $request = app()->runningInConsole() ? null : request();

            AuditLog::create([
                'module' => $module,
                'action' => $action,
                'auditable_type' => $subject?->getMorphClass(),
                'auditable_id' => $subject?->getKey(),
                'parent_type' => $parent?->getMorphClass(),
                'parent_id' => $parent?->getKey(),
                'project_id' => $context['project_id'] ?? null,
                'tower_id' => $context['tower_id'] ?? null,
                'subject_label' => $context['subject_label'] ?? null,
                'description' => $description,
                'changes' => $changes ?: null,
                'user_id' => auth()->id(),
                'ip_address' => $request?->ip(),
            ]);
        } catch (Throwable $e) {
            Log::warning('No se pudo registrar la auditoría', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Cambios de un modelo recién guardado: [{field, label, old, new}] solo de los campos con etiqueta.
     *
     * @param array<string, string> $labels
     * @param callable|null $format fn(string $field, mixed $value): ?string
     */
    public static function diff(Model $model, array $labels, ?callable $format = null): array
    {
        $previous = $model->getPrevious();
        $changes = [];
        foreach ($model->getChanges() as $field => $new) {
            if (!isset($labels[$field])) {
                continue;
            }
            $old = $previous[$field] ?? null;
            $oldText = self::text($field, $old, $format);
            $newText = self::text($field, $new, $format);
            if ($oldText === $newText) {
                continue;
            }
            $changes[] = ['field' => $field, 'label' => $labels[$field], 'old' => $oldText, 'new' => $newText];
        }

        return $changes;
    }

    public static function text(string $field, mixed $value, ?callable $format = null): ?string
    {
        if ($format && ($custom = $format($field, $value)) !== null) {
            return $custom;
        }
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'Sí' : 'No';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_float($value) || (is_numeric($value) && str_contains((string) $value, '.'))) {
            return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        // Fechas guardadas como texto con hora: se deja solo el día
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]00:00:00/', $value)) {
            return substr($value, 0, 10);
        }

        return (string) $value;
    }

    /** Historial paginado con búsqueda por texto y filtro por usuario. */
    public static function paginate(Builder $query, Request $request): array
    {
        $users = (clone $query)->join('users', 'users.id', '=', 'audit_logs.user_id')->distinct()->orderBy('users.name')->pluck('users.name');

        if ($search = trim((string) $request->query('search'))) {
            $query->where(fn ($q) => $q->where('description', 'like', "%{$search}%")->orWhere('subject_label', 'like', "%{$search}%"));
        }
        if ($user = trim((string) $request->query('user'))) {
            $query->whereHas('user', fn ($q) => $q->where('name', $user));
        }

        $page = $query->with('user:id,name')->orderByDesc('created_at')->orderByDesc('id')->paginate(25);

        return [
            'data' => collect($page->items())->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'module' => $log->module,
                'action' => $log->action,
                'action_label' => self::ACTIONS[$log->action][0] ?? ucfirst(str_replace('_', ' ', $log->action)),
                'tone' => self::ACTIONS[$log->action][1] ?? 'info',
                'description' => $log->description,
                'subject_label' => $log->subject_label,
                'changes' => $log->changes,
                'user' => $log->user?->name,
                'created_at' => $log->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'users' => $users->values(),
            ],
        ];
    }

    /** Movimientos de un registro y de sus hijos (p. ej. un contrato con sus pólizas y documentos). */
    public static function forSubject(Model $subject): Builder
    {
        return AuditLog::query()->where(function ($q) use ($subject) {
            $q->where(fn ($s) => $s->where('auditable_type', $subject->getMorphClass())->where('auditable_id', $subject->getKey()))
                ->orWhere(fn ($s) => $s->where('parent_type', $subject->getMorphClass())->where('parent_id', $subject->getKey()));
        });
    }
}
