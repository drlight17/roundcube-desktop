@extends('layouts.app')

@section('title', 'Roundcube could not start')

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/roundcube-logo.svg') }}" alt="Roundcube" class="mark"><span>Roundcube Desktop</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.settings') }}">Settings</a>
        </div>

        <div class="panel">
            <h1>Roundcube could not start</h1>
            <p>The desktop shell could not launch the official Roundcube instance for <strong>{{ $account->name }}</strong>.</p>

            <div class="alert error mono small">{{ $message }}</div>

            <p class="small">
                Roundcube 1.7.7 is extracted into the application data directory on first use. Make sure the bundled
                archive exists and that the app data directory is writable, then try again.
            </p>

            <div class="actions">
                <a class="btn primary" href="{{ route('desktop.account', ['account' => $account]) }}">Try again</a>
                <a class="btn" href="{{ route('desktop.settings') }}">Open settings</a>
            </div>
        </div>
    </div>
@endsection
