@extends('layouts.app')

@section('title', 'Settings — Roundcube Desktop')

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/roundcube-logo.svg') }}" alt="Roundcube" class="mark"><span>Roundcube Desktop</span></div>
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

                        <span
                            class="pill unread-pill"
                            data-account-id="{{ $account->getKey() }}"
                            @if (! in_array('settings', $unreadDisplays, true)) hidden @endif
                        >{{ (int) $account->unread_count }} unread</span>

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

                <label class="check" style="margin-top:12px">
                    <input type="hidden" name="unread_scope" value="0">
                    <input type="checkbox" name="unread_scope" value="1" @checked($unreadScopeAll)>
                    Count unread messages in all non-special folders, not only INBOX
                </label>
                <p class="small muted" style="margin:6px 0 18px">
                    Trash, Sent, Drafts, Outbox, Archive, All Mail, and Templates are excluded.
                    Junk/Spam is included.
                </p>

                <div class="field">
                    <span>Show unread counter in</span>
                    <details class="multiselect">
                        <summary>{{ count($unreadDisplays) }} of {{ count($unreadPlaces) }} selected</summary>
                        <div class="multiselect-menu">
                            @foreach ($unreadPlaces as $value => $label)
                                <label class="check">
                                    <input type="checkbox" name="unread_display[]" value="{{ $value }}" @checked(in_array($value, $unreadDisplays, true))>
                                    {{ $label }}
                                </label>
                            @endforeach
                        </div>
                    </details>
                    <p class="small muted">Choose any combination of tray, toolbar, settings list, and account brackets.</p>
                </div>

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

    @push('scripts')
        <script>
            const unreadPills = Array.from(document.querySelectorAll('[data-unread-pill]'));
            const multi = document.querySelector('.multiselect');
            const summary = multi?.querySelector('summary');

            const updateSummary = () => {
                if (!summary || !multi) {
                    return;
                }

                const boxes = Array.from(multi.querySelectorAll('input[type="checkbox"]'));
                const selected = boxes.filter((box) => box.checked).length;
                summary.textContent = `${selected} of ${boxes.length} selected`;
            };

            multi?.addEventListener('change', updateSummary);

            const refreshUnread = async () => {
                try {
                    const response = await fetch('{{ route('desktop.status') }}', {
                        headers: { 'Accept': 'application/json' },
                        cache: 'no-store',
                    });

                    if (!response.ok) {
                        return;
                    }

                    const data = await response.json();
                    const show = data.display?.settings === true;

                    unreadPills.forEach((pill) => {
                        const account = data.accounts.find((item) => String(item.id) === pill.dataset.accountId);

                        if (account) {
                            pill.textContent = `${account.unread} unread`;
                        }

                        pill.hidden = !show;
                    });
                } catch (error) {
                    // Ignore transient status failures.
                }
            };

            refreshUnread();
            setInterval(refreshUnread, 3000);
        </script>
    @endpush
@endsection
