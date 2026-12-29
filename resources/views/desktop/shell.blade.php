@extends('layouts.app')

@section('title', 'Roundcube Desktop')

@section('content')
    <div class="shell">
        <div class="shell-main">
            <header class="toolbar">
                <div class="brand">
                    <img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark">
                    <span>Roundcube Desktop</span>
                </div>

                <div class="desktop-accounts-slot" id="desktop-accounts-slot">
                    <div class="desktop-accounts" id="desktop-accounts-toolbar">
                        <button type="button" class="desktop-accounts-toggle" aria-haspopup="menu" aria-expanded="false" @if ($color = app(\App\Services\Desktop\AccountColor::class)->display($currentAccount)) style="--account-color: {{ $color }}" @endif>
                            <img class="desktop-accounts-icon" src="{{ route('desktop.account.icon', ['account' => $currentAccount]) }}" alt="">
                            @if ($currentAccount->unread_count > 0)
                                <span class="desktop-accounts-badge">{{ (int) $currentAccount->unread_count }}</span>
                            @endif
                            <span class="desktop-accounts-chevron">▾</span>
                        </button>

                        <div class="desktop-accounts-menu" hidden>
                            @foreach ($accounts as $account)
                                <a class="desktop-account-item @if ($account->is($currentAccount)) selected @endif @if (! $account->is_active) disabled @endif" href="{{ route('desktop.account', ['account' => $account]) }}" data-account-link @if ($account->is($currentAccount)) aria-current="true" @endif @if (! $account->is_active) aria-disabled="true" tabindex="-1" @endif @if ($color = app(\App\Services\Desktop\AccountColor::class)->display($account)) style="--account-color: {{ $color }}" @endif>
                                    <img class="desktop-account-icon" src="{{ route('desktop.account.icon', ['account' => $account]) }}" alt="">
                                    <span class="desktop-account-name">{{ $account->name }}</span>
                                    @if ($showAccountCounts && $account->unread_count > 0)
                                        <span class="desktop-account-count">{{ (int) $account->unread_count }}</span>
                                    @endif
                                </a>
                            @endforeach

                            <div class="desktop-accounts-separator"></div>
                            <a class="desktop-account-item desktop-account-add" href="{{ route('desktop.setup') }}">+ {{ __('app.tabs.add_account') }}</a>
                        </div>
                    </div>
                </div>

                <nav class="tabbar" id="tabbar" aria-label="{{ __('app.tabs.mail') }}" data-active="{{ $activeTabKey ?? '' }}">
                    <div class="tabbar-tabs" id="tabbar-tabs">
                        @foreach ($tabs as $tab)
                            <a
                                class="tab @if (($activeTabKey ?? '') === $tab['key']) active @endif @if (! empty($tab['pinned'])) pinned @endif @if (request()->boolean('new') && ($activeTabKey ?? '') === $tab['key']) tab-enter @endif"
                                href="{{ $tab['url'] }}"
                                data-tab-key="{{ $tab['key'] }}"
                                draggable="true"
                                @if (! empty($tab['color'])) style="--tab-color: {{ $tab['color'] }}" @endif
                                title="{{ $tab['title'] }}{{ $tab['subtitle'] ? ' — ' . $tab['subtitle'] : '' }}{{ ! empty($tab['folder']) ? ' — ' . $tab['folder'] : '' }}"
                            >
                                @if (! empty($tab['sender_icon']))
                                    <img class="tab-sender-icon" src="{{ $tab['sender_icon'] }}" alt="" onerror="this.remove()">
                                @endif
                                @if (! empty($tab['flagged']))
                                    <span class="tab-badge tab-flag-badge" title="{{ __('app.tabs.flagged') }}" aria-label="{{ __('app.tabs.flagged') }}">⚑</span>
                                @endif
                                @if (! empty($tab['spam']))
                                    <span class="tab-badge tab-spam-badge" title="{{ __('app.tabs.spam') }}" aria-label="{{ __('app.tabs.spam') }}">{{ __('app.tabs.spam_badge') }}</span>
                                @endif
                                @if (! empty($tab['pinned']))
                                    <span class="tab-pin-badge" title="{{ __('app.tabs.pinned') }}" aria-label="{{ __('app.tabs.pinned') }}"><svg viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M16 9V7l-4-4V1H4v2L0 7v2h7v5l1 1 1-1V9h7z"/></svg></span>
                                @endif
                                <span class="tab-title">{{ $tab['title'] }}</span>
                                <button type="button" class="tab-close" data-tab-close="{{ $tab['key'] }}" aria-label="{{ __('app.tabs.close') }}">×</button>
                            </a>
                        @endforeach
                    </div>
                    <div class="tabbar-scroll" id="tabbar-scroll" aria-hidden="true">
                        <div class="tabbar-scroll-thumb" id="tabbar-scroll-thumb"></div>
                    </div>
                </nav>


                <button
                    type="button"
                    class="pill"
                    id="unread-total"
                    data-check-url="{{ route('desktop.check_all') }}"
                    style="cursor:pointer; border:0; font-family:inherit"
                    @if (! $showToolbarCounter) hidden @endif
                >{{ __('app.unread', ['count' => $unreadTotal]) }}</button>

                <span class="zoom-controls">
                    <button type="button" class="btn small ghost" data-zoom="out" aria-label="{{ __('app.zoom_out') }}" title="{{ __('app.zoom_out') }}">−</button>
                    <button type="button" class="btn small ghost" data-zoom="in" aria-label="{{ __('app.zoom_in') }}" title="{{ __('app.zoom_in') }}">+</button>
                </span>

                <button type="button" class="btn small ghost" onclick="window.showPageLoader?.(); window.location.reload()">{{ __('app.reload') }}</button>

                <details class="app-menu" id="app-menu">
                    <summary class="btn small ghost app-menu-toggle" aria-label="{{ __('app.menu.label') }}">☰</summary>
                    <div class="app-menu-menu">
                        <a href="{{ route('desktop.settings') }}">{{ __('app.settings') }}</a>
                        <a href="{{ route('desktop.about') }}">{{ __('app.menu.about') }}</a>
                        <button type="button" data-app-action="{{ route('desktop.window.toggle') }}">{{ __('app.menu.show_hide') }}</button>
                        <button type="button" data-app-action="{{ route('desktop.quit') }}">{{ __('app.menu.quit') }}</button>
                    </div>
                </details>
            </header>

            <div class="webmail">
                <iframe
                    id="webmail"
                    src="{{ $iframeUrl }}"
                    title="Roundcube Webmail"
                    allow="clipboard-read; clipboard-write; notifications"
                    data-panel-key="{{ ($activeTabKey ?? '') !== '' ? $activeTabKey : 'account:' . $currentAccount->getKey() }}"
                ></iframe>
            </div>

            <div id="avatar-progress" class="avatar-progress" hidden aria-live="polite" data-resize-url="{{ route('desktop.avatar_progress.position') }}">
                <button type="button" class="avatar-progress-minimize" id="avatar-progress-minimize" title="{{ __('app.avatar_progress.minimize') }}" aria-label="{{ __('app.avatar_progress.minimize') }}">×</button>
                <div class="avatar-progress-head">
                    <span class="avatar-progress-title" id="avatar-progress-title">{{ __('app.avatar_progress.title') }}</span>
                    <span class="avatar-progress-percent" id="avatar-progress-percent">0%</span>
                </div>
                <div class="avatar-progress-track" id="avatar-progress-track">
                    <div class="avatar-progress-fill" id="avatar-progress-fill"></div>
                </div>
                <div class="avatar-progress-current" id="avatar-progress-current"></div>
                <div class="avatar-progress-workers" id="avatar-progress-workers" hidden></div>
            </div>
        </div>
    </div>

    <div id="tab-preview" class="tab-preview" hidden aria-hidden="true">
        <iframe id="tab-preview-frame" tabindex="-1" sandbox="allow-same-origin" title=""></iframe>
    </div>

    @push('scripts')
        <script>
            const total = document.getElementById('unread-total');
            const unreadLabel = @json(__('app.unread_suffix'));
            const appMenu = document.getElementById('app-menu');
            const webmailFrame = document.getElementById('webmail');
            const csrf = document.querySelector('meta[name="csrf-token"]').content;
            const avatarProgressLabels = {
                title: @json(__('app.avatar_progress.title')),
                preparing: @json(__('app.avatar_progress.preparing')),
                ldap: @json(__('app.avatar_progress.ldap')),
                avatar: @json(__('app.avatar_progress.avatar')),
                domain: @json(__('app.avatar_progress.domain')),
                idle: @json(__('app.avatar_progress.idle')),
                none: @json(__('app.avatar_progress.none')),
                minimize: @json(__('app.avatar_progress.minimize')),
                restore: @json(__('app.avatar_progress.restore')),
            };
            const ldapCacheProgressLabels = {
                title: @json(__('app.ldap.cache_progress_title')),
                preparing: @json(__('app.ldap.cache_progress_preparing')),
                book: @json(__('app.ldap.cache_progress_book')),
                idle: @json(__('app.ldap.cache_progress_idle')),
            };
            const imapCacheProgressLabels = {
                title: @json(__('app.settings_page.imap_cache_progress_title')),
                preparing: @json(__('app.settings_page.imap_cache_progress_preparing')),
                book: @json(__('app.settings_page.imap_cache_progress_item')),
                idle: @json(__('app.settings_page.imap_cache_progress_idle')),
            };
            const avatarProgressSaveUrl = @json(route('desktop.avatar_progress.position'));
            let avatarProgressEnabled = @json($showAvatarProgress ?? false);
            let avatarProgressPosition = @json($avatarProgressPosition ?? null);
            const accountUrls = @json($accounts->mapWithKeys(fn ($a) => [(string) $a->getKey() => route('desktop.account', ['account' => $a])]));
            const homeUrl = @json(route('desktop.home'));
            const setupUrl = @json(route('desktop.setup'));
            const storeUrl = @json(route('desktop.tabs.store', ['account' => $currentAccount]));
            const batchStoreUrl = @json(route('desktop.tabs.store-batch', ['account' => $currentAccount]));
            const accountsUrl = @json(url('/accounts'));
            let currentAccountId = @json((string) $currentAccount->getKey());
            let authRedirecting = false;
            const accountIconUrls = @json($accounts->mapWithKeys(fn ($a) => [(string) $a->getKey() => route('desktop.account.icon', ['account' => $a])]));
            const accountColors = @json($accounts->mapWithKeys(fn ($a) => [(string) $a->getKey() => app(\App\Services\Desktop\AccountColor::class)->display($a)]));
            let accountState = @json($accountInitialStates);
            const accountOfflineStates = new Map();
            const tabLabels = {
                close: @json(__('app.tabs.close')),
                goToEmail: @json(__('app.tabs.go_to_email')),
                closeMany: @json(__('app.tabs.close_many')),
                closeOthers: @json(__('app.tabs.close_others')),
                closeSelected: @json(__('app.tabs.close_selected')),
                closeAll: @json(__('app.tabs.close_all')),
                openWindow: @json(__('app.tabs.open_window')),
                recent: @json(__('app.tabs.recent')),
                noRecent: @json(__('app.tabs.no_recent')),
                noSubject: @json(__('app.tabs.no_subject')),
                tooMany: @json(__('app.tabs.too_many')),
                allPinned: @json(__('app.tabs.all_pinned')),
                autoCloseConfirm: @json(__('app.tabs.auto_close_confirm')),
                maxTabs: @json(\App\Services\Desktop\TabManager::MAX_TABS),
                addAccount: @json(__('app.tabs.add_account')),
                deleteTrash: @json(__('app.tabs.delete_trash')),
                deleteTrashMany: @json(__('app.tabs.delete_trash_many')),
                deletePermanent: @json(__('app.tabs.delete_permanent')),
                deletePermanentMany: @json(__('app.tabs.delete_permanent_many')),
                deletePermanentConfirm: @json(__('app.tabs.delete_permanent_confirm')),
                flagged: @json(__('app.tabs.flagged')),
                spam: @json(__('app.tabs.spam')),
                spamBadge: @json(__('app.tabs.spam_badge')),
                pinned: @json(__('app.tabs.pinned')),
                pin: @json(__('app.tabs.pin')),
                unpin: @json(__('app.tabs.unpin')),
                pinMany: @json(__('app.tabs.pin_many')),
                unpinMany: @json(__('app.tabs.unpin_many')),
            };
            const tabPreviewsEnabled = @json($tabPreviewsEnabled ?? true);
            let closedTabs = @json($closedTabs ?? []);
            const markedTabs = new Set();
            let markAnchorKey = '';

            // A backdrop covers the window while the app menu is open, so a click
            // anywhere (including inside a Roundcube iframe, which does not reach this
            // document) closes it. The menu is lifted above the backdrop only while open.
            let appMenuBackdrop = null;

            const closeAppMenu = () => {
                if (appMenu) {
                    appMenu.open = false;
                }
                appMenuBackdrop?.remove();
                appMenuBackdrop = null;
            };

            const openAppMenuBackdrop = () => {
                if (appMenuBackdrop) {
                    return;
                }

                appMenuBackdrop = document.createElement('div');
                appMenuBackdrop.className = 'app-menu-backdrop';
                ['pointerdown', 'mousedown', 'click', 'contextmenu'].forEach((type) => {
                    appMenuBackdrop.addEventListener(type, (tap) => {
                        tap.preventDefault();
                        tap.stopPropagation();
                        closeAppMenu();
                    });
                });
                document.body.appendChild(appMenuBackdrop);
            };

            appMenu?.addEventListener('toggle', () => {
                if (appMenu.open) {
                    openAppMenuBackdrop();
                } else {
                    appMenuBackdrop?.remove();
                    appMenuBackdrop = null;
                }
            });

            document.addEventListener('click', (event) => {
                if (appMenu && !appMenu.contains(event.target)) {
                    closeAppMenu();
                }
            });

            window.addEventListener('message', async (event) => {
                try {
                    const origin = new URL(event.origin);

                    if (!['127.0.0.1', 'localhost', '[::1]'].includes(origin.hostname)) {
                        return;
                    }
                } catch (error) {
                    return;
                }

                const data = event.data;

                if (!data) {
                    return;
                }

                if (data.type === 'desktop-switch-account') {
                    // The switcher is hosted by the shell, so its messages arrive
                    // here directly.
                    const url = accountUrls[String(data.accountId)];

                    if (url) {
                        window.showPageLoader?.();
                        window.location.href = url;
                    }

                    return;
                }

                if (data.type === 'desktop-show-mailbox') {
                    showMailbox(data.accountId || currentAccountId);

                    return;
                }

                if (data.type === 'desktop-open-message' && data.uid) {
                    openMessageTab(data.uid, data.mailbox || 'INBOX', data.subject, data.sender, data.senderEmail, !!data.flagged, !!data.spam);

                    return;
                }

                if (data.type === 'desktop-drag-start') {
                    hideTabPreview();
                    dragActive = true;
                    dragCount = Math.max(1, Number(data.count) || 1);
                    dragSubject = String(data.subject || '');
                    document.body.classList.add('message-dragging');

                    return;
                }

                if (data.type === 'desktop-drag-position') {
                    updateDragPreview(data, event.source);

                    return;
                }

                if (data.type === 'desktop-drag-end') {
                    // dragend is posted just before the drop message; keep the
                    // preview briefly so its position can be read on drop.
                    clearTimeout(dragEndTimer);
                    dragEndTimer = setTimeout(() => {
                        dragEndTimer = null;
                        endDragPreview();
                    }, 150);

                    return;
                }

                if (data.type === 'desktop-drag-message' && (Array.isArray(data.messages) || data.uid)) {
                    clearTimeout(dragEndTimer);
                    dragEndTimer = null;
                    const anchor = dragPreview?.nextElementSibling?.dataset?.tabKey || '';
                    endDragPreview();
                    handleMessageDragDrop(data, event.source, anchor);

                    return;
                }

                if (data.type === 'desktop-close-tab') {
                    // A message tab deleted its message from Roundcube; close it.
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);

                    if (sender && !sender[0].startsWith('account:')) {
                        closeTab(sender[0], true);
                    }

                    return;
                }

                if (data.type === 'desktop-refresh-tab-icons') {
                    // Refresh only the tab(s) of the messages whose avatar loaded.
                    let accountId = String(currentAccountId);
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);

                    if (sender) {
                        const panelKey = sender[0];

                        if (panelKey.startsWith('account:')) {
                            accountId = panelKey.slice('account:'.length);
                        } else if (panelKey.startsWith('message:')) {
                            accountId = panelKey.split(':')[1] || accountId;
                        }
                    }

                    const items = Array.isArray(data.items)
                        ? data.items
                        : (data.uid ? [{ uid: data.uid, mailbox: data.mailbox }] : []);
                    let refreshed = false;

                    items.forEach((item) => {
                        if (!item?.uid) {
                            return;
                        }

                        const key = `message:${accountId}:${item.mailbox || 'INBOX'}:${item.uid}`;

                        if (tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(key)}"]`)) {
                            refreshTabIcons(key);
                            refreshed = true;
                        }
                    });

                    if (!refreshed) {
                        refreshTabIcons(tabbar?.dataset.active || null);
                    }

                    return;
                }

                if (data.type === 'desktop-tab-updated' && data.uid) {
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);
                    const key = sender && sender[0].startsWith('message:') ? sender[0] : '';

                    if (key) {
                        refreshTabData(key, data);
                    }

                    return;
                }

                if (data.type === 'desktop-page-title') {
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);
                    const panelKey = sender ? sender[0] : '';

                    if (panelKey) {
                        const title = String(data.title || '').trim();

                        if (title !== '') {
                            pageTitles.set(panelKey, title);
                        } else {
                            pageTitles.delete(panelKey);
                        }

                        if (panelKey === activePanelKey) {
                            updateWindowTitle(panelKey);
                        }
                    }

                    return;
                }

                if (data.type === 'desktop-clipboard-write' && typeof data.text === 'string') {
                    fetch('{{ route('desktop.clipboard.write') }}', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ text: data.text }),
                    }).catch(() => {});

                    return;
                }

                if (data.type === 'desktop-clipboard-image' && typeof data.image === 'string') {
                    fetch('{{ route('desktop.clipboard.image') }}', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ image: data.image }),
                    }).catch(() => {});

                    return;
                }

                if (data.type === 'desktop-clipboard-read' && data.id) {
                    fetch('{{ route('desktop.clipboard.read') }}', {
                        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    }).then((response) => (response.ok ? response.json() : null))
                        .then((result) => {
                            event.source?.postMessage({
                                type: 'desktop-clipboard-result',
                                id: data.id,
                                text: result?.text || '',
                            }, '*');
                        })
                        .catch(() => {
                            event.source?.postMessage({ type: 'desktop-clipboard-result', id: data.id, text: '' }, '*');
                        });

                    return;
                }

                if (data.type === 'desktop-tab-message-deleted') {
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);
                    let accountId = String(currentAccountId);

                    if (sender) {
                        const panelKey = sender[0];

                        if (panelKey.startsWith('account:')) {
                            accountId = panelKey.slice('account:'.length);
                        } else if (panelKey.startsWith('message:')) {
                            accountId = panelKey.split(':')[1] || accountId;
                        }
                    }

                    const mailboxFrame = panels.get('account:' + accountId);

                    mailboxFrame?.contentWindow?.postMessage({
                        type: 'desktop-refresh-mailbox',
                        mailbox: data.mailbox || 'INBOX',
                        uid: Number(data.uid) || 0,
                    }, '*');

                    return;
                }

                if (data.type === 'desktop-messages-deleted' && Array.isArray(data.uids) && data.uids.length) {
                    let accountId = String(currentAccountId);
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);

                    if (sender) {
                        const panelKey = sender[0];

                        if (panelKey.startsWith('account:')) {
                            accountId = panelKey.slice('account:'.length);
                        } else if (panelKey.startsWith('message:')) {
                            accountId = panelKey.split(':')[1] || accountId;
                        }
                    }

                    fetch('{{ route('desktop.tabs.forget_closed') }}', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            account_id: Number(accountId),
                            mailbox: data.mailbox || 'INBOX',
                            uids: data.uids,
                        }),
                    }).then((response) => (response.ok ? response.json() : null))
                        .then((result) => {
                            if (!result) {
                                return;
                            }

                            if (result.closed) {
                                closedTabs = result.closed;
                            }

                            const removed = Array.isArray(result.removed) ? result.removed : [];

                            if (removed.length && Array.isArray(result.tabs)) {
                                const activeBefore = tabbar?.dataset.active || '';
                                let activeRemoved = false;

                                removed.forEach((key) => {
                                    removePanel(key);
                                    markedTabs.delete(key);

                                    if (key === activeBefore) {
                                        activeRemoved = true;
                                    }
                                });

                                replaceTabs(result.tabs, activeRemoved ? '' : activeBefore);

                                if (activeRemoved) {
                                    showMailbox(String(result.account_id || accountId));
                                }
                            }
                        })
                        .catch(() => {});

                    return;
                }

                if (data.type === 'desktop-open-messages' && Array.isArray(data.messages) && data.messages.length) {
                    let accountId = String(currentAccountId);
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);

                    if (sender) {
                        const panelKey = sender[0];

                        if (panelKey.startsWith('account:')) {
                            accountId = panelKey.slice('account:'.length);
                        } else if (panelKey.startsWith('message:')) {
                            accountId = panelKey.split(':')[1] || accountId;
                        }
                    }

                    const mailbox = data.mailbox || 'INBOX';

                    if (data.messages.length === 1) {
                        const message = data.messages[0];
                        openMessageTab(message.uid, mailbox, message.subject, message.sender, message.senderEmail, !!message.flagged, !!message.spam);
                    } else {
                        openMessageTabs(data.messages, mailbox, '', accountId);
                    }

                    return;
                }

                if (data.type === 'desktop-test-notification' && data.uid) {
                    let accountId = String(currentAccountId);
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);

                    if (sender) {
                        const panelKey = sender[0];

                        if (panelKey.startsWith('account:')) {
                            accountId = panelKey.slice('account:'.length);
                        } else if (panelKey.startsWith('message:')) {
                            accountId = panelKey.split(':')[1] || accountId;
                        }
                    }

                    fetch('{{ route('desktop.test_notification') }}', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            uid: data.uid,
                            account_id: Number(accountId) || undefined,
                            mailbox: data.mailbox || 'INBOX',
                            subject: data.subject,
                            sender: data.sender,
                            sender_email: data.senderEmail,
                            role: data.role || 'from',
                            recipient: data.recipient,
                            recipient_email: data.recipientEmail,
                        }),
                    }).catch(() => {});

                    return;
                }

                if (data.type === 'desktop-open-attachment' && data.url) {
                    try {
                        const url = new URL(data.url, window.location.href);

                        if (/^https?:$/.test(url.protocol)) {
                            window.open(url.href, '_blank', 'noopener');
                        }
                    } catch (error) {
                        // Ignore malformed URLs.
                    }

                    return;
                }

                if (data.type === 'desktop-unread-changes' || data.type === 'desktop-unread-recount') {
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);
                    let accountId = String(currentAccountId);

                    if (sender) {
                        const panelKey = sender[0];

                        if (panelKey.startsWith('account:')) {
                            accountId = panelKey.slice('account:'.length);
                        } else if (panelKey.startsWith('message:')) {
                            accountId = panelKey.split(':')[1] || accountId;
                        }
                    }

                    const payload = { recount: true };

                    fetch(`/accounts/${encodeURIComponent(accountId)}/unread`, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify(payload),
                    })
                        .then((response) => (response.ok ? response.json() : null))
                        .then((result) => {
                            if (result?.ok) {
                                refreshStatus();
                            }
                        })
                        .catch(() => {});

                    return;
                }

                if (data.type === 'desktop-mailbox-state' && data.mailbox) {
                    // Identify the sending frame, not the visible one: the report
                    // comes from a background account mailbox too.
                    const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === event.source);
                    const key = sender ? sender[0] : '';

                    if (key.startsWith('account:')) {
                        const accountId = key.slice('account:'.length);

                        fetch('/accounts/' + encodeURIComponent(accountId) + '/mailbox-state', {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                            body: JSON.stringify({ mailbox: data.mailbox, action: data.action || '', uid: data.uid || '', emails: Array.isArray(data.emails) ? data.emails : [] }),
                        }).catch(() => {});
                    }

                    return;
                }

                if (data.type === 'desktop-add-account') {
                    window.showPageLoader?.();
                    window.location.href = setupUrl;

                    return;
                }

                if (data.type !== 'roundcube-theme' || !['light', 'dark'].includes(data.mode)) {
                    return;
                }

                if (document.documentElement.dataset.themePreference === data.mode) {
                    return;
                }

                document.documentElement.dataset.theme = data.mode;
                document.documentElement.dataset.themePreference = data.mode;

                await fetch('{{ route('desktop.theme') }}', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrf,
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ theme: data.mode }),
                });
            });

            document.querySelectorAll('[data-zoom]').forEach((button) => {
                button.addEventListener('click', async () => {
                    await fetch('{{ route('desktop.zoom') }}', {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ direction: button.dataset.zoom }),
                    });
                });
            });

            document.querySelectorAll('[data-app-action]').forEach((button) => {
                button.addEventListener('click', async () => {
                    closeAppMenu();

                    await fetch(button.dataset.appAction, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                        },
                    });
                });
            });


            const tabbar = document.getElementById('tabbar');
            const tabbarTabs = document.getElementById('tabbar-tabs');
            const tabbarScrollTrack = document.getElementById('tabbar-scroll');
            const tabbarScrollThumb = document.getElementById('tabbar-scroll-thumb');
            let draggedKey = null;
            let draggedKeys = [];
            let dragHideTimer = null;
            let tabMenu = null;
            let tabMenuBackdrop = null;

            // Scroll the tab strip just enough to make a tab fully visible.
            const revealTabElement = (element) => {
                if (!element || !tabbarTabs) {
                    return;
                }

                const strip = tabbarTabs.getBoundingClientRect();
                const rect = element.getBoundingClientRect();

                if (rect.width === 0) {
                    return;
                }

                const margin = 12;

                if (rect.left < strip.left + margin) {
                    tabbarTabs.scrollLeft -= strip.left + margin - rect.left;
                } else if (rect.right > strip.right - margin) {
                    tabbarTabs.scrollLeft += rect.right - (strip.right - margin);
                }
            };

            const setActiveTab = (key) => {
                tabbar?.setAttribute('data-active', key || '');
                tabbarTabs?.querySelectorAll('[data-tab-key]').forEach((item) => {
                    const active = (item.dataset.tabKey || '') === (key || '');
                    item.classList.toggle('active', active);

                    if (active) {
                        revealTabElement(item);
                    }
                });
            };

            // Multi-marked tabs: Ctrl/Cmd-click toggles, Shift-click selects a range.
            const syncMarkedTabs = () => {
                if (!tabbarTabs) {
                    return;
                }

                const present = new Set();

                tabbarTabs.querySelectorAll('[data-tab-key]').forEach((tab) => {
                    const key = tab.dataset.tabKey;
                    present.add(key);

                    if (!markedTabs.has(key)) {
                        markedTabs.delete(key);
                    }

                    tab.classList.toggle('marked', markedTabs.has(key));
                });

                markedTabs.forEach((key) => {
                    if (!present.has(key)) {
                        markedTabs.delete(key);
                    }
                });
            };

            const toggleMarkedTab = (key) => {
                if (markedTabs.has(key)) {
                    markedTabs.delete(key);
                } else {
                    // Multi-selecting also includes the currently open tab.
                    const active = tabbar?.dataset.active || '';

                    if (active && active !== key) {
                        markedTabs.add(active);
                    }

                    markedTabs.add(key);
                }

                markAnchorKey = key;
                syncMarkedTabs();
            };

            const markRangeTo = (key) => {
                const keys = Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || []).map((tab) => tab.dataset.tabKey);
                const from = keys.indexOf(markAnchorKey || tabbar?.dataset.active || '');
                const to = keys.indexOf(key);

                if (from === -1 || to === -1) {
                    markedTabs.add(key);
                    markAnchorKey = key;
                    syncMarkedTabs();

                    return;
                }

                const [start, end] = from <= to ? [from, to] : [to, from];
                markedTabs.clear();

                for (let index = start; index <= end; index++) {
                    markedTabs.add(keys[index]);
                }

                const active = tabbar?.dataset.active || '';

                if (active && keys.includes(active)) {
                    markedTabs.add(active);
                }

                syncMarkedTabs();
            };

            const clearMarkedTabs = () => {
                if (markedTabs.size === 0) {
                    return;
                }

                markedTabs.clear();
                syncMarkedTabs();
            };

            const targetsFor = (key) => (markedTabs.has(key) ? Array.from(markedTabs) : [key]);

            // Marked tabs in their visual (strip) order.
            const markedTabKeys = () => Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || [])
                .map((item) => item.dataset.tabKey)
                .filter((key) => markedTabs.has(key));

            // Force tab sender icons to load again after the mailbox view fetched
            // a Gravatar (or prev/next switched the message), bypassing the cache.
            let iconRefresh = 0;
            const refreshTabIcons = (key = null) => {
                const stamp = `${Date.now().toString(36)}${(++iconRefresh).toString(36)}`;
                const target = key || tabbar?.dataset.active || '';
                const tab = target
                    ? tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(target)}"]:not(.tab-pending)`)
                    : null;
                const images = tab
                    ? tab.querySelectorAll('.tab-sender-icon')
                    : tabbarTabs?.querySelectorAll('.tab-sender-icon') || [];

                images.forEach((image) => {
                    try {
                        const url = new URL(image.src, window.location.href);
                        url.searchParams.set('_r', stamp);
                        image.src = url.href;
                    } catch (error) {
                        // Keep the previous icon.
                    }
                });
            };

            const accountsSlot = document.getElementById('desktop-accounts-slot');

            // A backdrop covers the window while the accounts menu is open, so a click
            // anywhere (including inside a Roundcube iframe, which does not reach this
            // document) closes it. The slot is lifted above the backdrop only while open.
            let accountsBackdrop = null;

            const closeAccountsMenu = () => {
                accountsSlot?.querySelectorAll('.desktop-accounts-menu').forEach((menu) => {
                    menu.hidden = true;
                });
                accountsSlot?.querySelectorAll('.desktop-accounts-toggle').forEach((toggle) => {
                    toggle.setAttribute('aria-expanded', 'false');
                });
                accountsSlot?.classList.remove('accounts-open');
                accountsBackdrop?.remove();
                accountsBackdrop = null;
            };

            const openAccountsMenu = (menu, toggle) => {
                closeAccountsMenu();
                menu.hidden = false;
                toggle.setAttribute('aria-expanded', 'true');
                accountsSlot?.classList.add('accounts-open');

                accountsBackdrop = document.createElement('div');
                accountsBackdrop.className = 'accounts-menu-backdrop';
                ['pointerdown', 'mousedown', 'click', 'contextmenu'].forEach((type) => {
                    accountsBackdrop.addEventListener(type, (tap) => {
                        tap.preventDefault();
                        tap.stopPropagation();
                        closeAccountsMenu();
                    });
                });
                document.body.appendChild(accountsBackdrop);
            };

            const bindAccountSwitcher = () => {
                const root = accountsSlot?.querySelector('.desktop-accounts');
                const toggle = root?.querySelector('.desktop-accounts-toggle');
                const menu = root?.querySelector('.desktop-accounts-menu');

                if (!root || !toggle || !menu || root.dataset.bound === '1') {
                    return;
                }

                root.dataset.bound = '1';

                toggle.addEventListener('click', (event) => {
                    event.stopPropagation();

                    const activeTab = tabbar?.dataset.active || '';

                    if (activeTab !== '') {
                        // Showing a message: switch back to the account mailbox
                        // first; the next click opens the dropdown.
                        showMailbox(currentAccountId);

                        return;
                    }

                    if (menu.hidden) {
                        openAccountsMenu(menu, toggle);
                    } else {
                        closeAccountsMenu();
                    }
                });

                // Right-click always opens the account list, whichever view is shown
                // (mailbox or message tab), and does not switch the view.
                root.addEventListener('contextmenu', (event) => {
                    event.preventDefault();
                    event.stopPropagation();

                    if (menu.hidden) {
                        openAccountsMenu(menu, toggle);
                    } else {
                        closeAccountsMenu();
                    }
                });

                menu.querySelectorAll('[data-account-link], .desktop-account-add').forEach((link) => {
                    link.addEventListener('click', (event) => {
                        // Account links switch in place so their cached frames are
                        // reused instantly; only the add-account link navigates.
                        if (link.classList.contains('desktop-account-add') || !link.dataset.accountLink) {
                            window.showPageLoader?.();

                            return;
                        }

                        if (link.classList.contains('disabled') || link.getAttribute('aria-disabled') === 'true') {
                            event.preventDefault();

                            const id = new URL(link.href, window.location.href).pathname.split('/').pop();
                            const state = accountState[id];

                            if (state?.authFailed && state?.editUrl) {
                                closeAccountsMenu();
                                window.location.href = state.editUrl;
                            }

                            return;
                        }

                        event.preventDefault();

                        const id = new URL(link.href, window.location.href).pathname.split('/').pop();
                        closeAccountsMenu();
                        showMailbox(id);
                    });
                });
            };

            // Keep the toggle icon, badge and the selected dropdown item in step
            // with the account whose mail is shown.
            const syncAccountToggle = () => {
                const root = accountsSlot?.querySelector('.desktop-accounts');

                if (!root) {
                    return;
                }

                const id = String(currentAccountId);
                const icon = root.querySelector('.desktop-accounts-icon');
                const badge = root.querySelector('.desktop-accounts-badge');

                if (icon && accountIconUrls[id]) {
                    icon.src = accountIconUrls[id];
                }

                const toggle = root.querySelector('.desktop-accounts-toggle');

                if (toggle) {
                    if (accountColors[id]) {
                        toggle.style.setProperty('--account-color', accountColors[id]);
                    } else {
                        toggle.style.removeProperty('--account-color');
                    }
                }

                const unread = Number(accountState[id]?.unread ?? 0);

                if (badge) {
                    badge.textContent = unread;
                    badge.hidden = unread <= 0;
                } else if (unread > 0) {
                    const created = document.createElement('span');
                    created.className = 'desktop-accounts-badge';
                    created.textContent = unread;
                    root.querySelector('.desktop-accounts-toggle')?.appendChild(created);
                }

                root.querySelectorAll('[data-account-link]').forEach((link) => {
                    const linkId = new URL(link.href, window.location.href).pathname.split('/').pop();
                    const isCurrent = String(linkId) === id;

                    link.classList.toggle('selected', isCurrent);

                    if (isCurrent) {
                        link.setAttribute('aria-current', 'true');
                    } else {
                        link.removeAttribute('aria-current');
                    }
                });
            };

            const showPendingNotifications = (items) => {
                (items || []).forEach((item) => {
                    if (item?.message) {
                        window.AppNotify?.(item.message, item.type || 'warning');
                    }
                });
            };

            const updateAccountSwitcher = (accounts, display) => {
                bindAccountSwitcher();

                const root = accountsSlot?.querySelector('.desktop-accounts');

                if (!root) {
                    return;
                }

                const byId = new Map(accounts.map((account) => [String(account.id), account]));
                const showCounts = display?.accounts !== false;
                accounts.forEach((account) => {
                    const id = String(account.id);
                    const unread = Number(account.unread || 0);
                    const previous = accountState[id]?.unread;

                    accountState[id] = {
                        ...(accountState[id] || {}),
                        unread,
                        authFailed: Boolean(account.imap_auth_failed),
                        editUrl: account.edit_url || accountState[id]?.editUrl,
                    };

                    if (previous !== undefined && Number(previous) !== unread) {
                        const frame = panels.get('account:' + id);

                        try {
                            frame?.contentWindow?.postMessage({ type: 'desktop-checkmail' }, '*');
                        } catch (error) {
                            // Cross-origin or detached frame.
                        }
                    }
                });
                syncAccountToggle();

                root.querySelectorAll('[data-account-link]').forEach((link) => {
                    const accountId = new URL(link.href, window.location.href).pathname.split('/').pop();
                    const account = byId.get(String(accountId));
                    const isCurrent = String(accountId) === String(currentAccountId);

                    link.classList.toggle('selected', isCurrent);

                    if (isCurrent) {
                        link.setAttribute('aria-current', 'true');
                    } else {
                        link.removeAttribute('aria-current');
                    }

                    if (!account) {
                        return;
                    }

                    const isDisabled = account.active === false;

                    link.classList.toggle('disabled', isDisabled);

                    if (isDisabled) {
                        link.setAttribute('aria-disabled', 'true');
                        link.tabIndex = -1;
                    } else {
                        link.removeAttribute('aria-disabled');
                        link.removeAttribute('tabindex');
                    }

                    link.querySelector('.desktop-account-name').textContent = account.name;

                    let count = link.querySelector('.desktop-account-count');

                    if (showCounts && !isDisabled && account.unread > 0) {
                        if (!count) {
                            count = document.createElement('span');
                            count.className = 'desktop-account-count';
                            link.appendChild(count);
                        }

                        count.textContent = account.unread;
                    } else if (count) {
                        count.remove();
                    }
                });
            };

            bindAccountSwitcher();

            // Initial badge sync without waiting for the first status poll.
            fetch(homeUrl.replace(/\/$/, '') + '/status', {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            }).then((response) => response.ok ? response.json() : null)
                .then((data) => {
                    if (!data) {
                        return;
                    }

                    showPendingNotifications(data.notifications);
                    updateAccountSwitcher(data.accounts || [], data.display || {});
                })
                .catch(() => {});

            document.addEventListener('click', (event) => {
                if (!accountsSlot || !accountsSlot.contains(event.target)) {
                    closeAccountsMenu();
                }
            });

            // A click on the shell chrome (tabs, account switcher, toolbar) is the
            // user asking for a response. If the webmail frame is stuck behind a
            // stale busy lock, release it so its toolbar works again. Idempotent:
            // an idle frame ignores the message.
            document.querySelector('header.toolbar')?.addEventListener('pointerdown', () => {
                const frame = activeFrame();

                try {
                    frame?.contentWindow?.postMessage({ type: 'desktop-force-idle' }, '*');
                } catch (error) {
                    // Cross-origin or detached frame.
                }
            }, { capture: true, passive: true });

            // Each toolbar/loading action takes a token. A newer action bumps the
            // token, so a pending one is superseded at once instead of later
            // overriding the action the user just asked for.
            let navSeq = 0;
            let pendingSwitch = null;
            const beginNav = () => ++navSeq;
            const isCurrentNav = (token) => token === navSeq;

            // Every account mailbox and every tab keeps its own iframe. Switching
            // shows the cached frame at once (no reload, no loader), and a frame
            // whose server goes away keeps its last rendered interface.
            const webmailContainer = document.querySelector('.webmail');
            const panels = new Map();

            // Keep every open account iframe's Roundcube session alive even when
            // hidden and its timers are throttled.
            setInterval(() => {
                Array.from(webmailContainer?.querySelectorAll('iframe') || []).forEach((frame) => {
                    try {
                        frame.contentWindow?.postMessage({ type: 'desktop-keepalive' }, '*');
                    } catch (error) {
                        // Detached or loading frame.
                    }
                });
            }, 4 * 60 * 1000);
            const pageTitles = new Map();
            let activePanelKey = webmailFrame?.dataset?.panelKey || '';

            const unreadRecountAt = new Map();
            const requestUnreadRecount = (accountId) => {
                const id = String(accountId || '');

                if (!id) {
                    return;
                }

                const now = Date.now();

                if (now - (unreadRecountAt.get(id) || 0) < 2000) {
                    return;
                }

                unreadRecountAt.set(id, now);

                fetch(`/accounts/${encodeURIComponent(id)}/unread`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrf,
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ recount: true }),
                })
                    .then((response) => (response.ok ? response.json() : null))
                    .then((result) => {
                        if (result?.ok) {
                            refreshStatus();
                        }
                    })
                    .catch(() => {});
            };

            const updateWindowTitle = (panelKey) => {
                const key = String(panelKey || activePanelKey || '');
                let contextTitle = pageTitles.get(key) || '';

                if (!contextTitle && key.startsWith('message:')) {
                    const tab = tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(key)}"]`);
                    contextTitle = tab?.querySelector('.tab-title')?.textContent?.trim() || '';
                }

                contextTitle = contextTitle.replace(/^(?:Roundcube Desktop\s*::\s*)+/i, '').trim();
                document.title = contextTitle
                    ? `Roundcube Desktop :: ${contextTitle}`
                    : 'Roundcube Desktop';
            };

            Array.from(webmailContainer?.querySelectorAll('iframe') || []).forEach((frame) => {
                if (frame.dataset.panelKey) {
                    panels.set(frame.dataset.panelKey, frame);
                }
            });

            const showPanel = (frame) => {
                Array.from(webmailContainer?.querySelectorAll('iframe') || []).forEach((item) => {
                    item.style.display = item === frame ? 'block' : 'none';
                });

                activePanelKey = frame.dataset.panelKey || activePanelKey;
                updateWindowTitle(activePanelKey);

                if (activePanelKey.startsWith('account:')) {
                    requestUnreadRecount(activePanelKey.slice('account:'.length));
                }

                // Hidden frames (created while a restored tab was shown) can miss
                // Roundcube's list initialization; ask the frame to re-check now
                // that it is visible. Repeat because the frame script may still be
                // loading when the first message arrives.
                [0, 500].forEach((delay) => {
                    window.setTimeout(() => {
                        try {
                            frame.contentWindow?.postMessage({ type: 'desktop-panel-shown' }, '*');
                        } catch (error) {
                            // Cross-origin frame not ready.
                        }
                    }, delay);
                });
            };

            const removePanel = (key) => {
                const frame = panels.get(key);

                if (!frame) {
                    return;
                }

                if (frame === panels.get(activePanelKey)) {
                    activePanelKey = '';
                }

                pageTitles.delete(key);
                frame.remove();
                panels.delete(key);
            };

            const activeFrame = () => panels.get(activePanelKey) || null;

            // While messages are dragged over the tab bar, show a temporary tab
            // with the drop animation and a grabbing cursor.
            let dragPreview = null;
            let dragActive = false;
            let tabDragPreview = null;
            let tabDragPreviewKey = '';
            let tabDragDropped = false;
            let dragCount = 1;
            let dragSubject = '';
            let dragEndTimer = null;
            let dragPreviewKey = '';
            let dragMoveTimer = null;
            let dragMoveX = 0;

            const clearDragPreview = () => {
                clearTimeout(dragMoveTimer);
                dragMoveTimer = null;
                dragPreview?.remove();
                dragPreview = null;
                dragPreviewKey = '';
                tabbar?.classList.remove('drag-over');
                syncTabbarOverflow();
            };

            const showDragPreview = () => {
                if (!tabbarTabs || dragPreview) {
                    return;
                }

                dragPreview = document.createElement('span');
                dragPreview.className = 'tab tab-drop-preview';
                dragPreview.textContent = dragCount > 1 ? `+${dragCount}` : '+';
                dragPreview.title = dragSubject;
                tabbar?.classList.add('drag-over');
            };

            // Put the preview where the pointer is, and scroll it into view when
            // the strip is scrolled (many tabs).
            const placeDragPreview = (pointX) => {
                if (!tabbarTabs || !dragPreview) {
                    return;
                }

                const tabs = Array.from(tabbarTabs.querySelectorAll('[data-tab-key]'));
                const stripRect = tabbarTabs.getBoundingClientRect();
                const contentX = pointX - stripRect.left + tabbarTabs.scrollLeft;
                const offsetBase = tabbarTabs.offsetLeft;
                let reference = null;
                let after = false;

                for (const item of tabs) {
                    const center = (item.offsetLeft - offsetBase) + item.offsetWidth / 2;

                    if (contentX < center) {
                        reference = item;
                        after = false;
                        break;
                    }

                    reference = item;
                    after = true;
                }

                const placement = (reference?.dataset.tabKey || '') + (reference ? (after ? ':after' : ':before') : ':end');

                // Do not move the preview while the insertion point is unchanged;
                // re-inserting it would restart the drop-in animation on every move.
                if (placement === dragPreviewKey) {
                    return;
                }

                dragPreviewKey = placement;

                animateTabStripReorder(() => {
                    if (reference) {
                        reference.insertAdjacentElement(after ? 'afterend' : 'beforebegin', dragPreview);
                    } else {
                        tabbarTabs.appendChild(dragPreview);
                    }

                    const strip = tabbarTabs.getBoundingClientRect();
                    const preview = dragPreview.getBoundingClientRect();
                    const margin = 12;

                    if (preview.left < strip.left + margin) {
                        tabbarTabs.scrollLeft -= (strip.left + margin - preview.left);
                    } else if (preview.right > strip.right - margin) {
                        tabbarTabs.scrollLeft += (preview.right - strip.right + margin);
                    }

                    dragPreview.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                    syncTabbarOverflow();
                });
            };

            // Throttle pointer-driven placement so the preview animation is not
            // restarted on every mouse move.
            const requestDragPreview = (pointX) => {
                dragMoveX = pointX;

                if (dragMoveTimer) {
                    return;
                }

                placeDragPreview(dragMoveX);
                dragMoveTimer = setTimeout(() => {
                    dragMoveTimer = null;

                    if (dragPreview) {
                        placeDragPreview(dragMoveX);
                    }
                }, 70);
            };

            const updateDragPreview = (data, source) => {
                if (!dragActive) {
                    return;
                }

                const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === source);

                if (!sender) {
                    return;
                }

                const rect = sender[1].getBoundingClientRect();
                const pointX = rect.left + Number(data.x);
                const pointY = rect.top + Number(data.y);
                const tabsRect = tabbar?.getBoundingClientRect();
                const over = tabsRect
                    && pointX >= tabsRect.left && pointX <= tabsRect.right
                    && pointY >= tabsRect.top && pointY <= tabsRect.bottom;

                if (over) {
                    showDragPreview();
                    requestDragPreview(pointX);
                } else {
                    clearDragPreview();
                }
            };

            const endDragPreview = () => {
                dragActive = false;
                document.body.classList.remove('message-dragging');
                clearDragPreview();
            };

            const clearTabDragPreview = () => {
                tabDragPreview?.remove();
                tabDragPreview = null;
                tabDragPreviewKey = '';
            };

            // Reuse the message-drag drop preview (the dashed "+" / "+N" tab with
            // the drop-in animation) to mark where the dragged tab(s) will land.
            const showTabDragPreview = () => {
                if (!tabbarTabs) {
                    return null;
                }

                if (!tabDragPreview) {
                    tabDragPreview = document.createElement('span');
                    tabDragPreview.className = 'tab tab-drop-preview';
                    tabDragPreview.setAttribute('aria-hidden', 'true');
                }

                const count = Math.max(1, draggedKeys.length);
                tabDragPreview.textContent = count > 1 ? `+${count}` : '+';

                return tabDragPreview;
            };

            // FLIP: animate tabs and the drop placeholder to their new slots
            // whenever the placeholder or dropped tabs move them in the strip.
            const animateTabStripReorder = (mutate) => {
                if (!tabbarTabs) {
                    mutate();

                    return;
                }

                const selector = '[data-tab-key]:not(.dragging):not(.tab-dragged-hidden):not(.tab-closing), .tab-drop-preview';
                const items = Array.from(tabbarTabs.querySelectorAll(selector));
                const scrollBefore = tabbarTabs.scrollLeft;
                const before = new Map();

                // Measure current visual positions (including in-flight FLIP
                // animations) before replacing them so rapid moves stay smooth.
                items.forEach((item) => before.set(item, item.getBoundingClientRect().left));
                items.forEach((item) => {
                    item.getAnimations()
                        .filter((animation) => animation.id === 'tab-shift')
                        .forEach((animation) => animation.cancel());
                });

                mutate();

                const scrollDelta = tabbarTabs.scrollLeft - scrollBefore;

                tabbarTabs.querySelectorAll(selector).forEach((item) => {
                    const previous = before.get(item);

                    if (previous === undefined) {
                        return;
                    }

                    const rect = item.getBoundingClientRect();
                    const dx = previous - rect.left - scrollDelta;

                    if (Math.abs(dx) < 0.5) {
                        return;
                    }

                    const placeholder = item.classList.contains('tab-drop-preview');
                    const animation = placeholder
                        ? item.animate(
                            [{ translate: `${dx}px 0` }, { translate: '0 0' }],
                            { duration: 220, easing: 'cubic-bezier(.22, .61, .36, 1)' },
                        )
                        : item.animate(
                            [{ transform: `translateX(${dx}px)` }, { transform: 'translateX(0)' }],
                            { duration: 220, easing: 'cubic-bezier(.22, .61, .36, 1)' },
                        );

                    animation.id = 'tab-shift';
                });
            };

            const placeTabDragPreview = (pointX) => {
                if (!tabbarTabs || !tabDragPreview) {
                    return;
                }

                const dragged = new Set(draggedKeys);
                const draggedElement = tabbarTabs.querySelector(`[data-tab-key="${CSS.escape(draggedKey || draggedKeys[0] || '')}"]`);
                const pinnedGroup = !!draggedElement?.classList.contains('pinned');
                const tabs = Array.from(tabbarTabs.querySelectorAll('[data-tab-key]'))
                    .filter((item) => !dragged.has(item.dataset.tabKey) && item.classList.contains('pinned') === pinnedGroup);
                const stripRect = tabbarTabs.getBoundingClientRect();
                const contentX = pointX - stripRect.left + tabbarTabs.scrollLeft;
                const offsetBase = tabbarTabs.offsetLeft;
                let reference = null;
                let after = false;

                for (const item of tabs) {
                    const center = (item.offsetLeft - offsetBase) + item.offsetWidth / 2;

                    if (contentX < center) {
                        reference = item;
                        after = false;
                        break;
                    }

                    reference = item;
                    after = true;
                }

                const placement = (reference?.dataset.tabKey || '') + (reference ? (after ? ':after' : ':before') : ':end');

                if (placement === tabDragPreviewKey) {
                    return;
                }

                tabDragPreviewKey = placement;

                animateTabStripReorder(() => {
                    if (reference) {
                        reference.insertAdjacentElement(after ? 'afterend' : 'beforebegin', tabDragPreview);
                    } else if (pinnedGroup) {
                        tabbarTabs.insertBefore(tabDragPreview, tabbarTabs.firstChild);
                    } else {
                        tabbarTabs.appendChild(tabDragPreview);
                    }

                    // Auto-scroll the strip near the edges and keep the placeholder visible.
                    const strip = tabbarTabs.getBoundingClientRect();
                    const preview = tabDragPreview.getBoundingClientRect();
                    const margin = 12;

                    if (pointX < strip.left + 32) {
                        tabbarTabs.scrollLeft -= 12;
                    } else if (pointX > strip.right - 32) {
                        tabbarTabs.scrollLeft += 12;
                    }

                    if (preview.left < strip.left + margin) {
                        tabbarTabs.scrollLeft -= (strip.left + margin - preview.left);
                    } else if (preview.right > strip.right - margin) {
                        tabbarTabs.scrollLeft += (preview.right - strip.right + margin);
                    }

                    tabDragPreview.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                    syncTabbarOverflow();
                });
            };

            // Dragging a message happens inside the webmail iframe, whose move
            // events stop at the iframe edge. The strip itself receives drag
            // events while hovered, so place/scroll the preview from those.
            if (tabbarTabs) {
                tabbarTabs.addEventListener('contextmenu', (event) => {
                    if (event.target.closest('.tab')) {
                        return;
                    }

                    openTabMenu(event, '');
                });

                ['dragenter', 'dragover'].forEach((type) => {
                    tabbarTabs.addEventListener(type, (event) => {
                        if (!dragActive || draggedKey) {
                            return;
                        }

                        event.preventDefault();

                        if (event.dataTransfer) {
                            event.dataTransfer.dropEffect = 'copy';
                        }

                        showDragPreview();
                        requestDragPreview(event.clientX);
                    });
                });

                tabbarTabs.addEventListener('dragleave', (event) => {
                    if (!dragActive || draggedKey) {
                        return;
                    }

                    const rect = tabbarTabs.getBoundingClientRect();
                    const inside = event.clientX >= rect.left && event.clientX <= rect.right
                        && event.clientY >= rect.top && event.clientY <= rect.bottom;

                    if (!inside) {
                        clearDragPreview();
                    }
                });

                // Tab reorder drag: the placeholder follows the pointer, and the
                // dropped tabs land where it was.
                tabbarTabs.addEventListener('dragover', (event) => {
                    if (!draggedKeys.length) {
                        return;
                    }

                    event.preventDefault();

                    if (event.dataTransfer) {
                        event.dataTransfer.dropEffect = 'move';
                    }

                    placeTabDragPreview(event.clientX);
                });

                tabbarTabs.addEventListener('drop', async (event) => {
                    if (!draggedKeys.length) {
                        return;
                    }

                    event.preventDefault();
                    clearTimeout(dragHideTimer);
                    dragHideTimer = null;

                    const dragged = new Set(draggedKeys);
                    const sources = Array.from(tabbarTabs.querySelectorAll('[data-tab-key]'))
                        .filter((item) => dragged.has(item.dataset.tabKey));

                    if (sources.length === 0) {
                        clearTabDragPreview();

                        return;
                    }

                    // Where the group lands: the placeholder if it is showing,
                    // otherwise the pointer position (a drop before the preview
                    // timer ran).
                    let reference = null;
                    let after = false;

                    const draggedElement = tabbarTabs.querySelector(`[data-tab-key="${CSS.escape(draggedKey || draggedKeys[0] || '')}"]`);
                    const pinnedGroup = !!draggedElement?.classList.contains('pinned');

                    if (tabDragPreview?.parentNode === tabbarTabs) {
                        reference = tabDragPreview;
                    } else {
                        const tabs = Array.from(tabbarTabs.querySelectorAll('[data-tab-key]'))
                            .filter((item) => !dragged.has(item.dataset.tabKey) && item.classList.contains('pinned') === pinnedGroup);
                        const stripRect = tabbarTabs.getBoundingClientRect();
                        const contentX = event.clientX - stripRect.left + tabbarTabs.scrollLeft;
                        const offsetBase = tabbarTabs.offsetLeft;

                        for (const item of tabs) {
                            const center = (item.offsetLeft - offsetBase) + item.offsetWidth / 2;

                            if (contentX < center) {
                                reference = item;
                                after = false;
                                break;
                            }

                            reference = item;
                            after = true;
                        }
                    }

                    animateTabStripReorder(() => {
                        const fragment = document.createDocumentFragment();
                        sources.forEach((source) => fragment.appendChild(source));

                        if (reference) {
                            tabbarTabs.insertBefore(fragment, after ? reference.nextSibling : reference);
                        } else if (pinnedGroup) {
                            tabbarTabs.insertBefore(fragment, tabbarTabs.firstChild);
                        } else {
                            tabbarTabs.appendChild(fragment);
                        }

                        clearTabDragPreview();
                        tabDragDropped = true;

                        // Reveal the moved tabs at their new positions.
                        sources.forEach((source) => {
                            source.classList.remove('tab-dragged-hidden');
                            source.classList.remove('dragging');
                            source.classList.remove('tab-settle');
                            void source.offsetWidth;
                            source.classList.add('tab-settle');
                            source.addEventListener('animationend', () => source.classList.remove('tab-settle'), { once: true });
                        });
                    });

                    await persistOrder();
                });

                tabbar.addEventListener('dragover', (event) => {
                    if (!dragActive || draggedKey) {
                        return;
                    }

                    // Auto-scroll the strip when the pointer is near an edge.
                    const rect = tabbarTabs.getBoundingClientRect();
                    const margin = 32;

                    if (event.clientX < rect.left + margin) {
                        tabbarTabs.scrollLeft -= 12;
                    } else if (event.clientX > rect.right - margin) {
                        tabbarTabs.scrollLeft += 12;
                    }
                });
            }

            // Switch to key's frame, creating it at url when it does not exist yet.
            const switchIframe = (key, iframeUrl, token = navSeq) => new Promise((resolve) => {
                if (!webmailContainer) {
                    resolve();

                    return;
                }

                if (!isCurrentNav(token)) {
                    resolve();

                    return;
                }

                // A newer action always wins: abandon any cold load still in
                // flight (its frame keeps loading in the background) and clear
                // the loader it left behind, so the UI is never held hostage.
                if (pendingSwitch) {
                    pendingSwitch.supersede();
                    pendingSwitch = null;
                }

                const cached = panels.get(key);

                if (cached) {
                    // Already rendered once: show instantly, no reload, no wait.
                    showPanel(cached);
                    window.hidePageLoader?.();
                    resolve();

                    return;
                }

                window.showPageLoader?.();

                const frame = document.createElement('iframe');
                frame.title = 'Roundcube Webmail';
                frame.setAttribute('allow', 'clipboard-read; clipboard-write; notifications');
                frame.dataset.panelKey = key;
                // Load the frame with layout (under the page loader) instead of
                // display:none; Roundcube builds its message list during load and
                // needs a laid out document for the widget to be interactive.
                frame.style.display = 'block';
                webmailContainer.appendChild(frame);
                panels.set(key, frame);

                let done = false;
                let timer = null;
                const cleanup = () => {
                    frame.removeEventListener('load', onLoad);

                    if (timer !== null) {
                        clearTimeout(timer);
                    }
                };
                const settle = (hide) => {
                    if (done) {
                        return;
                    }

                    done = true;
                    cleanup();

                    if (pendingSwitch && pendingSwitch.token === token) {
                        pendingSwitch = null;
                    }

                    if (hide) {
                        window.hidePageLoader?.();
                    }

                    resolve();
                };
                const onLoad = () => {
                    showPanel(frame);
                    settle(true);
                };

                // Superseded by a newer action: hide the loader now, since the
                // newer action has taken over the view.
                pendingSwitch = { token, supersede: () => settle(true) };
                timer = setTimeout(() => {
                    showPanel(frame);
                    settle(true);
                }, 15000);

                frame.addEventListener('load', onLoad);
                frame.src = iframeUrl;
            });

            const rememberHistory = (path) => {
                try {
                    history.replaceState({}, '', path);
                } catch (error) {
                    // History API may be unavailable.
                }
            };

            const tabTooltip = (tab) => [tab?.title, tab?.subtitle, tab?.folder].filter((part) => part !== null && part !== undefined && String(part) !== '').join(' — ');

            const tabPinSvg = '<svg viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M16 9V7l-4-4V1H4v2L0 7v2h7v5l1 1 1-1V9h7z"/></svg>';

            const syncTabPinned = (link, tab) => {
                const pinned = !!tab?.pinned;
                link.classList.toggle('pinned', pinned);
                let badge = link.querySelector('.tab-pin-badge');

                if (pinned) {
                    if (!badge) {
                        badge = document.createElement('span');
                        badge.className = 'tab-pin-badge';
                        badge.title = tabLabels.pinned;
                        badge.setAttribute('aria-label', tabLabels.pinned);
                        badge.innerHTML = tabPinSvg;
                        link.appendChild(badge);
                    }
                } else if (badge) {
                    badge.remove();
                }
            };

            const syncTabBadges = (link, tab) => {
                link.querySelectorAll('.tab-badge').forEach((badge) => badge.remove());

                const insertBeforeTitle = (badge) => {
                    const titleNode = link.querySelector('.tab-title');

                    if (titleNode) {
                        link.insertBefore(badge, titleNode);
                    } else {
                        link.appendChild(badge);
                    }
                };

                if (tab?.flagged) {
                    const badge = document.createElement('span');
                    badge.className = 'tab-badge tab-flag-badge';
                    badge.title = tabLabels.flagged;
                    badge.setAttribute('aria-label', tabLabels.flagged);
                    badge.textContent = '⚑';
                    insertBeforeTitle(badge);
                }

                if (tab?.spam) {
                    const badge = document.createElement('span');
                    badge.className = 'tab-badge tab-spam-badge';
                    badge.title = tabLabels.spam;
                    badge.setAttribute('aria-label', tabLabels.spam);
                    badge.textContent = tabLabels.spamBadge;
                    insertBeforeTitle(badge);
                }
            };

            const createTabElement = (tab, animate = false) => {
                const link = document.createElement('a');
                link.className = 'tab';
                link.href = tab.url;
                link.dataset.tabKey = tab.key;
                link.draggable = true;
                link.title = tabTooltip(tab);

                if (tab.color) {
                    link.style.setProperty('--tab-color', tab.color);
                }

                if (tab.sender_icon) {
                    const avatar = document.createElement('img');
                    avatar.className = 'tab-sender-icon';
                    avatar.src = tab.sender_icon;
                    avatar.alt = '';
                    avatar.addEventListener('error', () => avatar.remove(), { once: true });
                    link.appendChild(avatar);
                }

                const title = document.createElement('span');
                title.className = 'tab-title';
                title.textContent = tab.title;
                link.appendChild(title);

                const close = document.createElement('button');
                close.type = 'button';
                close.className = 'tab-close';
                close.dataset.tabClose = tab.key;
                close.setAttribute('aria-label', tabLabels.close);
                close.textContent = '×';
                link.appendChild(close);
                syncTabBadges(link, tab);
                syncTabPinned(link, tab);

                if (animate) {
                    link.classList.add('tab-enter');
                    link.addEventListener('animationend', () => link.classList.remove('tab-enter'), { once: true });
                }

                return link;
            };

            // Show a tab immediately while its payload is still loading.
            const addPendingTab = (key, title, color = null, beforeKey = '') => {
                if (!tabbarTabs || !key) {
                    return null;
                }

                const existing = tabbarTabs.querySelector(`[data-tab-key="${CSS.escape(key)}"]`);

                if (existing) {
                    return existing;
                }

                const link = createTabElement({
                    key,
                    title: title || tabLabels.noSubject,
                    url: '/tabs/' + encodeURIComponent(key),
                    color,
                }, true);
                link.classList.add('tab-pending');

                // Show a small loading spinner where the sender avatar will be.
                const spinner = document.createElement('span');
                spinner.className = 'tab-pending-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                link.insertBefore(spinner, link.querySelector('.tab-title'));

                if (beforeKey) {
                    const anchor = tabbarTabs.querySelector(`[data-tab-key="${CSS.escape(beforeKey)}"]`);

                    if (anchor) {
                        anchor.insertAdjacentElement('beforebegin', link);
                    } else {
                        tabbarTabs.appendChild(link);
                    }
                } else {
                    tabbarTabs.appendChild(link);
                }

                bindTabs();
                revealTabElement(link);
                syncTabbarOverflow();

                return link;
            };

            const removePendingTab = (key) => {
                const link = tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(key)}"].tab-pending`);

                if (link) {
                    link.remove();
                    syncTabbarOverflow();
                }
            };

            const replaceTabs = (tabs, activeKey) => {
                if (!tabbarTabs) {
                    return;
                }

                const existing = new Set(Array.from(tabbarTabs.querySelectorAll('[data-tab-key]')).map((tab) => tab.dataset.tabKey));
                const fragment = document.createDocumentFragment();

                tabs.forEach((tab) => fragment.appendChild(createTabElement(tab, !existing.has(tab.key))));

                tabbarTabs.replaceChildren(fragment);
                bindTabs();
                setActiveTab(activeKey ?? tabbar?.dataset.active ?? '');
                syncMarkedTabs();
                syncTabbarOverflow();
            };

            // Merge server tab data while keeping already-loaded tab elements
            // (listeners, active state) and resolving pending tabs in place.
            const mergeTabs = (tabs, activeKey) => {
                if (!tabbarTabs) {
                    return;
                }

                const before = new Map();
                const pendingKeys = new Set();
                const pendingTitles = new Map();

                tabbarTabs.querySelectorAll('[data-tab-key]').forEach((element) => {
                    before.set(element.dataset.tabKey, element);

                    if (element.classList.contains('tab-pending')) {
                        pendingKeys.add(element.dataset.tabKey);
                        const pendingTitle = element.querySelector('.tab-title')?.textContent?.trim() || '';

                        if (pendingTitle && pendingTitle !== tabLabels.noSubject) {
                            pendingTitles.set(element.dataset.tabKey, pendingTitle);
                        }
                    }
                });

                tabbarTabs.querySelectorAll('.tab-pending').forEach((element) => element.remove());

                const wanted = new Set((tabs || []).map((tab) => tab.key));

                tabbarTabs.querySelectorAll('[data-tab-key]').forEach((element) => {
                    if (!wanted.has(element.dataset.tabKey)) {
                        element.remove();
                    }
                });

                (tabs || []).forEach((tab) => {
                    const existing = before.get(tab.key);
                    const pendingTitle = pendingTitles.get(tab.key);
                    const mergedTab = pendingTitle && (!tab.title || tab.title === tabLabels.noSubject)
                        ? { ...tab, title: pendingTitle }
                        : tab;

                    if (existing && existing.isConnected && !existing.classList.contains('tab-pending')) {
                        updateTabElement(mergedTab);
                        tabbarTabs.appendChild(existing);
                    } else {
                        tabbarTabs.appendChild(createTabElement(mergedTab, !before.has(tab.key) && !pendingKeys.has(tab.key)));
                    }
                });

                bindTabs();

                if (activeKey !== undefined && activeKey !== null) {
                    setActiveTab(activeKey);
                }

                syncMarkedTabs();
                syncTabbarOverflow();
            };

            const activateTab = async (key) => {
                const token = beginNav();
                setActiveTab(key);

                // An already-rendered tab switches instantly. The server request
                // (remembering the tab, establishing the account session) runs in
                // the background, so a pending slow request cannot block it.
                const cachedPanel = panels.get(key);

                if (cachedPanel) {
                    const parts = String(key).split(':');

                    if (parts[0] === 'message' && parts[1] && String(parts[1]) !== String(currentAccountId)) {
                        currentAccountId = String(parts[1]);
                        syncAccountToggle();
                    }

                    showPanel(cachedPanel);
                    window.hidePageLoader?.();
                    rememberHistory('/tabs/' + encodeURIComponent(key));

                    fetch('/tabs/' + encodeURIComponent(key) + '/window', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    }).catch(() => {});

                    return;
                }

                try {
                    const response = await fetch('/tabs/' + encodeURIComponent(key) + '/window', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    });

                    if (!response.ok) {
                        window.showPageLoader?.();
                        window.location.href = '/tabs/' + encodeURIComponent(key);

                        return;
                    }

                    const data = await response.json();

                    // Switch the account context first when the tab belongs to
                    // another account, the same way the account switcher does,
                    // so that account's session is established before its message.
                    if (!isCurrentNav(token)) {
                        return;
                    }

                    if (data.account_id && String(data.account_id) !== String(currentAccountId)) {
                        await fetch(accountUrls[String(data.account_id)], {
                            headers: { 'X-NativePHP-Partial': '1', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                        }).catch(() => {});

                        if (!isCurrentNav(token)) {
                            return;
                        }

                        currentAccountId = String(data.account_id);
                        syncAccountToggle();
                    }
                    rememberHistory('/tabs/' + encodeURIComponent(key));
                    await switchIframe(key, data.url, token);
                } catch (error) {
                    window.location.href = '/tabs/' + encodeURIComponent(key);
                }
            };

            const showMailboxEmail = async (accountId, mailbox, uid, token = beginNav()) => {
                const accountUrl = accountUrls[String(accountId)] || accountUrls[currentAccountId];

                if (!accountUrl) {
                    return;
                }

                currentAccountId = String(accountId);
                syncAccountToggle();
                setActiveTab('');
                rememberHistory('/');

                const targetUrl = new URL(accountUrl, window.location.href);
                targetUrl.searchParams.set('mailbox', mailbox || 'INBOX');

                if (Number(uid) > 0) {
                    targetUrl.searchParams.set('uid', String(uid));
                }

                const panelKey = 'account:' + String(accountId);
                const cachedPanel = panels.get(panelKey);
                window.showPageLoader?.();

                try {
                    const response = await fetch(targetUrl.href, {
                        headers: { 'X-NativePHP-Partial': '1', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    });
                    const data = await response.json().catch(() => null);

                    if (!isCurrentNav(token)) {
                        window.hidePageLoader?.();

                        return;
                    }

                    const iframeUrl = data?.iframe_url;

                    if (!iframeUrl) {
                        window.hidePageLoader?.();

                        if (data?.error) {
                            window.AppNotify?.(data.error, 'error');
                        }

                        if (data?.redirect) {
                            window.location.href = data.redirect;
                        }

                        return;
                    }

                    if (cachedPanel) {
                        showPanel(cachedPanel);
                        const finish = () => window.hidePageLoader?.();
                        cachedPanel.addEventListener('load', finish, { once: true });
                        setTimeout(finish, 15000);
                        cachedPanel.src = iframeUrl;
                    } else {
                        await switchIframe(panelKey, iframeUrl, token);
                    }
                } catch (error) {
                    if (isCurrentNav(token)) {
                        window.hidePageLoader?.();
                        window.location.href = targetUrl.href;
                    }
                }
            };

            const showMailbox = async (accountId, token = beginNav()) => {
                if (accountId && String(accountId) !== String(currentAccountId)) {
                    currentAccountId = String(accountId);
                    syncAccountToggle();
                }
                setActiveTab('');
                rememberHistory('/');

                const accountUrl = accountUrls[String(accountId)] || accountUrls[currentAccountId];
                const cachedPanel = panels.get('account:' + String(accountId));

                if (cachedPanel) {
                    showPanel(cachedPanel);
                    window.hidePageLoader?.();
                    fetch(accountUrl, {
                        headers: { 'X-NativePHP-Partial': '1', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    }).catch(() => {});

                    return;
                }

                try {
                    const response = await fetch(accountUrl, {
                        headers: { 'X-NativePHP-Partial': '1', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    });
                    const data = await response.json();

                    if (!isCurrentNav(token)) {
                        return;
                    }

                    if (data.iframe_url) {
                        await switchIframe('account:' + String(accountId), data.iframe_url, token);
                    }
                } catch (error) {
                    if (isCurrentNav(token)) {
                        window.location.href = accountUrl || homeUrl;
                    }
                }
            };

            // Ease-out collapse animation for tabs about to be removed.
            const animateTabClose = (keys) => new Promise((resolve) => {
                const elements = (keys || [])
                    .map((key) => tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(key)}"]`))
                    .filter(Boolean);

                if (elements.length === 0) {
                    resolve();

                    return;
                }

                elements.forEach((element) => element.classList.add('tab-closing'));
                setTimeout(resolve, 190);
            });

            const focusShellDocument = () => {
                try {
                    document.body.tabIndex = -1;
                    document.body.focus({ preventScroll: true });
                } catch (error) {
                    // Ignore focus errors.
                }
            };

            const parseMessageTabKey = (key) => {
                if (!String(key || '').startsWith('message:')) {
                    return null;
                }

                const parts = String(key).split(':');

                if (parts.length < 4) {
                    return null;
                }

                return {
                    accountId: parts[1] || '',
                    mailbox: parts.slice(2, -1).join(':') || 'INBOX',
                    uid: Number(parts[parts.length - 1]) || 0,
                };
            };

            const refreshDeletedMessages = (keys) => {
                const accounts = new Set();

                (keys || []).forEach((key) => {
                    const info = parseMessageTabKey(key);

                    if (!info) {
                        return;
                    }

                    const mailboxFrame = panels.get('account:' + info.accountId);

                    mailboxFrame?.contentWindow?.postMessage({
                        type: 'desktop-refresh-mailbox',
                        mailbox: info.mailbox,
                        uid: info.uid,
                    }, '*');

                    if (info.accountId) {
                        accounts.add(info.accountId);
                    }
                });

                accounts.forEach((accountId) => requestUnreadRecount(accountId));
                focusShellDocument();
            };

            const closeTab = async (key, deleted = false) => {
                await animateTabClose([key]);

                try {
                    const response = await fetch('/tabs/' + encodeURIComponent(key) + (deleted ? '?deleted=1' : ''), {
                        method: 'DELETE',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: '{}',
                    });

                    if (!response.ok) {
                        return;
                    }

                    const data = await response.json();
                    closedTabs = data.closed || closedTabs;
                    const wasActive = tabbar?.dataset.active === key;
                    const accountId = data.account_id ? String(data.account_id) : currentAccountId;

                    removePanel(key);
                    replaceTabs(data.tabs, wasActive ? '' : (tabbar?.dataset.active || ''));

                    if (wasActive) {
                        // Return to the mailbox of the account whose tab was closed,
                        // even when other tabs remain.
                        await showMailbox(accountId);
                    }

                    if (deleted) {
                        refreshDeletedMessages([key]);
                    }
                } catch (error) {
                    // Ignore transient failures.
                }
            };

            const closeOtherTabs = async (key) => {
                const closingKeys = Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || [])
                    .map((tab) => tab.dataset.tabKey)
                    .filter((item) => item !== key);
                await animateTabClose(closingKeys);

                const response = await fetch('/tabs/' + encodeURIComponent(key) + '/close-others', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                });

                if (!response.ok) {
                    return;
                }

                const data = await response.json();
                closedTabs = data.closed || [];
                const keep = new Set(Array.from(data.tabs || []).map((tab) => tab.key));

                Array.from(panels.keys()).forEach((panelKey) => {
                    if (!panelKey.startsWith('account:') && !keep.has(panelKey)) {
                        removePanel(panelKey);
                    }
                });

                replaceTabs(data.tabs, key);
                await activateTab(key);
            };

            const restoreTab = async (key) => {
                const capacity = await prepareTabCapacity(1, [key]);

                if (!capacity.ok) {
                    return;
                }

                const response = await fetch('/tabs/restore/' + encodeURIComponent(key), {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ auto_close: capacity.autoClose }),
                });

                if (!response.ok) {
                    const data = await response.json().catch(() => ({}));

                    if (data?.error) {
                        window.alert(data.error);
                    }

                    return;
                }

                const data = await response.json();
                applyClosedKeys(data);
                closedTabs = data.closed || [];
                replaceTabs(data.tabs, data.tab.key);
                await activateTab(data.tab.key);
            };

            const openTabWindow = async (key) => {
                try {
                    const response = await fetch('/tabs/' + encodeURIComponent(key) + '/window', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    });

                    if (!response.ok) {
                        return false;
                    }

                    const data = await response.json();
                    window.open(data.url, '_blank', 'noopener');

                    return true;
                } catch (error) {
                    return false;
                }
            };

            const openMessageWindow = async (accountId, uid, mailbox) => {
                try {
                    const response = await fetch(`${accountsUrl}/${encodeURIComponent(accountId)}/message-window`, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ uid, mailbox }),
                    });

                    if (!response.ok) {
                        return;
                    }

                    const data = await response.json();

                    if (data.url) {
                        window.open(data.url, '_blank', 'noopener');
                    }
                } catch (error) {
                    // The message can still be opened from the list.
                }
            };

            const togglePinned = async (keys, pinned) => {
                const targets = Array.isArray(keys) ? keys.filter(Boolean) : [keys].filter(Boolean);

                if (targets.length === 0) {
                    return;
                }

                try {
                    const response = await fetch('/tabs/pin', {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ keys: targets, pinned }),
                    });

                    if (!response.ok) {
                        return;
                    }

                    const data = await response.json();
                    replaceTabs(data.tabs || [], tabbar?.dataset.active || '');
                } catch (error) {
                    // Ignore transient failures.
                }
            };

            const closeTabMenu = () => {
                tabMenu?.remove();
                tabMenu = null;
                tabMenuBackdrop?.remove();
                tabMenuBackdrop = null;
            };

            const openTabMenu = (event, key = '') => {
                event.preventDefault();
                closeTabMenu();

                const menu = document.createElement('div');
                menu.className = 'tab-menu';
                menu.style.left = `${event.clientX}px`;
                menu.style.top = `${event.clientY}px`;

                const addAction = (label, handler) => {
                    const item = document.createElement('button');
                    item.type = 'button';
                    item.textContent = label;
                    item.addEventListener('click', () => {
                        closeTabMenu();
                        handler();
                    });
                    menu.appendChild(item);
                };

                const selectedKeys = markedTabKeys();
                const multipleSelected = selectedKeys.length > 1;

                // When the clicked tab is part of the selection, the Close item below
                // acts on the whole selection and uses its plural label; otherwise
                // offer an explicit action for the marked tabs.
                if (multipleSelected && !(key && markedTabs.has(key))) {
                    const selectedAllPinned = selectedKeys.length > 0 && selectedKeys.every((target) => {
                        return tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(target)}"]`)?.classList.contains('pinned');
                    });
                    addAction(
                        selectedAllPinned
                            ? `${tabLabels.unpinMany} (${selectedKeys.length})`
                            : `${tabLabels.pinMany} (${selectedKeys.length})`,
                        () => togglePinned(selectedKeys, !selectedAllPinned),
                    );
                    addAction(`${tabLabels.closeSelected} (${selectedKeys.length})`, () => closeTabs(selectedKeys));
                }

                if (key) {
                    const targets = targetsFor(key);
                    const multiple = targets.length > 1;
                    const messageInfo = parseMessageTabKey(key);

                    if (messageInfo) {
                        addAction(tabLabels.goToEmail, () => showMailboxEmail(messageInfo.accountId, messageInfo.mailbox, messageInfo.uid));
                    }

                    const pinTargets = targetsFor(key);
                    const allPinned = pinTargets.length > 0 && pinTargets.every((target) => {
                        return tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(target)}"]`)?.classList.contains('pinned');
                    });
                    const pinLabel = pinTargets.length > 1
                        ? (allPinned ? `${tabLabels.unpinMany} (${pinTargets.length})` : `${tabLabels.pinMany} (${pinTargets.length})`)
                        : (allPinned ? tabLabels.unpin : tabLabels.pin);
                    addAction(pinLabel, () => togglePinned(pinTargets, !allPinned));

                    addAction(multiple ? tabLabels.closeMany : tabLabels.close, () => (multiple ? closeTabs(targets) : closeTab(key)));
                    addAction(tabLabels.openWindow, () => targets.forEach((target) => openTabWindow(target)));
                    addAction(tabLabels.closeOthers, () => (multiple ? closeUnmarkedTabs(targets) : closeOtherTabs(key)));
                    addAction(tabLabels.closeAll, () => closeAllTabs());
                    addAction(multiple ? tabLabels.deleteTrashMany : tabLabels.deleteTrash, () => (multiple ? deleteTabs(targets, false) : deleteTabMessage(key, false)));
                    addAction(multiple ? tabLabels.deletePermanentMany : tabLabels.deletePermanent, () => (multiple ? deleteTabs(targets, true) : deleteTabMessage(key, true)));
                }

                // The tab strip's own context menu can close every open tab.
                if (!key && (tabbarTabs?.querySelectorAll('[data-tab-key]').length || 0) > 0) {
                    addAction(tabLabels.closeAll, () => closeAllTabs());
                }

                // Recently closed tabs are available from the tab menu and from
                // the context menu of an empty tab strip.
                if (closedTabs.length > 0 || !key) {
                    const heading = document.createElement('div');
                    heading.className = 'tab-menu-heading';
                    heading.textContent = tabLabels.recent;
                    menu.appendChild(heading);

                    if (closedTabs.length > 0) {
                        closedTabs.forEach((tab) => addAction(tab.title || tabLabels.noSubject, () => restoreTab(tab.key)));
                    } else {
                        const empty = document.createElement('button');
                        empty.type = 'button';
                        empty.disabled = true;
                        empty.textContent = tabLabels.noRecent;
                        menu.appendChild(empty);
                    }
                }

                // A backdrop over the whole window catches clicks anywhere,
                // including inside the webmail iframe, so the menu always closes.
                const backdrop = document.createElement('div');
                backdrop.className = 'tab-menu-backdrop';
                ['pointerdown', 'mousedown', 'click', 'contextmenu'].forEach((type) => {
                    backdrop.addEventListener(type, (tap) => {
                        tap.preventDefault();
                        tap.stopPropagation();
                        closeTabMenu();
                    });
                });

                document.body.appendChild(backdrop);
                document.body.appendChild(menu);
                tabMenu = menu;
                tabMenuBackdrop = backdrop;

                const rect = menu.getBoundingClientRect();
                menu.style.left = `${Math.min(event.clientX, window.innerWidth - rect.width - 8)}px`;
                menu.style.top = `${Math.min(event.clientY, window.innerHeight - rect.height - 8)}px`;
            };

            // Ask inside the active Roundcube frame so the confirmation uses
            // Roundcube's own dialog styling.
            const confirmShellAction = (message) => new Promise((resolve) => {
                const frame = activeFrame() || Array.from(panels.values())[0];

                if (!frame?.contentWindow) {
                    resolve(window.confirm(message));

                    return;
                }

                const id = 'confirm-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 8);

                const onResult = (event) => {
                    if (event.data?.type !== 'desktop-confirm-result' || event.data.id !== id) {
                        return;
                    }

                    window.removeEventListener('message', onResult);
                    clearTimeout(timer);
                    resolve(Boolean(event.data.ok));
                };

                const timer = setTimeout(() => {
                    window.removeEventListener('message', onResult);
                    resolve(false);
                }, 60000);

                window.addEventListener('message', onResult);

                try {
                    frame.contentWindow.postMessage({
                        type: 'desktop-confirm',
                        id,
                        message,
                    }, '*');
                } catch (error) {
                    window.removeEventListener('message', onResult);
                    clearTimeout(timer);
                    resolve(false);
                }
            });

            const confirmPermanentDeletion = () => confirmShellAction(tabLabels.deletePermanentConfirm);

            const prepareTabCapacity = async (neededNew, excludeKeys = []) => {
                if (neededNew <= 0) {
                    return { ok: true, autoClose: false };
                }

                const elements = Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || []);
                const overflow = Math.max(0, elements.length + neededNew - Number(tabLabels.maxTabs || 20));

                if (overflow <= 0) {
                    return { ok: true, autoClose: false };
                }

                const excluded = new Set(excludeKeys);
                const unpinned = elements.filter((element) => !element.classList.contains('pinned') && !excluded.has(element.dataset.tabKey));
                const closeCount = Math.min(overflow, unpinned.length);

                if (closeCount <= 0) {
                    window.alert(tabLabels.allPinned);

                    return { ok: false, autoClose: false };
                }

                const confirmed = await confirmShellAction(tabLabels.autoCloseConfirm.replace(':count', String(closeCount)));

                return { ok: confirmed, autoClose: confirmed };
            };

            const applyClosedKeys = (data) => {
                (data?.closed_keys || []).forEach((closedKey) => {
                    removePanel(closedKey);
                    markedTabs.delete(closedKey);
                });

                if (Array.isArray(data?.closed)) {
                    closedTabs = data.closed;
                }
            };

            const deleteTabMessage = async (key, permanent) => {
                if (permanent && !(await confirmPermanentDeletion())) {
                    return;
                }

                const wasActive = tabbar?.dataset.active === key;
                const closing = animateTabClose([key]);

                try {
                    const response = await fetch('/tabs/' + encodeURIComponent(key) + '/delete', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ permanent: Boolean(permanent) }),
                    });

                    await closing;

                    if (!response.ok) {
                        // Failed delete: the tab stays open.
                        Array.from(tabbarTabs?.querySelectorAll('.tab-closing') || []).forEach((item) => item.classList.remove('tab-closing'));

                        return;
                    }

                    // The delete response already carries the final tab list, so
                    // reconcile from it directly instead of a second DELETE round-trip.
                    const data = await response.json();
                    removePanel(key);
                    markedTabs.delete(key);
                    closedTabs = data.closed || closedTabs;
                    replaceTabs(data.tabs || [], wasActive ? '' : (tabbar?.dataset.active || ''));

                    if (wasActive) {
                        await showMailbox(String(data.account_id || currentAccountId));
                    }

                    refreshDeletedMessages([key]);
                } catch (error) {
                    // The tab stays open on failure.
                    Array.from(tabbarTabs?.querySelectorAll('.tab-closing') || []).forEach((item) => item.classList.remove('tab-closing'));
                }
            };

            // Close several tabs one by one, applying the final server tab list.
            const closeTabs = async (keys) => {
                const activeBefore = tabbar?.dataset.active || '';
                await animateTabClose(keys);
                let lastTabs = null;
                let lastAccount = String(currentAccountId);
                let activeClosed = false;

                for (const key of keys) {
                    try {
                        const response = await fetch('/tabs/' + encodeURIComponent(key), {
                            method: 'DELETE',
                            headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                            body: '{}',
                        });

                        if (!response.ok) {
                            continue;
                        }

                        const data = await response.json();
                        closedTabs = data.closed || closedTabs;
                        removePanel(key);
                        markedTabs.delete(key);

                        if (data.tabs) {
                            lastTabs = data.tabs;
                        }

                        if (data.account_id) {
                            lastAccount = String(data.account_id);
                        }

                        if (key === activeBefore) {
                            activeClosed = true;
                        }
                    } catch (error) {
                        // Skip a failed tab.
                    }
                }

                if (lastTabs) {
                    replaceTabs(lastTabs, activeClosed ? '' : (tabbar?.dataset.active || ''));
                }

                syncMarkedTabs();

                if (activeClosed) {
                    await showMailbox(lastAccount);
                }
            };

            // Delete the messages of several tabs (Trash or permanently).
            const deleteTabs = async (keys, permanent) => {
                if (permanent && !(await confirmPermanentDeletion())) {
                    return;
                }

                const activeBefore = tabbar?.dataset.active || '';
                await animateTabClose(keys);
                let lastTabs = null;
                let lastAccount = String(currentAccountId);
                let activeClosed = false;
                const deletedKeys = [];

                for (const key of keys) {
                    try {
                        const response = await fetch('/tabs/' + encodeURIComponent(key) + '/delete', {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                            body: JSON.stringify({ permanent: Boolean(permanent) }),
                        });

                        if (!response.ok) {
                            continue;
                        }

                        const data = await response.json();
                        removePanel(key);
                        markedTabs.delete(key);
                        deletedKeys.push(key);

                        if (data.tabs) {
                            lastTabs = data.tabs;
                        }

                        if (data.account_id) {
                            lastAccount = String(data.account_id);
                        }

                        if (key === activeBefore) {
                            activeClosed = true;
                        }
                    } catch (error) {
                        // Skip a failed tab.
                    }
                }

                if (lastTabs) {
                    replaceTabs(lastTabs, activeClosed ? '' : (tabbar?.dataset.active || ''));
                }

                syncMarkedTabs();

                if (activeClosed) {
                    await showMailbox(lastAccount);
                }

                refreshDeletedMessages(deletedKeys);
            };

            const closeAllTabs = async () => {
                const keys = Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || [])
                    .map((tab) => tab.dataset.tabKey);

                if (keys.length) {
                    await closeTabs(keys);
                }
            };

            const closeUnmarkedTabs = async (keepKeys) => {
                const keep = new Set(keepKeys);
                const keys = Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || [])
                    .map((tab) => tab.dataset.tabKey)
                    .filter((key) => !keep.has(key));

                if (keys.length) {
                    await closeTabs(keys);
                }
            };

            const persistOrder = async () => {
                const keys = Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || []).map((item) => item.dataset.tabKey);

                await fetch('/tabs/reorder', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ keys }),
                }).catch(() => {});
            };

            // Follow the message shown in the iframe (prev/next navigation): update
            // the tab's title, sender and icon without reloading the frame.
            const tabRefreshTokens = new Map();
            // Update one rendered tab (title, color, icon) without touching the
            // others, so prev/next refreshes only the tab being viewed.
            const updateTabElement = (tab) => {
                const key = tab?.key;

                if (!key || !tabbarTabs) {
                    return;
                }

                const link = tabbarTabs.querySelector(`[data-tab-key="${CSS.escape(key)}"]`);

                if (!link) {
                    return;
                }

                const title = link.querySelector('.tab-title');
                const currentTitle = title ? title.textContent.trim() : '';
                const incomingTitle = tab.title || tabLabels.noSubject;
                const displayTitle = incomingTitle === tabLabels.noSubject && currentTitle && currentTitle !== tabLabels.noSubject
                    ? currentTitle
                    : incomingTitle;

                if (title) {
                    title.textContent = displayTitle;
                }

                link.title = tabTooltip({ ...tab, title: displayTitle });

                if (tab.color) {
                    link.style.setProperty('--tab-color', tab.color);
                } else {
                    link.style.removeProperty('--tab-color');
                }

                // A pending tab shows the spinner in place of the avatar; do not
                // add or move an avatar onto it while loading.
                if (link.classList.contains('tab-pending')) {
                    return;
                }

                const icon = link.querySelector('.tab-sender-icon');

                if (tab.sender_icon && icon) {
                    if (icon.getAttribute('src') !== tab.sender_icon) {
                        icon.src = tab.sender_icon;
                    }
                } else if (tab.sender_icon && !icon) {
                    const image = document.createElement('img');
                    image.className = 'tab-sender-icon';
                    image.src = tab.sender_icon;
                    image.alt = '';
                    image.addEventListener('error', () => image.remove(), { once: true });
                    const title = link.querySelector('.tab-title');

                    if (title) {
                        link.insertBefore(image, title);
                    } else {
                        link.prepend(image);
                    }
                } else if (!tab.sender_icon && icon) {
                    icon.remove();
                }

                syncTabBadges(link, tab);
                syncTabPinned(link, tab);
            };

            const refreshTabData = async (key, data) => {
                if (!key) {
                    return;
                }

                const my = (tabRefreshTokens.get(key) || 0) + 1;
                tabRefreshTokens.set(key, my);

                try {
                    const response = await fetch('/tabs/' + encodeURIComponent(key) + '/update', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            uid: data.uid,
                            mailbox: data.mailbox || 'INBOX',
                            subject: data.subject,
                            sender: data.sender,
                            sender_email: data.senderEmail,
                            flagged: !!data.flagged,
                            spam: !!data.spam,
                        }),
                    });

                    if (!response.ok || tabRefreshTokens.get(key) !== my) {
                        return;
                    }

                    const result = await response.json();

                    if (result.tab) {
                        updateTabElement(result.tab);
                        refreshTabIcons(result.tab.key || key);
                    }
                } catch (error) {
                    // The tab keeps its previous label.
                }
            };

            const tabPreviewEl = document.getElementById('tab-preview');
            const tabPreviewFrame = document.getElementById('tab-preview-frame');
            let tabPreviewTimer = null;
            let tabPreviewScrollTimer = null;
            let tabPreviewHoverKey = null;
            let tabPreviewPointerX = null;
            let tabPreviewPointerY = null;

            const updateTabPreviewPointer = (event) => {
                if (Number.isFinite(event?.clientX) && Number.isFinite(event?.clientY)) {
                    tabPreviewPointerX = event.clientX;
                    tabPreviewPointerY = event.clientY;
                }
            };

            ['pointermove', 'pointerdown', 'wheel'].forEach((type) => {
                tabbar?.addEventListener(type, updateTabPreviewPointer, { passive: true });
            });

            const isTabHovered = (tab) => {
                if (!tab) {
                    return false;
                }

                if (tab.matches(':hover')) {
                    return true;
                }

                if (tabPreviewPointerX === null || tabPreviewPointerY === null) {
                    return false;
                }

                const under = document.elementFromPoint(tabPreviewPointerX, tabPreviewPointerY);

                return under?.closest?.('.tab') === tab;
            };

            const isDragInProgress = () => dragActive
                || draggedKey !== null
                || draggedKeys.length > 0
                || !!tabbarTabs?.querySelector('.tab.dragging');

            const hideTabPreview = () => {
                if (tabPreviewTimer !== null) {
                    clearTimeout(tabPreviewTimer);
                    tabPreviewTimer = null;
                }

                if (tabPreviewScrollTimer !== null) {
                    clearTimeout(tabPreviewScrollTimer);
                    tabPreviewScrollTimer = null;
                }

                tabPreviewHoverKey = null;

                if (tabPreviewEl) {
                    tabPreviewEl.hidden = true;
                }
            };

            const revealTabPreview = (key) => {
                if (!tabPreviewEl || tabPreviewHoverKey !== key || isDragInProgress()) {
                    return;
                }

                const tab = tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(key)}"]`);

                if (isTabHovered(tab)) {
                    window.requestAnimationFrame(() => {
                        window.requestAnimationFrame(() => {
                            window.setTimeout(() => {
                                if (tabPreviewHoverKey === key && isTabHovered(tab) && !isDragInProgress()) {
                                    tabPreviewEl.hidden = false;
                                }
                            }, 120);
                        });
                    });
                } else {
                    hideTabPreview();
                }
            };

            tabPreviewFrame?.addEventListener('load', () => {
                tabPreviewFrame.dataset.loaded = '1';

                if (tabPreviewHoverKey) {
                    revealTabPreview(tabPreviewHoverKey);
                }
            });

            const showTabPreview = async (tab) => {
                if (isDragInProgress()) {
                    hideTabPreview();

                    return;
                }

                if (!tabPreviewsEnabled || !tabPreviewEl || !tabPreviewFrame || tab.classList.contains('tab-pending')
                    || tab.classList.contains('active') || tab.dataset.tabKey === (tabbar?.dataset.active || '')
                ) {
                    return;
                }

                const key = tab.dataset.tabKey;

                if (!key) {
                    return;
                }

                try {
                    const theme = document.documentElement.dataset.theme || '';
                    const response = await fetch('/tabs/' + encodeURIComponent(key) + '/preview?theme=' + encodeURIComponent(theme), {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });

                    if (!response.ok) {
                        hideTabPreview();

                        return;
                    }

                    const data = await response.json();
                    const url = data?.url;

                    if (!url) {
                        hideTabPreview();

                        return;
                    }

                    if (!isTabHovered(tab)) {
                        return;
                    }

                    const width = Math.min(320, window.innerWidth - 16);
                    const height = Math.round(width * 0.625);
                    const rect = tab.getBoundingClientRect();
                    const left = Math.max(8, Math.min(rect.left + rect.width / 2 - width / 2, window.innerWidth - width - 8));
                    let top = rect.bottom + 8;

                    if (top + height > window.innerHeight - 8) {
                        top = Math.max(8, rect.top - height - 8);
                    }

                    tabPreviewEl.style.width = width + 'px';
                    tabPreviewEl.style.height = height + 'px';
                    tabPreviewEl.style.left = left + 'px';
                    tabPreviewEl.style.top = top + 'px';
                    tabPreviewFrame.style.transform = 'scale(' + (width / 1280) + ')';
                    tabPreviewHoverKey = key;
                    tabPreviewEl.hidden = true;

                    if (tabPreviewFrame.dataset.src !== url) {
                        tabPreviewFrame.dataset.loaded = '0';
                        tabPreviewFrame.dataset.src = url;
                        tabPreviewFrame.src = url;
                    } else if (tabPreviewFrame.dataset.loaded === '1') {
                        revealTabPreview(key);
                    }
                } catch (error) {
                    hideTabPreview();
                }
            };

            const scheduleTabPreview = (tab) => {
                if (isDragInProgress()) {
                    hideTabPreview();

                    return;
                }

                if (!tabPreviewsEnabled || !tab) {
                    return;
                }

                if (tabPreviewTimer !== null) {
                    clearTimeout(tabPreviewTimer);
                }

                tabPreviewTimer = window.setTimeout(() => {
                    tabPreviewTimer = null;
                    showTabPreview(tab);
                }, 300);
            };

            const bindTabs = () => {
                tabbarTabs?.querySelectorAll('.tab').forEach((tab) => {
                    if (tab.dataset.previewBound !== '1') {
                        tab.dataset.previewBound = '1';
                        tab.addEventListener('mouseenter', (event) => {
                            updateTabPreviewPointer(event);
                            scheduleTabPreview(tab);
                        });
                        tab.addEventListener('mouseleave', hideTabPreview);
                    }
                    if (tab.dataset.bound === '1') {
                        return;
                    }

                    tab.dataset.bound = '1';

                    tab.addEventListener('click', (event) => {
                        if (event.target.closest('.tab-close')) {
                            return;
                        }

                        // Modifier clicks mark tabs instead of opening a new window.
                        if (event.metaKey || event.ctrlKey) {
                            event.preventDefault();
                            toggleMarkedTab(tab.dataset.tabKey);

                            return;
                        }

                        if (event.shiftKey) {
                            event.preventDefault();
                            markRangeTo(tab.dataset.tabKey);

                            return;
                        }

                        if (event.altKey) {
                            event.preventDefault();

                            return;
                        }

                        event.preventDefault();

                        if (tab.classList.contains('tab-pending')) {
                            return;
                        }

                        clearMarkedTabs();
                        markAnchorKey = tab.dataset.tabKey;

                        // A mouse-activated tab should not keep focus: pressing a
                        // modifier key afterwards would draw a focus ring on it.
                        tab.blur();

                        if (!tab.classList.contains('active')) {
                            activateTab(tab.dataset.tabKey);
                        }
                    });

                    tab.addEventListener('contextmenu', (event) => openTabMenu(event, tab.dataset.tabKey));

                    // Double-click opens the message in a separate window.
                    tab.addEventListener('dblclick', (event) => {
                        if (event.target.closest('.tab-close')) {
                            return;
                        }

                        event.preventDefault();

                        const keys = targetsFor(tab.dataset.tabKey);
                        keys.forEach((target) => openTabWindow(target));
                    });

                    tab.addEventListener('auxclick', (event) => {
                        if (event.button === 1) {
                            event.preventDefault();
                            closeTab(tab.dataset.tabKey);
                        }
                    });

                    tab.addEventListener('dragstart', (event) => {
                        hideTabPreview();
                        const key = tab.dataset.tabKey;
                        draggedKey = key;

                        // Dragging a marked tab moves the whole marked selection;
                        // dragging an unmarked tab moves only that tab.
                        draggedKeys = markedTabs.has(key) && markedTabs.size > 1
                            ? markedTabKeys()
                            : [key];

                        if (!draggedKeys.includes(key)) {
                            draggedKeys = [key];
                        }

                        draggedKeys.forEach((dragged) => {
                            tabbarTabs.querySelector(`[data-tab-key="${CSS.escape(dragged)}"]`)?.classList.add('dragging');
                        });

                        event.dataTransfer.effectAllowed = 'move';
                        event.dataTransfer.setData('text/plain', draggedKeys.join('\n'));

                        // Hide the dragged tabs from their old slots once the drag is
                        // underway (hiding them during dragstart cancels the native
                        // drag in Chromium). They reappear at the drop target, or in
                        // place when the drag ends without a successful drop.
                        tabDragDropped = false;
                        clearTimeout(dragHideTimer);
                        dragHideTimer = null;
                        dragHideTimer = setTimeout(() => {
                            dragHideTimer = null;

                            if (!tabbarTabs || draggedKeys.length === 0) {
                                return;
                            }

                            const dragging = Array.from(tabbarTabs.querySelectorAll('.dragging'));

                            animateTabStripReorder(() => {
                                dragging.forEach((item) => item.classList.add('tab-dragged-hidden'));

                                if (dragging.length > 0) {
                                    showTabDragPreview();
                                    dragging[0].insertAdjacentElement('beforebegin', tabDragPreview);
                                    tabDragPreviewKey = `${dragging[0].dataset.tabKey || ''}:before`;
                                }
                            });
                        }, 0);
                    });

                    tab.addEventListener('dragend', (event) => {
                        tab.blur();
                        clearTimeout(dragHideTimer);
                        dragHideTimer = null;
                        tabbarTabs.querySelectorAll('.dragging').forEach((item) => item.classList.remove('dragging'));
                        tabbarTabs.querySelectorAll('.drop-before, .drop-after').forEach((item) => item.classList.remove('drop-before', 'drop-after'));

                        // A cancelled drag: expand the hidden tabs back into their old
                        // slots. A successful drop already revealed them in place.
                        if (!tabDragDropped) {
                            tabbarTabs.querySelectorAll('.tab-dragged-hidden').forEach((item) => {
                                item.classList.remove('tab-dragged-hidden');
                                item.classList.remove('tab-drag-restore');
                                void item.offsetWidth;
                                item.classList.add('tab-drag-restore');
                                item.addEventListener('animationend', () => item.classList.remove('tab-drag-restore'), { once: true });
                            });
                        }

                        clearTabDragPreview();
                        hideTabPreview();
                        tabDragDropped = false;

                        const keys = draggedKeys.slice();
                        draggedKey = null;
                        draggedKeys = [];

                        // A drag that ends outside the window opens the message in a
                        // new window and closes the tab. Coordinates at 0 mean a
                        // cancelled drag, so only strict outside bounds count.
                        const outside = event.clientX < 0 || event.clientY < 0
                            || event.clientX > window.innerWidth || event.clientY > window.innerHeight;

                        if (keys.length && outside) {
                            Promise.all(keys.map((key) => openTabWindow(key))).then((results) => {
                                const opened = keys.filter((key, index) => results[index]);

                                if (opened.length) {
                                    closeTabs(opened);
                                }
                            });
                        }
                    });

                });

                tabbarTabs?.querySelectorAll('[data-tab-close]').forEach((button) => {
                    if (button.dataset.bound === '1') {
                        return;
                    }

                    button.dataset.bound = '1';

                    button.addEventListener('click', (event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        closeTab(button.dataset.tabClose);
                    });
                });
            };

            const openMessageTab = async (uid, mailbox, subject, sender, senderEmail, flagged = false, spam = false) => {
                const key = `message:${String(currentAccountId)}:${mailbox}:${uid}`;
                const existingTab = tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(key)}"]`);
                const capacity = await prepareTabCapacity(existingTab ? 0 : 1, [key]);

                if (!capacity.ok) {
                    return;
                }

                const token = beginNav();

                // Show the tab at once; its payload loads asynchronously.
                addPendingTab(key, subject || tabLabels.noSubject);
                setActiveTab(key);

                try {
                    const response = await fetch(storeUrl, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ uid, mailbox, subject, sender, sender_email: senderEmail, flagged, spam, auto_close: capacity.autoClose }),
                    });

                    if (!response.ok) {
                        removePendingTab(key);
                        const data = await response.json().catch(() => ({}));

                        if (data.error) {
                            window.alert(data.error);
                        }

                        return;
                    }

                    const data = await response.json();
                    applyClosedKeys(data);
                    const current = isCurrentNav(token);
                    const activeNow = tabbar?.dataset.active || '';

                    if (current) {
                        // Keep the pending spinner until the frame has loaded (and at
                        // least briefly), so the loading state is visible.
                        const minimum = new Promise((resolve) => setTimeout(resolve, 350));
                        rememberHistory('/tabs/' + encodeURIComponent(data.tab.key));
                        await Promise.all([
                            switchIframe(data.tab.key, data.iframe_url, token),
                            minimum,
                        ]);

                        const stillCurrent = isCurrentNav(token);
                        mergeTabs(data.tabs, stillCurrent ? data.tab.key : (tabbar?.dataset.active || ''));
                    } else {
                        // Switched elsewhere meanwhile: finish in the background.
                        mergeTabs(data.tabs, activeNow);
                    }
                } catch (error) {
                    removePendingTab(key);
                    // The message can still be opened from the list.
                }
            };

            const openMessageTabs = async (messages, mailbox, anchorKey = '', accountId = String(currentAccountId)) => {
                const existingBefore = new Set(
                    Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || []).map((tab) => tab.dataset.tabKey),
                );
                const messageKeys = messages.map((message) => `message:${String(accountId)}:${mailbox}:${message.uid}`);
                const newKeys = Array.from(new Set(messageKeys.filter((key) => !existingBefore.has(key))));
                const capacity = await prepareTabCapacity(newKeys.length, messageKeys);

                if (!capacity.ok) {
                    return;
                }

                const token = beginNav();
                const pendingKeys = [];

                messages.forEach((message) => {
                    const key = `message:${String(accountId)}:${mailbox}:${message.uid}`;

                    pendingKeys.push(key);
                    addPendingTab(key, message.subject || tabLabels.noSubject, null, anchorKey);
                });

                try {
                    const response = await fetch(batchStoreUrl, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ mailbox, messages, auto_close: capacity.autoClose }),
                    });

                    const data = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        pendingKeys.forEach(removePendingTab);

                        if (data.error) {
                            window.alert(data.error);
                        }

                        return;
                    }

                    applyClosedKeys(data);
                    const current = isCurrentNav(token);
                    const activeNow = tabbar?.dataset.active || '';
                    const created = (data.tabs || [])
                        .map((tab) => tab.key)
                        .filter((key) => !existingBefore.has(key));

                    if (current) {
                        // Keep the pending spinners until the active frame loads.
                        const minimum = new Promise((resolve) => setTimeout(resolve, 350));
                        rememberHistory('/tabs/' + encodeURIComponent(data.tab.key));
                        await Promise.all([
                            switchIframe(data.tab.key, data.iframe_url, token),
                            minimum,
                        ]);
                    }

                    const stillCurrent = isCurrentNav(token);
                    mergeTabs(data.tabs, current && stillCurrent ? data.tab.key : (tabbar?.dataset.active || activeNow));

                    // Drop position: move the created tabs next to the preview.
                    if (anchorKey && created.length) {
                        const anchor = tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(anchorKey)}"]`);

                        created.forEach((key) => {
                            const element = tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(key)}"]`);

                            if (!element) {
                                return;
                            }

                            if (anchor) {
                                anchor.insertAdjacentElement('beforebegin', element);
                            } else {
                                tabbarTabs.appendChild(element);
                            }
                        });

                        await persistOrder();
                    }

                    if (data.skipped > 0) {
                        window.alert(tabLabels.tooMany);
                    }
                } catch (error) {
                    // The messages can still be opened from the list.
                }
            };

            const openMessageWindows = async (accountId, messages, mailbox) => {
                for (const message of messages) {
                    await openMessageWindow(accountId, message.uid, mailbox);
                }
            };

            const handleMessageDragDrop = (data, source, anchorKey = '') => {
                const x = Number(data.x);
                const y = Number(data.y);

                if (!Number.isFinite(x) || !Number.isFinite(y)) {
                    return;
                }

                const messages = (Array.isArray(data.messages)
                    ? data.messages
                    : [{ uid: data.uid, subject: data.subject, sender: data.sender, senderEmail: data.senderEmail }])
                    .map((message) => ({
                        uid: Number(message.uid),
                        subject: message.subject,
                        sender: message.sender,
                        senderEmail: message.senderEmail,
                    }))
                    .filter((message) => Number.isInteger(message.uid) && message.uid > 0);

                if (!messages.length) {
                    return;
                }

                const sender = Array.from(panels.entries()).find(([, frame]) => frame.contentWindow === source);

                if (!sender) {
                    return;
                }

                const [key, frame] = sender;
                const accountId = key.startsWith('account:') ? key.slice('account:'.length) : String(currentAccountId);
                const rect = frame.getBoundingClientRect();
                const pointX = rect.left + x;
                const pointY = rect.top + y;
                const tabsRect = tabbar?.getBoundingClientRect();

                // Released on the tab bar: open a tab for every selected message.
                if (tabsRect && pointX >= tabsRect.left && pointX <= tabsRect.right && pointY >= tabsRect.top && pointY <= tabsRect.bottom) {
                    openMessageTabs(messages, data.mailbox || 'INBOX', anchorKey, accountId);

                    return;
                }

                // Released outside the app window: open every selected message.
                if (pointX < 0 || pointY < 0 || pointX > window.innerWidth || pointY > window.innerHeight) {
                    openMessageWindows(accountId, messages, data.mailbox || 'INBOX');
                }
            };

            bindTabs();

            // The loading overlay covers only the content under the toolbar, so the
            // toolbar and its account switcher stay usable while a page loads.
            const syncLoaderOffset = () => {
                const toolbar = document.querySelector('header.toolbar');

                if (toolbar) {
                    document.documentElement.style.setProperty('--loader-top', `${Math.ceil(toolbar.getBoundingClientRect().bottom)}px`);
                }
            };

            syncLoaderOffset();
            window.addEventListener('resize', syncLoaderOffset);

            // Fade an edge only when tabs are hidden beyond it, based on scroll position.
            const syncTabbarOverflow = () => {
                if (!tabbarTabs) {
                    return;
                }

                const maxScroll = Math.max(0, tabbarTabs.scrollWidth - tabbarTabs.clientWidth);
                const overflow = maxScroll > 1;

                tabbarTabs.dataset.overflow = overflow ? 'true' : 'false';
                tabbarTabs.dataset.fadeLeft = overflow && tabbarTabs.scrollLeft > 1 ? 'true' : 'false';
                tabbarTabs.dataset.fadeRight = overflow && tabbarTabs.scrollLeft < maxScroll - 1 ? 'true' : 'false';
                tabbar?.setAttribute('data-overflow', overflow ? 'true' : 'false');

                if (tabbarScrollTrack && tabbarScrollThumb) {
                    const trackWidth = tabbarScrollTrack.clientWidth;

                    if (!overflow || trackWidth <= 0 || tabbarTabs.scrollWidth <= 0) {
                        tabbarScrollThumb.style.width = '0px';
                        tabbarScrollThumb.style.transform = 'translateX(0px)';

                        return;
                    }

                    const thumbWidth = Math.max(24, Math.round(trackWidth * (tabbarTabs.clientWidth / tabbarTabs.scrollWidth)));
                    const travel = Math.max(1, trackWidth - thumbWidth);
                    const left = Math.round((tabbarTabs.scrollLeft / maxScroll) * travel);

                    tabbarScrollThumb.style.width = `${thumbWidth}px`;
                    tabbarScrollThumb.style.transform = `translateX(${left}px)`;
                }
            };

            syncTabbarOverflow();
            window.addEventListener('resize', syncTabbarOverflow);
            new ResizeObserver(syncTabbarOverflow).observe(tabbarTabs);
            tabbarTabs?.addEventListener('scroll', () => {
                hideTabPreview();
                syncTabbarOverflow();

                if (!tabPreviewsEnabled || tabPreviewPointerX === null || tabPreviewPointerY === null) {
                    return;
                }

                tabPreviewScrollTimer = window.setTimeout(() => {
                    tabPreviewScrollTimer = null;

                    if (tabPreviewPointerX === null || tabPreviewPointerY === null) {
                        return;
                    }

                    const under = document.elementFromPoint(tabPreviewPointerX, tabPreviewPointerY);
                    const tab = under?.closest?.('.tab');

                    if (tab) {
                        scheduleTabPreview(tab);
                    }
                }, 140);
            }, { passive: true });

            if (tabbarScrollThumb) {
                let scrollDrag = null;

                tabbarScrollThumb.addEventListener('pointerdown', (event) => {
                    if (event.pointerType !== 'touch' && event.button !== 0) {
                        return;
                    }

                    const trackWidth = tabbarScrollTrack?.clientWidth || 1;
                    const travel = Math.max(1, trackWidth - tabbarScrollThumb.offsetWidth);

                    scrollDrag = {
                        pointerId: event.pointerId,
                        startX: event.clientX,
                        startScroll: tabbarTabs.scrollLeft,
                        travel,
                    };

                    tabbarScrollThumb.setPointerCapture?.(event.pointerId);
                    tabbarScrollThumb.classList.add('dragging');
                    event.preventDefault();
                });

                tabbarScrollThumb.addEventListener('pointermove', (event) => {
                    if (!scrollDrag) {
                        return;
                    }

                    const maxScroll = Math.max(0, tabbarTabs.scrollWidth - tabbarTabs.clientWidth);

                    if (maxScroll <= 0) {
                        return;
                    }

                    const delta = event.clientX - scrollDrag.startX;
                    tabbarTabs.scrollLeft = scrollDrag.startScroll + (delta / scrollDrag.travel) * maxScroll;
                });

                const finishScrollDrag = () => {
                    if (!scrollDrag) {
                        return;
                    }

                    try {
                        tabbarScrollThumb.releasePointerCapture(scrollDrag.pointerId);
                    } catch (error) {
                        // Pointer capture is optional.
                    }

                    scrollDrag = null;
                    tabbarScrollThumb.classList.remove('dragging');
                };

                tabbarScrollThumb.addEventListener('pointerup', finishScrollDrag);
                tabbarScrollThumb.addEventListener('pointercancel', finishScrollDrag);
            }

            // On initial load (including opening a tab from a notification, which
            // renders the tab server-side) make sure the active tab is visible.
            const revealInitialActiveTab = () => {
                const activeKey = tabbar?.dataset.active || '';
                const active = (activeKey
                    ? tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(activeKey)}"]`)
                    : null) || tabbarTabs?.querySelector('.tab.active');

                if (active) {
                    revealTabElement(active);
                }

                syncTabbarOverflow();
            };

            requestAnimationFrame(revealInitialActiveTab);
            window.addEventListener('load', revealInitialActiveTab);

            // A mouse wheel scrolls the tab strip sideways when it overflows.
            // Registered once here; the strip element itself is never replaced.
            tabbarTabs?.addEventListener('wheel', (event) => {
                if (tabbarTabs.scrollWidth <= tabbarTabs.clientWidth) {
                    return;
                }

                const delta = Math.abs(event.deltaX) > Math.abs(event.deltaY) ? event.deltaX : event.deltaY;

                if (delta === 0) {
                    return;
                }

                event.preventDefault();
                tabbarTabs.scrollLeft += event.deltaMode === 1 ? delta * 16 : delta;
            }, { passive: false });

            document.addEventListener('click', (event) => {
                if (tabMenu && !tabMenu.contains(event.target)) {
                    closeTabMenu();
                }
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    closeTabMenu();
                    clearMarkedTabs();
                }

                // Ctrl/Cmd+A in the tab bar context selects all tabs.
                if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'a') {
                    const busy = event.target?.closest?.('input, textarea, select, [contenteditable="true"]');
                    const inTabbar = Boolean(tabbar?.contains(document.activeElement))
                        || Boolean(tabMenu)
                        || document.activeElement === document.body;

                    if (inTabbar && !busy && tabbarTabs) {
                        const keys = Array.from(tabbarTabs.querySelectorAll('[data-tab-key]:not(.tab-pending)'))
                            .map((tab) => tab.dataset.tabKey);

                        if (keys.length > 0) {
                            event.preventDefault();
                            markedTabs.clear();
                            keys.forEach((key) => markedTabs.add(key));
                            markAnchorKey = tabbar?.dataset.active || keys[0];
                            syncMarkedTabs();
                        }
                    }

                    return;
                }

                // Del/Shift+Del on marked tabs deletes those messages.
                if (event.key === 'Delete' && !event.ctrlKey && !event.metaKey && !event.altKey) {
                    const busy = event.target?.closest?.('input, textarea, select, [contenteditable="true"]');
                    const menuOpen = Boolean(tabMenu)
                        || Boolean(appMenu?.open)
                        || Boolean(accountsSlot?.querySelector('.desktop-accounts-menu:not([hidden])'));

                    if (markedTabs.size > 0 && !busy && !menuOpen) {
                        event.preventDefault();
                        deleteTabs(Array.from(markedTabs), event.shiftKey);

                        return;
                    }
                }

                // Del/Shift+Del in a message tab also works while the shell's own
                // chrome has focus; the tab iframe performs the deletion.
                if (event.key === 'Delete' && !event.ctrlKey && !event.metaKey && !event.altKey) {
                    const active = tabbar?.dataset.active || '';
                    const frame = active ? panels.get(active) : null;
                    const busy = event.target?.closest?.('input, textarea, select, [contenteditable="true"]');
                    const menuOpen = Boolean(tabMenu)
                        || Boolean(appMenu?.open)
                        || Boolean(accountsSlot?.querySelector('.desktop-accounts-menu:not([hidden])'));

                    if (active && !active.startsWith('account:') && frame && !busy && !menuOpen) {
                        event.preventDefault();
                        frame.contentWindow?.postMessage({ type: 'desktop-delete-message', permanent: event.shiftKey }, '*');
                    }

                    return;
                }

                // Ctrl+Tab / Ctrl+Shift+Tab cycle through the open message tabs.
                if (event.key === 'Tab' && event.ctrlKey && !event.altKey && !event.metaKey) {
                    const keys = Array.from(tabbarTabs?.querySelectorAll('[data-tab-key]') || []).map((tab) => tab.dataset.tabKey);

                    if (keys.length === 0) {
                        return;
                    }

                    event.preventDefault();

                    const current = tabbar?.dataset.active || '';
                    const index = keys.indexOf(current);
                    const step = event.shiftKey ? -1 : 1;
                    const next = index === -1
                        ? (step === 1 ? keys[0] : keys[keys.length - 1])
                        : keys[(index + step + keys.length) % keys.length];

                    if (next && next !== current) {
                        activateTab(next);
                    }
                }
            });

                        const avatarProgressEl = document.getElementById('avatar-progress');
                        const avatarProgressTitle = document.getElementById('avatar-progress-title');
                        const avatarProgressPercent = document.getElementById('avatar-progress-percent');
                        const avatarProgressTrack = document.getElementById('avatar-progress-track');
                        const avatarProgressFill = document.getElementById('avatar-progress-fill');
                        const avatarProgressCurrent = document.getElementById('avatar-progress-current');
                        const avatarProgressWorkers = document.getElementById('avatar-progress-workers');
                        const avatarProgressMinimize = document.getElementById('avatar-progress-minimize');
                        let avatarProgressPos = null;
                        let avatarProgressDrag = null;
                        let avatarProgressMinimized = false;

                        try {
                            avatarProgressMinimized = window.localStorage?.getItem('avatarProgressMinimized') === '1';
                        } catch (error) {
                            avatarProgressMinimized = false;
                        }

                        const applyAvatarProgressMinimized = (minimized) => {
                            if (!avatarProgressEl) {
                                return;
                            }

                            avatarProgressMinimized = !!minimized;
                            avatarProgressEl.classList.toggle('minimized', avatarProgressMinimized);
                            avatarProgressEl.setAttribute('aria-expanded', String(!avatarProgressMinimized));

                            if (avatarProgressMinimize) {
                                const label = avatarProgressMinimized ? avatarProgressLabels.restore : avatarProgressLabels.minimize;
                                avatarProgressMinimize.title = label;
                                avatarProgressMinimize.setAttribute('aria-label', label);
                            }

                            try {
                                window.localStorage?.setItem('avatarProgressMinimized', avatarProgressMinimized ? '1' : '0');
                            } catch (error) {
                                // Storage is optional.
                            }

                            if (avatarProgressMinimized) {
                                snapAvatarProgressToCorner(true);
                            }
                        };

                        const clampAvatarProgressPosition = (left, top) => {
                            const width = avatarProgressEl?.offsetWidth || 300;
                            const height = avatarProgressEl?.offsetHeight || 76;

                            return {
                                left: Math.max(4, Math.min(left, Math.max(4, window.innerWidth - width - 4))),
                                top: Math.max(4, Math.min(top, Math.max(4, window.innerHeight - height - 4))),
                            };
                        };

                        const snapAvatarProgressToCorner = (save = true) => {
                            if (!avatarProgressEl || !avatarProgressMinimized || avatarProgressEl.hidden) {
                                return;
                            }

                            const rect = avatarProgressEl.getBoundingClientRect();
                            const margin = 8;
                            const width = rect.width;
                            const height = rect.height;
                            const left = margin;
                            const right = Math.max(left, window.innerWidth - width - margin);
                            const centerX = Math.max(left, (window.innerWidth - width) / 2);
                            const top = margin;
                            const bottom = Math.max(top, window.innerHeight - height - margin);
                            const candidates = [
                                { left, top },
                                { left: right, top },
                                { left: centerX, top },
                                { left, top: bottom },
                                { left: right, top: bottom },
                                { left: centerX, top: bottom },
                            ];
                            const currentX = rect.left + width / 2;
                            const currentY = rect.top + height / 2;
                            const best = candidates.reduce((closest, candidate) => {
                                const cx = candidate.left + width / 2;
                                const cy = candidate.top + height / 2;
                                const distance = (cx - currentX) ** 2 + (cy - currentY) ** 2;

                                return !closest || distance < closest.distance ? { candidate, distance } : closest;
                            }, null);
                            const pos = {
                                left: Math.round(best.candidate.left),
                                top: Math.round(best.candidate.top),
                            };

                            avatarProgressEl.classList.add('snapping');
                            avatarProgressEl.style.left = `${pos.left}px`;
                            avatarProgressEl.style.top = `${pos.top}px`;
                            window.setTimeout(() => avatarProgressEl.classList.remove('snapping'), 220);
                            avatarProgressPos = pos;
                            avatarProgressPosition = {
                                ...(avatarProgressPosition || {}),
                                left: pos.left,
                                top: pos.top,
                            };

                            if (save) {
                                fetch(avatarProgressSaveUrl, {
                                    method: 'POST',
                                    headers: {
                                        'Content-Type': 'application/json',
                                        'Accept': 'application/json',
                                        'X-CSRF-TOKEN': csrf,
                                    },
                                    body: JSON.stringify({ left: pos.left, top: pos.top }),
                                }).catch(() => {});
                            }
                        };

                        const applyAvatarProgressPosition = (position) => {
                            if (!avatarProgressEl) {
                                return;
                            }

                            const saved = position || avatarProgressPos || avatarProgressPosition;
                            let next;

                            if (saved && Number.isFinite(Number(saved.width)) && Number(saved.width) > 0) {
                                avatarProgressEl.style.width = `${Math.round(Number(saved.width))}px`;
                            }

                            if (saved && Number.isFinite(Number(saved.height)) && Number(saved.height) > 0) {
                                avatarProgressEl.style.height = `${Math.round(Number(saved.height))}px`;
                            }

                            if (saved && Number.isFinite(Number(saved.left)) && Number.isFinite(Number(saved.top))) {
                                next = clampAvatarProgressPosition(Number(saved.left), Number(saved.top));
                            } else {
                                const width = avatarProgressEl.offsetWidth || 300;
                                const height = avatarProgressEl.offsetHeight || 76;
                                next = clampAvatarProgressPosition((window.innerWidth - width) / 2, window.innerHeight - height - 16);
                            }

                            avatarProgressEl.style.left = `${next.left}px`;
                            avatarProgressEl.style.top = `${next.top}px`;
                            avatarProgressPos = next;
                        };

                        const updateProgressBar = (enabled, progress, labels) => {
                            if (!avatarProgressEl) {
                                return;
                            }

                            avatarProgressEnabled = Boolean(enabled);

                            if (!avatarProgressEnabled || !progress || !progress.active) {
                                avatarProgressEl.hidden = true;

                                return;
                            }

                            const wasHidden = avatarProgressEl.hidden;
                            avatarProgressEl.hidden = false;

                            if (wasHidden) {
                                applyAvatarProgressPosition(avatarProgressPosition);

                                if (avatarProgressMinimized) {
                                    snapAvatarProgressToCorner(false);
                                }
                            }

                            if (avatarProgressTitle) {
                                avatarProgressTitle.textContent = labels.title || '';
                            }

                            const percent = Math.max(0, Math.min(100, Math.round(Number(progress.percent) || 0)));
                            const type = String(progress.type || '');
                            const value = String(progress.value || '');
                            const workers = Array.isArray(progress.workers) ? progress.workers : [];
                            const hasWorkers = workers.length > 0;
                            let text = labels[type] || '';

                            if (text.includes('%s')) {
                                text = text.replace('%s', value);
                            }

                            if (!text) {
                                text = labels.idle || '';
                            }

                            if (avatarProgressTrack) {
                                avatarProgressTrack.hidden = hasWorkers;
                            }

                            if (avatarProgressCurrent) {
                                avatarProgressCurrent.hidden = hasWorkers;
                                avatarProgressCurrent.textContent = hasWorkers ? '' : text;
                            }

                            if (avatarProgressWorkers) {
                                avatarProgressWorkers.hidden = !hasWorkers;
                                avatarProgressWorkers.replaceChildren();

                                workers.forEach((worker) => {
                                    const workerPercent = Math.max(0, Math.min(100, Math.round(Number(worker.percent) || 0)));
                                    const row = document.createElement('div');
                                    row.className = 'avatar-progress-worker';

                                    const head = document.createElement('div');
                                    head.className = 'avatar-progress-worker-head';

                                    const labelEl = document.createElement('span');
                                    labelEl.className = 'avatar-progress-worker-label';
                                    let workerLabel = String(worker.name || '');

                                    if (worker.label) {
                                        workerLabel += (workerLabel ? ' — ' : '') + String(worker.label);
                                    }

                                    labelEl.textContent = workerLabel;

                                    const percentEl = document.createElement('span');
                                    percentEl.className = 'avatar-progress-worker-percent';
                                    percentEl.textContent = `${workerPercent}%`;

                                    head.appendChild(labelEl);
                                    head.appendChild(percentEl);

                                    const track = document.createElement('div');
                                    track.className = 'avatar-progress-worker-track';

                                    const fill = document.createElement('div');
                                    fill.className = 'avatar-progress-worker-fill';
                                    fill.style.width = `${workerPercent}%`;
                                    track.appendChild(fill);

                                    row.appendChild(head);
                                    row.appendChild(track);
                                    avatarProgressWorkers.appendChild(row);
                                });
                            }

                            avatarProgressPercent.textContent = `${percent}%`;
                            avatarProgressFill.style.width = `${percent}%`;
                        };

                        const updateAvatarProgress = (enabled, progress) => {
                            updateProgressBar(enabled, progress, avatarProgressLabels);
                        };

                        const updateLdapCacheProgress = (enabled, progress) => {
                            updateProgressBar(enabled, progress, ldapCacheProgressLabels);
                        };

                        if (avatarProgressEl) {
                            let avatarProgressSuppressClick = false;

                            avatarProgressEl.addEventListener('pointerdown', (event) => {
                                if (event.pointerType !== 'touch' && event.button !== 0) {
                                    return;
                                }

                                const rect = avatarProgressEl.getBoundingClientRect();
                                avatarProgressDrag = {
                                    pointerId: event.pointerId,
                                    startX: event.clientX,
                                    startY: event.clientY,
                                    left: rect.left,
                                    top: rect.top,
                                    moved: false,
                                };
                                avatarProgressEl.classList.add('dragging');

                                try {
                                    avatarProgressEl.setPointerCapture(event.pointerId);
                                } catch (error) {
                                    // Pointer capture is optional.
                                }

                                event.preventDefault();
                            });

                            avatarProgressEl.addEventListener('pointermove', (event) => {
                                if (!avatarProgressDrag) {
                                    return;
                                }

                                const dx = event.clientX - avatarProgressDrag.startX;
                                const dy = event.clientY - avatarProgressDrag.startY;

                                if (Math.abs(dx) > 3 || Math.abs(dy) > 3) {
                                    avatarProgressDrag.moved = true;
                                }

                                const pos = clampAvatarProgressPosition(
                                    avatarProgressDrag.left + dx,
                                    avatarProgressDrag.top + dy,
                                );

                                avatarProgressEl.style.left = `${pos.left}px`;
                                avatarProgressEl.style.top = `${pos.top}px`;
                                avatarProgressPos = pos;
                            });

                            const finishAvatarProgressDrag = () => {
                                if (!avatarProgressDrag) {
                                    return;
                                }

                                const drag = avatarProgressDrag;
                                avatarProgressDrag = null;
                                avatarProgressEl.classList.remove('dragging');

                                try {
                                    avatarProgressEl.releasePointerCapture(drag.pointerId);
                                } catch (error) {
                                    // Pointer capture is optional.
                                }

                                const rect = avatarProgressEl.getBoundingClientRect();

                                if (avatarProgressMinimized) {
                                    if (!drag.moved) {
                                        return;
                                    }

                                    avatarProgressSuppressClick = true;
                                    window.setTimeout(() => { avatarProgressSuppressClick = false; }, 200);
                                    snapAvatarProgressToCorner(true);

                                    return;
                                }

                                const pos = {
                                    left: Math.round(rect.left),
                                    top: Math.round(rect.top),
                                    width: Math.round(rect.width),
                                    height: Math.round(rect.height),
                                };

                                avatarProgressPosition = pos;
                                avatarProgressPos = { left: pos.left, top: pos.top };

                                fetch(avatarProgressSaveUrl, {
                                    method: 'POST',
                                    headers: {
                                        'Content-Type': 'application/json',
                                        'Accept': 'application/json',
                                        'X-CSRF-TOKEN': csrf,
                                    },
                                    body: JSON.stringify(pos),
                                }).catch(() => {});
                            };

                            avatarProgressEl.addEventListener('pointerup', finishAvatarProgressDrag);
                            avatarProgressEl.addEventListener('pointercancel', finishAvatarProgressDrag);
                            avatarProgressEl.addEventListener('popup-resized', (event) => {
                                avatarProgressPosition = event.detail;
                                avatarProgressPos = { left: event.detail.left, top: event.detail.top };
                            });

                            if (avatarProgressMinimize) {
                                avatarProgressMinimize.addEventListener('pointerdown', (event) => event.stopPropagation());
                                avatarProgressMinimize.addEventListener('click', (event) => {
                                    event.preventDefault();
                                    event.stopPropagation();
                                    applyAvatarProgressMinimized(true);
                                });
                            }

                            avatarProgressEl.addEventListener('click', (event) => {
                                if (!avatarProgressMinimized || avatarProgressSuppressClick) {
                                    return;
                                }

                                event.preventDefault();
                                event.stopPropagation();
                                applyAvatarProgressMinimized(false);
                                if (avatarProgressMinimized) {
                                    snapAvatarProgressToCorner(false);

                                    return;
                                }

                                const rect = avatarProgressEl.getBoundingClientRect();
                                const pos = clampAvatarProgressPosition(rect.left, rect.top);
                                avatarProgressEl.style.left = `${pos.left}px`;
                                avatarProgressEl.style.top = `${pos.top}px`;
                                avatarProgressPos = pos;
                            });

                            applyAvatarProgressMinimized(avatarProgressMinimized);

                            window.addEventListener('resize', () => {
                                if (avatarProgressEl.hidden) {
                                    return;
                                }

                                const rect = avatarProgressEl.getBoundingClientRect();
                                const pos = clampAvatarProgressPosition(rect.left, rect.top);
                                avatarProgressEl.style.left = `${pos.left}px`;
                                avatarProgressEl.style.top = `${pos.top}px`;
                                avatarProgressPos = pos;
                            });
                        }

                        const refreshStatus = async () => {
                try {
                    const statusUrl = new URL('{{ route('desktop.status') }}', window.location.href);

                    if (currentAccountId) {
                        statusUrl.searchParams.set('account', String(currentAccountId));
                    }

                    if (typeof activePanelKey === 'string' && activePanelKey) {
                        statusUrl.searchParams.set('panel', activePanelKey);
                    }

                    const response = await fetch(statusUrl.toString(), {
                        headers: { 'Accept': 'application/json' },
                        cache: 'no-store',
                    });

                    if (!response.ok) {
                        return;
                    }

                    const data = await response.json();

                    if (data.locale && data.locale !== document.documentElement.lang) {
                        window.location.reload();

                        return;
                    }

                    if (data.theme && data.theme !== document.documentElement.dataset.themePreference) {
                        window.location.reload();

                        return;
                    }

                    // Reload a tab's sender icon when its photo version changed, and
                    // restore an icon that was removed after a transient load error.
                    Object.entries(data.tab_icons || {}).forEach(([key, version]) => {
                        const tab = tabbarTabs?.querySelector(`[data-tab-key="${CSS.escape(key)}"]:not(.tab-pending)`);

                        if (!tab) {
                            return;
                        }

                        const serverIcon = data.tab_icon_urls?.[key] || '';
                        const icon = tab.querySelector('.tab-sender-icon');

                        if (!icon) {
                            if (!serverIcon) {
                                return;
                            }

                            const image = document.createElement('img');
                            image.className = 'tab-sender-icon';
                            image.src = serverIcon;
                            image.alt = '';
                            image.addEventListener('error', () => image.remove(), { once: true });
                            const title = tab.querySelector('.tab-title');

                            if (title) {
                                tab.insertBefore(image, title);
                            } else {
                                tab.prepend(image);
                            }

                            return;
                        }

                        const current = Number(new URL(icon.src, window.location.href).searchParams.get('pv') || 0);

                        if (Number(version) > current) {
                            if (serverIcon) {
                                icon.src = serverIcon;
                            } else {
                                const url = new URL(icon.src, window.location.href);
                                url.searchParams.set('pv', String(version));
                                icon.src = url.href;
                            }
                        }
                    });

                    if (data.ldap_progress_enabled && data.ldap_progress && data.ldap_progress.active) {
                        updateLdapCacheProgress(true, data.ldap_progress);
                    } else if (data.imap_progress_enabled && data.imap_progress && data.imap_progress.active) {
                        updateProgressBar(true, data.imap_progress, imapCacheProgressLabels);
                    } else {
                        updateAvatarProgress(data.avatar_progress_enabled, data.avatar_progress);
                    }

                    total.textContent = `${data.total} ${unreadLabel}`;
                    total.hidden = !data.display.toolbar;

                    showPendingNotifications(data.notifications);
                    updateAccountSwitcher(data.accounts || [], data.display || {});

                    const authFailed = (data.accounts || []).find((account) => String(account.id) === String(currentAccountId) && account.imap_auth_failed);

                    if (authFailed && !authRedirecting) {
                        authRedirecting = true;
                        const target = authFailed.auth_redirect_url || authFailed.edit_url;
                        const delay = (data.notifications || []).length ? 1200 : 0;

                        if (delay > 0) {
                            setTimeout(() => { window.location.href = target; }, delay);
                        } else {
                            window.location.href = target;
                        }

                        return;
                    }

                    (data.accounts || []).forEach((account) => {
                        const id = String(account.id ?? '');

                        if (!id) {
                            return;
                        }

                        const offline = !!account.offline;

                        if (accountOfflineStates.has(id) && accountOfflineStates.get(id) !== offline) {
                            const frame = panels.get('account:' + id);

                            try {
                                frame?.contentWindow?.postMessage({ type: 'desktop-refresh-quota', offline }, '*');
                            } catch (error) {
                                // Cross-origin or detached frame.
                            }
                        }

                        accountOfflineStates.set(id, offline);
                    });

                    activeFrame()?.contentWindow?.postMessage({
                        type: 'desktop-accounts',
                        accounts: data.accounts,
                        display: data.display,
                    }, '*');
                } catch (error) {
                    // The status endpoint is optional; ignore transient failures.
                }
            };

            if (activePanelKey.startsWith('account:')) {
                requestUnreadRecount(activePanelKey.slice('account:'.length));
            }

            document.getElementById('unread-total')?.addEventListener('click', (event) => {
                const button = event.currentTarget;
                event.preventDefault();
                event.stopPropagation();

                window.DesktopActionDropdown?.open(button, [{
                    label: @json(__('app.check_new_email')),
                    onClick: async () => {
                        try {
                            const response = await fetch(button.dataset.checkUrl, {
                                method: 'POST',
                                headers: {
                                    'X-CSRF-TOKEN': csrf,
                                    'Accept': 'application/json',
                                },
                            });
                            const data = await response.json().catch(() => null);

                            if (response.ok && data?.ok) {
                                window.AppNotify?.(data.message || @json(__('app.flash.mail_check_queued')), 'success');
                            } else {
                                window.AppNotify?.(@json(__('app.flash.save_failed')), 'error');
                            }
                        } catch (error) {
                            window.AppNotify?.(@json(__('app.flash.save_failed')), 'error');
                        }
                    },
                }]);
            });

            refreshStatus();
            setInterval(refreshStatus, 2000);
        </script>
    @endpush
@endsection
