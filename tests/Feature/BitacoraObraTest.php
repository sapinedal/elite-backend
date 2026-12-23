<?php

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\SiteLog;
use App\Http\Modules\Obra\Models\SiteLogAttachment;
use App\Http\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['bitacora_obra.disk' => 'local']);
    Storage::fake('local');
    foreach (['ver', 'registrar', 'eliminar'] as $p) {
        Permission::findOrCreate("bitacora_obra.{$p}", 'web');
    }
    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->tower = Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 3']);
    $this->user = User::create(['name' => 'Residente', 'email' => 'residente@example.com', 'password' => 'secret']);
    $this->user->givePermissionTo(['bitacora_obra.ver', 'bitacora_obra.registrar', 'bitacora_obra.eliminar']);
    $this->user->projects()->attach($this->project);
    $this->url = "/api/v1/bitacora-obra/towers/{$this->tower->id}";
    $this->today = now('America/Bogota')->toDateString();
});

function siteLogData(array $extra = []): array
{
    return ['date' => test()->today, 'weather' => 'soleado', 'activities' => 'Vaciado de placa', 'news' => 'Llegó acero',
        'personnel' => [['role' => 'Oficiales', 'count' => 4], ['role' => 'Ayudantes', 'count' => 6]], ...$extra];
}

it('guarda un solo registro por día, suma el personal y alimenta las novedades', function () {
    $this->actingAs($this->user)->postJson($this->url, siteLogData())->assertCreated()
        ->assertJsonPath('data.personnel_total', 10)->assertJsonPath('data.weather_label', 'Soleado');
    $this->postJson($this->url, siteLogData())->assertUnprocessable()->assertJsonValidationErrors('date');
    $this->postJson($this->url, siteLogData(['date' => now('America/Bogota')->addDay()->toDateString()]))->assertUnprocessable();

    $log = SiteLog::first();
    $this->putJson("/api/v1/bitacora-obra/registros/{$log->id}", siteLogData(['news' => null]))->assertOk();
    $this->getJson("{$this->url}/novedades")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($this->url)->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson("{$this->url}?from=2020-01-01&to=2020-01-31")->assertOk()->assertJsonPath('meta.total', 0);
});

it('adjunta archivos por proyecto, torre y fecha, y los borra con el registro', function () {
    $this->actingAs($this->user)->postJson($this->url, siteLogData())->assertCreated();
    $log = SiteLog::first();
    $this->post("/api/v1/bitacora-obra/registros/{$log->id}/adjuntos", ['file' => UploadedFile::fake()->image('Placa piso 2.jpg', 900, 600)])
        ->assertCreated()->assertJsonPath('data.attachments.0.is_image', true);
    $this->postJson("/api/v1/bitacora-obra/registros/{$log->id}/adjuntos", ['file' => UploadedFile::fake()->create('x.html', 5, 'text/html')])->assertUnprocessable();

    $path = SiteLogAttachment::first()->file_path;
    expect($path)->toStartWith("tecnica/BITACORA DE OBRA/San Miguel/TORRE 3/{$this->today}/Placa piso 2-");
    Storage::disk('local')->assertExists($path);

    $pdf = $this->get("{$this->url}/pdf?from={$this->today}&to={$this->today}")->assertOk();
    expect($pdf->getContent())->toStartWith('%PDF');
    $this->getJson("{$this->url}/pdf?from=2026-01-01&to=2026-03-01")->assertUnprocessable();

    $this->deleteJson("/api/v1/bitacora-obra/registros/{$log->id}")->assertOk();
    Storage::disk('local')->assertMissing($path);
});

it('exige permiso y acceso al proyecto', function () {
    $viewer = User::create(['name' => 'Ver', 'email' => 'ver@example.com', 'password' => 'secret']);
    $viewer->givePermissionTo('bitacora_obra.ver');
    $this->actingAs($viewer)->getJson($this->url)->assertForbidden();
    $viewer->projects()->attach($this->project);
    $viewer = User::find($viewer->id);
    $this->actingAs($viewer)->getJson($this->url)->assertOk();
    $this->actingAs($viewer)->postJson($this->url, siteLogData())->assertForbidden();
});
