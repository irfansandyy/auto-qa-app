@extends('layouts.app')

@section('content')
<main id="main" class="auth-shell">
    <div class="auth-story">
        <header class="auth-brand">
            <a class="brand" href="{{ url('/') }}" aria-label="Trace"><span class="brand-logo" aria-hidden="true"></span></a>
            <p class="brand-tagline">Test. Repair. Assert. Certify. Evidence</p>
        </header>
        <div>
            <h1>{{ __('auth-ui.product_heading') }}<br>{{ __('auth-ui.product_heading_second') }}</h1>
            <p>{{ __('auth-ui.product_description') }}</p>
        </div>
    </div>
    <section class="auth-form-wrap" aria-labelledby="{{ $headingId }}">
        <div class="auth-card">
            @yield('auth-card')
        </div>
    </section>
</main>
@endsection
