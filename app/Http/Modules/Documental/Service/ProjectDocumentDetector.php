<?php

namespace App\Http\Modules\Documental\Service;

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Documental\Models\ProjectDocumentLink;
use App\Http\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Busca en el repositorio las carpetas y archivos que indicó el cliente para el menú de documentos, sin exigir que
 * las mayúsculas, tildes o numeración coincidan. Solo propone: quien administra decide qué se guarda.
 */
class ProjectDocumentDetector
{
    /** @var array<string, string> ruta de carpeta => ruta normalizada */
    private array $dirs = [];

    /** @var array<string, array{0: string, 1: int}> ruta de archivo => [ruta normalizada, fecha] */
    private array $files = [];

    private Collection $towers;

    private array $found = [];

    private array $missing = [];

    public function __construct(private DocumentalService $documental)
    {
    }

    /** @return array{suggestions: array, missing: array} */
    public function detect(Project $project, User $user): array
    {
        $this->documental->setActiveProject($project->id);
        $this->towers = Tower::where('project_id', $project->id)->orderBy('id')->get(['id', 'name']);
        $this->loadIndex($user);
        $this->found = $this->missing = [];

        $this->plans();
        $this->folder('actas_comite', 'Actas de comité', '#^tecnic[ao]/(.*/)?[^/]*actas de comite[^/]*$#');
        $this->folder('entregas', 'Entrega de apartamentos a comercial', '#^tecnic[ao]/(.*/)?[^/]*entregas? (de )?(aptos|apartamentos)[^/]*$#');
        $this->budgets();
        $this->folder('control_costos', 'Control presupuestal', '#^tecnic[ao]/([^/]+/)?[^/]*control presupuestal$#');
        $this->folder('pliegos', 'Pliegos de condiciones', '#^tecnic[ao]/([^/]+/)?[^/]*pliegos? de condiciones$#', perTower: true);

        $this->file('licencias', 'Cuadro de licencias', '#^tecnic[ao]/.*licencias/(.*/)?[^/]*cuadro[^/]*licencias[^/]*$#');
        $this->folder('licencias', 'Documentos de licencias', '#^tecnic[ao]/([^/]*licencias|[^/]*licencias/[^/]*licencias[^/]*)$#', deepest: true);
        $this->file('polizas_generales', 'Cuadro de pólizas', '#^tecnic[ao]/[^/]*polizas[^/]*/(.*/)?[^/]*(cuadro|control)[^/]*$#');
        $this->folder('polizas_generales', 'Documentos de pólizas', '#^tecnic[ao]/[^/]*polizas[^/]*$#');

        foreach (['Especificaciones de apartamentos' => 'apartamentos?|aptos?', 'Especificaciones de urbanismo' => 'urbanismo'] as $label => $name) {
            $this->fileOrFolder('especificaciones', $label, "#^tecnic[ao]/[^/]*especificaciones[^/]*/(.*/)?[^/]*({$name})[^/]*$#");
        }
        foreach (ProjectDocumentCatalog::MANUALES as $label => $name) {
            $this->fileOrFolder('manuales', $label, "#^tecnic[ao]/[^/]*manuales[^/]*/(.*/)?[^/]*({$name})[^/]*$#");
        }

        $existing = ProjectDocumentLink::where('project_id', $project->id)->get(['module', 'target', 'tower_id'])
            ->map(fn ($l) => "{$l->module}|{$l->target}")->flip();

        return [
            'suggestions' => array_values(array_filter($this->found, fn (array $s) => !$existing->has("{$s['module']}|{$s['target']}"))),
            'missing' => $this->missing,
        ];
    }

    private function loadIndex(User $user): void
    {
        $this->dirs = $this->files = [];
        $readable = [];
        foreach ($this->documental->searchIndex(true)['files'] as [$path, , $modified]) {
            if (!preg_match('#^t[eéÉE]cnic[ao]/#iu', $path) || str_contains($path, '/.') || str_starts_with(basename($path), '~$')) {
                continue;
            }
            $dir = $this->documental->parentOf($path);
            // Se respetan las restricciones por rol y las carpetas de otros proyectos
            if (!($readable[$dir] ??= $this->documental->getUserPermissionsForPath($user, $dir)['can_read'])) {
                continue;
            }
            $this->files[$path] = [$this->normalize($path), (int) $modified];
            while ($dir !== '' && !isset($this->dirs[$dir])) {
                $this->dirs[$dir] = $this->normalize($dir);
                $dir = $this->documental->parentOf($dir);
            }
        }
    }

    /** «01. Pólizas_Técnicas/PLANOS» => «01 polizas tecnicas/planos» */
    private function normalize(string $path): string
    {
        return implode('/', array_map(
            fn (string $segment) => trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($segment)))),
            explode('/', $path)
        ));
    }

    private function towerIn(string $normalized): ?int
    {
        // «T1 y T2» es de varias torres aunque solo una esté creada en el proyecto
        preg_match_all('#(?:^|[ /])(?:torres?|t) ?0*(\d+)(?: y (?:torre |t ?)?0*(\d+))?(?=[ /]|$)#', $normalized, $m);
        if (count(array_unique(array_filter([...$m[1], ...$m[2]], fn (string $n) => $n !== ''))) > 1) {
            return null;
        }

        $matches = $this->towers->filter(function (Tower $tower) use ($normalized) {
            $name = $this->normalize($tower->name);
            $pattern = preg_match('/^torre 0*(\d+)$/', $name, $m) ? "(torre|t) ?0*{$m[1]}" : preg_quote($name, '#');

            return $name !== '' && preg_match("#(^|[ /]){$pattern}([ /]|$)#", $normalized);
        })->unique(fn (Tower $tower) => $this->normalize($tower->name));

        return $matches->count() === 1 ? $matches->first()->id : null;
    }

    private function children(string $dir): array
    {
        return array_values(array_filter(array_keys($this->dirs), fn (string $d) => $this->documental->parentOf($d) === $dir));
    }

    /** Carpetas que cumplen el patrón, de la más cercana a la raíz a la más profunda. */
    private function matchingDirs(string $pattern): array
    {
        $matches = array_keys(array_filter($this->dirs, fn (string $n) => (bool) preg_match($pattern, $n)));
        usort($matches, fn ($a, $b) => substr_count($a, '/') <=> substr_count($b, '/') ?: strcasecmp($a, $b));

        return $matches;
    }

    /** Archivo más reciente que cumple el patrón. */
    private function matchingFile(string $pattern, array $extensions): ?string
    {
        $best = null;
        foreach ($this->files as $path => [$normalized, $modified]) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            // La extensión queda como última palabra del nombre normalizado
            if (in_array($extension, $extensions, true)
                && preg_match($pattern, substr($normalized, 0, -strlen($extension) - 1))
                && ($best === null || $modified > $this->files[$best][1])) {
                $best = $path;
            }
        }

        return $best;
    }

    private function add(string $module, string $label, string $kind, string $target, ?int $towerId = null): void
    {
        $this->found["{$module}|{$target}"] = ['module' => $module, 'label' => $label, 'kind' => $kind, 'target' => $target, 'tower_id' => $towerId];
    }

    private function miss(string $module, string $label): void
    {
        $this->missing[] = ['module' => $module, 'label' => $label];
    }

    private function folder(string $module, string $label, string $pattern, bool $perTower = false, bool $deepest = false): void
    {
        $dirs = $this->matchingDirs($pattern);
        $dir = $deepest ? end($dirs) : reset($dirs);
        if (!$dir) {
            $this->miss($module, $label);

            return;
        }

        $byTower = $perTower ? array_filter($this->children($dir), fn (string $d) => $this->towerIn($this->normalize(basename($d))) !== null) : [];
        foreach ($byTower as $child) {
            $this->add($module, $label, 'folder', $child, $this->towerIn($this->normalize(basename($child))));
        }
        if ($byTower === []) {
            $this->add($module, $label, 'folder', $dir, $this->towerIn($this->normalize($dir)));
        }
    }

    private function file(string $module, string $label, string $pattern): void
    {
        $file = $this->matchingFile($pattern, ['xlsx', 'xlsm', 'xls']);
        $file ? $this->add($module, $label, 'file', $file) : $this->miss($module, $label);
    }

    private function fileOrFolder(string $module, string $label, string $pattern): void
    {
        $dir = $this->matchingDirs($pattern)[0] ?? null;
        $file = $dir ? null : $this->matchingFile($pattern, ['pdf', 'docx', 'doc', 'xlsx', 'xls']);
        match (true) {
            $dir !== null => $this->add($module, $label, 'folder', $dir),
            $file !== null => $this->add($module, $label, 'file', $file),
            default => $this->miss($module, $label),
        };
    }

    private function budgets(): void
    {
        foreach (ProjectDocumentCatalog::PRESUPUESTOS as $label => $name) {
            $file = $this->matchingFile("#^tecnic[ao]/.*presupuesto[^/]*/(.*/)?[^/]*{$name}[^/]*$#", ['xlsx', 'xlsm', 'xls'])
                ?? $this->matchingFile("#^tecnic[ao]/(.*/)?[^/]*{$name}[^/]*$#", ['xlsx', 'xlsm', 'xls']);
            $file ? $this->add('presupuesto', "Presupuesto {$label}", 'file', $file, $this->towerIn($this->normalize($label))) : $this->miss('presupuesto', "Presupuesto {$label}");
        }
    }

    /** Las carpetas pueden venir como torre/especialidad o especialidad/torre. */
    private function plans(): void
    {
        $bases = $this->matchingDirs('#^tecnic[ao]/(.*/)?[^/]*planos([ /][^/]*)?definitivos$#');
        if ($bases === []) {
            $this->miss('planos', 'Planos definitivos');

            return;
        }

        $labels = [];
        foreach ($bases as $base) {
            $this->visitPlans($base, $this->towerIn($this->dirs[$base]), 0, $labels);
        }
        if ($labels === []) {
            $this->add('planos', 'Planos definitivos', 'folder', $bases[0]);
        }
        foreach (array_diff(array_keys(ProjectDocumentCatalog::PLANOS), $labels) as $label) {
            $this->miss('planos', $label);
        }
    }

    private function visitPlans(string $dir, ?int $tower, int $depth, array &$labels): void
    {
        foreach ($depth < 3 ? $this->children($dir) : [] as $child) {
            $name = $this->normalize(basename($child));
            $childTower = $this->towerIn($name) ?? $tower;
            $label = collect(ProjectDocumentCatalog::PLANOS)->search(fn (string $p) => (bool) preg_match("#{$p}#", $name));
            // El centro de costos «Urbanismo» no es una especialidad
            if ($label === false || $name === 'urbanismo') {
                $this->visitPlans($child, $childTower, $depth + 1, $labels);

                continue;
            }

            $labels[] = $label;
            $byTower = array_filter($this->children($child), fn (string $d) => $this->towerIn($this->normalize(basename($d))) !== null);
            foreach ($byTower ?: [$child] as $target) {
                $this->add('planos', $label, 'folder', $target, $this->towerIn($this->normalize(basename($target))) ?? $childTower);
            }
        }
    }
}
