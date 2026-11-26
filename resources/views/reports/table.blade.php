<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __($table['title']) }}</title>
    <style>
        body { font-family: dejavusans, Inter, Arial, sans-serif; font-size: 9.5pt; color: #1f2933; }
        .org { font-size: 9pt; color: #52606d; margin: 0; }
        h1 { font-size: 14pt; margin: 2px 0 2px; color: #243b53; }
        .sub { color: #52606d; margin: 0 0 10px; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; border-bottom: 1.5px solid #243b53; padding: 5px 6px; font-size: 8.5pt; color: #243b53; }
        td { padding: 4px 6px; border-bottom: 0.5px solid #e4e7eb; }
        .num { text-align: right; white-space: nowrap; }
        tr.heading td { font-weight: bold; background: #f0f4f8; color: #243b53; }
        tr.subtotal td { font-weight: bold; border-top: 0.8px solid #9aa5b1; }
        tr.total td { font-weight: bold; border-top: 1.5px solid #243b53; border-bottom: 2px double #243b53; }
        .meta { margin-top: 12px; font-size: 8pt; color: #7b8794; }
        @media print { body { margin: 10mm; } }
    </style>
</head>
<body>
    <p class="org">{{ $organisation->legal_name ?: $organisation->name }}</p>
    <h1>{{ __($table['title']) }}</h1>
    @if (! empty($table['subtitle']))<p class="sub">{{ $table['subtitle'] }}</p>@endif
    <table>
        <thead>
            <tr>
                @foreach ($table['columns'] as $col)
                    <th class="{{ ($col['numeric'] ?? false) ? 'num' : '' }}">{{ __($col['label']) }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($table['rows'] as $row)
                <tr class="{{ $row['style'] ?? '' }}">
                    @foreach ($row['cells'] as $i => $cell)
                        <td class="{{ ($table['columns'][$i]['numeric'] ?? false) ? 'num' : '' }}">{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($table['columns']) }}">No data for this selection.</td></tr>
            @endforelse
        </tbody>
    </table>
    <p class="meta">Amounts in {{ $organisation->base_currency }}. Generated {{ now()->timezone($organisation->timezone ?? config('app.timezone'))->format('d M Y H:i') }} by {{ auth()->user()?->name }}.</p>
</body>
</html>
