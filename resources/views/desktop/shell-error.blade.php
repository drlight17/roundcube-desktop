@extends('layouts.app')

@section('title', 'Roundcube Desktop :: ' . __('app.error.title'))

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>Roundcube Desktop</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.settings') }}">{{ __('app.settings') }}</a>
        </div>

        <div class="panel">
            <h1>{{ __('app.error.title') }}</h1>
            <p>{{ __('app.error.intro') }} <strong>{{ $account->name }}</strong>.</p>

            <script>window.AppNotify?.(@json($message), 'error');</script>

            <p class="small">{{ __('app.error.help') }}</p>

            <div class="actions">
                <a class="btn primary" href="{{ route('desktop.account', ['account' => $account]) }}">{{ __('app.error.try_again') }}</a>
                <a class="btn" href="{{ route('desktop.settings') }}">{{ __('app.error.open_settings') }}</a>
            </div>
        </div>
    </div>
@endsection
