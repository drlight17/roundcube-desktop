@extends('layouts.app')

@section('title', 'About Roundcube Desktop')

@section('content')
    <div class="page">
        <div class="panel" style="text-align:center">
            <div class="brand" style="justify-content:center; margin-bottom:16px">
                <img src="{{ asset('images/roundcube-logo.svg') }}" alt="Roundcube" class="mark">
                <span>Roundcube Desktop</span>
            </div>

            <h1>Roundcube Desktop</h1>
            <p>The official Roundcube Webmail experience, packaged as a native desktop application.</p>

            <dl class="kv" style="text-align:left; margin-top:22px">
                <dt>App version</dt>
                <dd>{{ config('nativephp.version', '0.1.0') }}</dd>
                <dt>Roundcube</dt>
                <dd>1.7.7 (official, unmodified)</dd>
                <dt>Runtime</dt>
                <dd>NativePHP 2 · Electron</dd>
                <dt>Protocols</dt>
                <dd>IMAP · SMTP</dd>
            </dl>

            <div class="actions" style="justify-content:center; margin-top:24px">
                <a class="btn" href="https://github.com/drlight17/roundcube-desktop" target="_blank" rel="noreferrer">Project on GitHub</a>
                <a class="btn" href="https://roundcube.net" target="_blank" rel="noreferrer">Roundcube.net</a>
            </div>

            <p class="footer-note">
                Roundcube Desktop is an independent packaging project. Roundcube Webmail is licensed under the GNU GPL v3
                (with skin and plugin exceptions). See the bundled LICENSE files for details.
            </p>
        </div>
    </div>
@endsection
