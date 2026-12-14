<section style="margin: 1em 0; padding: 1em; border: 1px solid var(--border, #ccd6d9); border-radius: 10px">
    <h3>QA Score · {{ $data['score'] === null ? '—' : $data['score'].'%' }}</h3>
    <p class="field-hint">{{ __('analytics.formula') }}</p>
    <p>{{ __('analytics.counts', array_intersect_key($data, array_flip(['passed','failed','skipped']))) }}</p>
    <h3>{{ __('analytics.severity') }} · {{ $data['total'] }}</h3>
    @foreach ($data['severity'] as $level => $count)
        @continue($level === 'other' && !$count)
        <div style="margin: 5px 0">
            <span style="display:inline-block; width:25%">{{ __('analytics.'.$level) }}</span>
            <span style="display:inline-block; width:55%; background:#dde5ec; height:8px; vertical-align:middle"><span style="display:block; height:8px; width:{{ round(100*$count/max(1,$data['total']), 2) }}%; background:{{ ['critical'=>'#b42342','high'=>'#d45d18','medium'=>'#ad8100','low'=>'#168576','other'=>'#64748b'][$level] }}"></span></span>
            <strong>{{ $count }}</strong>
        </div>
    @endforeach
    @if ($data['previous'])
        <h3>{{ __('analytics.compare') }} · #{{ $data['previous']['number'] }} → #{{ $data['number'] }}</h3>
        <p>QA Score {{ $data['previous']['score'] === null ? '—' : $data['previous']['score'].'%' }} → {{ $data['score'] === null ? '—' : $data['score'].'%' }}
            @if ($data['delta'] !== null)
                ({{ $data['delta'] > 0 ? '+' : '' }}{{ $data['delta'] }} {{ __('analytics.points') }})
            @endif
        </p>
        <p>{{ __('analytics.findings') }} · {{ $data['previous']['total'] }} → {{ $data['total'] }}</p>
        <p class="field-hint">{{ __('analytics.scope') }}</p>
    @else
        <p class="field-hint">{{ __('analytics.first') }}</p>
    @endif
</section>
