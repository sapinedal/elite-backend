<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Programación de obra - {{ $tower['name'] }}</title>
    <style>
        @page { margin: 1cm; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #334155; font-size: 8px; }
        h1 { color: #004C6C; font-size: 16px; margin: 0; }
        .sub { color: #64748b; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th { background: #004C6C; color: #fff; padding: 4px; text-align: left; font-size: 7px; }
        td { border-bottom: 1px solid #e2e8f0; padding: 3px 4px; }
        .chapter td { background: #f1f5f9; font-weight: bold; color: #004C6C; }
        .num { text-align: right; }
        .track { position: relative; height: 12px; padding: 0; }
        .bar { position: absolute; top: 3px; height: 8px; background: #9cc3d5; }
        .done { position: absolute; top: 3px; height: 8px; background: #004C6C; }
        .mile { position: absolute; top: 3px; height: 8px; width: 6px; background: #EE9D4C; }
        .today { position: absolute; top: 0; height: 14px; width: 1px; background: #dc2626; }
        .months { position: relative; height: 10px; }
        .months span { position: absolute; top: 0; font-size: 6px; overflow: hidden; }
    </style>
</head>
<body>
    <h1>Programación de obra</h1>
    <div class="sub">
        {{ $tower['project']['name'] ?? '' }} · {{ $tower['name'] }} · Corte: {{ $today }}
        @if ($summary['planned'] !== null)
            · Programado {{ $summary['planned'] }} % · Ejecutado {{ $summary['progress'] }} % · Diferencia {{ $summary['difference'] }}
        @endif
    </div>
    @if (count($activities) === 0)
        <p>La programación no tiene actividades.</p>
    @else
        <table>
            <thead>
                <tr>
                    <th style="width: 21%">Actividad</th>
                    <th style="width: 7%">Inicio</th>
                    <th style="width: 7%">Fin</th>
                    <th style="width: 5%" class="num">Prog.</th>
                    <th style="width: 5%" class="num">Ejec.</th>
                    <th style="width: 55%"><div class="months">@foreach ($months as $i => $m)@if (count($months) <= 18 || $i % 3 === 0)<span style="left: {{ $m['left'] }}%">{{ $m['label'] }}</span>@endif @endforeach</div></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($groups as $chapter => $items)
                    <tr class="chapter"><td colspan="6">{{ $chapter }}</td></tr>
                    @foreach ($items as $a)
                        <tr>
                            <td>{{ $a['name'] }}</td>
                            <td>{{ $a['start_date'] }}</td>
                            <td>{{ $a['end_date'] }}</td>
                            <td class="num">{{ $a['planned'] }}%</td>
                            <td class="num">{{ $a['progress'] }}%</td>
                            <td style="padding: 0"><div class="track">
                                @if ($a['type'] === 'milestone')
                                    <div class="mile" style="left: {{ $a['left'] }}%"></div>
                                @else
                                    <div class="bar" style="left: {{ $a['left'] }}%; width: {{ $a['width'] }}%"></div>
                                    @if ($a['progress'] > 0)<div class="done" style="left: {{ $a['left'] }}%; width: {{ $a['width'] * $a['progress'] / 100 }}%"></div>@endif
                                @endif
                                @if ($todayPct !== null)<div class="today" style="left: {{ $todayPct }}%"></div>@endif
                            </div></td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
