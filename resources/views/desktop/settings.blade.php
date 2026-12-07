@extends('layouts.app')

@section('title', 'Settings — Roundcube Desktop')

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><span class="mark">✉</span><span>Roundcube Desktop</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.home') }}">Back to mail</a>
        </div>

        @if (session('status'))
            <div class="alert success">{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert error">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="panel">
            <div class="row" style="margin-bottom:14px">
                <div class="grow">
                    <h1>Accounts</h1>
                    <p>Each account runs its own isolated official Roundcube instance on localhost.</p>
                </div>
                <a class="btn primary" href="{{ route('desktop.setup') }}">Add account</a>
            </div>

            <div class="list">
                @forelse ($accounts as $account)
                    <div class="list-item">
                        <div class="grow">
                            <div class="name">{{ $account->name }}</div>
                            <div class="meta">
                                {{ $account->email ?: $account->imap_username }} · IMAP
                                {{ $account->imap_host }}:{{ $account->imap_port }} · SMTP
                                {{ $account->smtp_host }}:{{ $account->smtp_port }}
                            </div>
                            @if ($account->last_poll_error)
                                <div class="meta" style="color:#fca5a5; white-space:normal">
                                    Last check: {{ $account->last_poll_error }}
                                </div>
                            @endif
                        </div>

                        <span class="pill">{{ (int) $account->unread_count }} unread</span>

                        <a class="btn small" href="{{ route('desktop.accounts.edit', ['account' => $account, 'return' => 'settings']) }}">Edit</a>

                        <form method="POST" action="{{ route('desktop.accounts.destroy', ['account' => $account]) }}" onsubmit="return confirm('Remove this account and its local Roundcube data?');">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="return" value="settings">
                            <button type="submit" class="btn small danger">Remove</button>
                        </form>
                    </div>
                @empty
                    <div class="alert warning">No accounts have been configured yet.</div>
                @endforelse
            </div>
        </div>

        <div class="panel">
            <h2>Preferences</h2>

            <form method="POST" action="{{ route('desktop.settings.update') }}">
                @csrf

                <label class="check">
                    <input type="hidden" name="notifications_enabled" value="0">
                    <input type="checkbox" name="notifications_enabled" value="1" @checked($notificationsEnabled)>
                    Show operating system notifications for new mail
                </label>

                <div class="actions">
                    <button type="submit" class="btn primary">Save preferences</button>
                </div>
            </form>

            <form method="POST" action="{{ route('desktop.settings.poll') }}" style="margin-top:12px">
                @csrf
                <button type="submit" class="btn">Check all accounts now</button>
            </form>
        </div>

        <div class="panel">
            <h2>About this build</h2>
            <dl class="kv">
                <dt>App version</dt>
                <dd>{{ $version }}</dd>
                <dt>Roundcube core</dt>
                <dd>Official unmodified release 1.7.7</dd>
                <dt>Local data</dt>
                <dd class="mono small">{{ storage_path('roundcube-desktop') }}</dd>
            </dl>
        </div>
    </div>
@endsection
