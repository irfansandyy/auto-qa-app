@extends('layouts.app')

@section('content')
<main id="main" class="auth-shell">
    <div class="auth-story">
        <header class="auth-brand">
            <a class="brand" href="{{ url('/') }}" aria-label="Trace"><span class="brand-logo" aria-hidden="true"></span></a>
        </header>
        <div>
            <p class="auth-product-heading">{{ __('auth-ui.product_heading') }}<br>{{ __('auth-ui.product_heading_second') }}</p>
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
