@extends('layouts.app', ['title' => $code.' · '.__('errors.'.$code.'.title').' · TRACE'])

@section('content')
<main id="main" class="status-shell">
    <header class="auth-brand">
        <a class="brand" href="{{ url('/') }}" aria-label="Trace"><span class="brand-logo" aria-hidden="true"></span></a>
    </header>
    <section class="status-card" aria-labelledby="status-heading">
        <p class="status-code" aria-hidden="true">{{ $code }}</p>
        <h1 id="status-heading">{{ __('errors.'.$code.'.title') }}</h1>
        <p class="muted">{{ __('errors.'.$code.'.description') }}</p>
        <div class="status-actions">
            <a class="button button-primary" href="{{ url('/') }}">{{ __('errors.home') }}</a>
            @if ($code === 419)
                <a class="button button-secondary" href="{{ url()->previous() }}">{{ __('errors.back') }}</a>
            @else
                <a class="button button-secondary" href="{{ route('dashboard', ['panel' => 'help']) }}">{{ __('errors.help') }}</a>
            @endif
        </div>
        <p class="status-meta">{{ __('errors.meta', ['code' => $code]) }}</p>
    </section>
</main>
@endsection
