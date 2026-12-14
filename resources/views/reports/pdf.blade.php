<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<style>
@page { margin: 40pt; }
body { font: 10pt/1.45 "DejaVu Sans"; color: #19354a; overflow-wrap: anywhere; }
h1 { font-size: 21pt; border-top: 5pt solid #087c73; padding-top: 10pt; }
h2, h3 { color: #086b65; page-break-after: avoid; margin: 10pt 0 4pt; }
p { margin: 3pt 0; word-wrap: break-word; }
.field-hint { color: #516679; font-size: 9pt; }
section { border: 1pt solid #ccd6d9 !important; }
</style>
</head>
<body>
<h1>Auto QA · {{ __('analytics.title') }} #{{ $run->number }}</h1>
<p>{{ $run->created_at?->toDateTimeString() }} · {{ $run->status }}</p>
<p>{{ $run->goal }}</p>
@include('partials.report-analytics')
@if ($brief)
    @include('partials.report-brief-text')
@endif
@if (is_string($run->report['summary'] ?? null))
    <h2>{{ __('ui.report_summary') }}</h2>
    <p>{{ $run->report['summary'] }}</p>
@endif
<h2>{{ __('analytics.findings') }} · {{ $data['total'] }}</h2>
@foreach ($run->findings as $finding)
    <h3>{{ $loop->iteration }} · {{ $finding->severity }} · {{ $finding->title }}</h3>
    <p>{{ $finding->status }}</p>
    <p><strong>{{ __('analytics.expected') }}</strong> — {{ $finding->expected }}</p>
    <p><strong>{{ __('analytics.actual') }}</strong> — {{ $finding->actual }}</p>
@endforeach
</body>
</html>
