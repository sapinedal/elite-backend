<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Bitácora de obra - {{ $tower->name }}</title>
    <style>
        @page { margin: 1.4cm; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #334155; font-size: 10px; line-height: 1.45; }
        h1 { color: #004C6C; font-size: 18px; margin: 0; }
        .sub { color: #64748b; border-bottom: 2px solid #004C6C; padding-bottom: 8px; margin-bottom: 14px; }
        .day { margin-bottom: 18px; }
        .day h2 { background: #004C6C; color: #fff; font-size: 12px; padding: 6px 10px; margin: 0 0 8px; }
        .label { color: #b45309; font-weight: bold; font-size: 8px; text-transform: uppercase; margin-top: 8px; }
        .text { white-space: pre-wrap; }
        .photo { width: 31%; display: inline-block; margin: 6px 1% 0 0; vertical-align: top; }
        .photo img { width: 100%; }
        .foot { color: #94a3b8; font-size: 8px; margin-top: 6px; }
    </style>
</head>
<body>
    <h1>Bitácora de obra</h1>
    <div class="sub">
        {{ $tower->project?->name }} · {{ $tower->name }} ·
        {{ \App\Http\Modules\Obra\Service\SiteLogService::dateLabel($from) }}@if ($from !== $to) a {{ \App\Http\Modules\Obra\Service\SiteLogService::dateLabel($to) }}@endif
    </div>

    @forelse ($entries as $entry)
        @php($log = $entry['log'])
        <div class="day">
            <h2>{{ \App\Http\Modules\Obra\Service\SiteLogService::dateLabel($log->date->toDateString()) }}</h2>
            <div><b>Clima:</b> {{ \App\Http\Modules\Obra\Models\SiteLog::WEATHER[$log->weather] ?? 'Sin registrar' }}</div>
            <div><b>Personal:</b> {{ $log->personnel_total ?: 'Sin registrar' }}@if ($log->personnel) ({{ collect($log->personnel)->map(fn ($p) => $p['role'] . ': ' . $p['count'])->implode(', ') }})@endif</div>
            <div class="label">Actividades</div>
            <div class="text">{{ $log->activities }}</div>
            @if ($log->news)
                <div class="label">Novedades</div>
                <div class="text">{{ $log->news }}</div>
            @endif
            @if ($log->observations)
                <div class="label">Observaciones</div>
                <div class="text">{{ $log->observations }}</div>
            @endif
            @if ($entry['photos']->isNotEmpty())
                <div class="label">Fotos</div>
                @foreach ($entry['photos'] as $photo)<div class="photo"><img src="{{ $photo }}"></div>@endforeach
                @if ($entry['more_photos'] > 0)<div class="foot">Hay {{ $entry['more_photos'] }} foto(s) más en ELITE.</div>@endif
            @endif
            @if ($entry['files']->isNotEmpty())
                <div class="label">Documentos adjuntos</div>
                <div>{{ $entry['files']->implode(', ') }}</div>
            @endif
            <div class="foot">Registró: {{ $log->user?->name ?? '—' }}</div>
        </div>
    @empty
        <p>No hay registros en este periodo.</p>
    @endforelse
</body>
</html>
