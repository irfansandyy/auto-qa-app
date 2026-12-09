@extends('layouts.app')

@section('content')
<main id="main" class="auth-shell">
    <div class="auth-story">
        <header class="auth-brand">
            <a class="brand" href="{{ url('/') }}" aria-label="Trace"><span class="brand-logo" aria-hidden="true"></span></a>
        </header>
    </div>
    <section class="auth-form-wrap" aria-labelledby="{{ $headingId }}">
        <div class="auth-card">
            @yield('auth-card')
        </div>
    </section>
</main>
@endsection
