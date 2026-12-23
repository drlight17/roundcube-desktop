@if (!empty($update['available']))
    @php
        $releaseHtml = '';
        if (!empty($update['release_body'])) {
            $releaseHtml = app(\App\Services\Desktop\UpdateChecker::class)->releaseHtml((string) $update['release_body']);
            $releaseHtml = preg_replace(
                '/<a href="(https?:\/\/[^"]+)"/i',
                '<a href="$1" data-external-url="$1" rel="noreferrer"',
                $releaseHtml,
            ) ?? $releaseHtml;
        }
    @endphp
    <div class="panel" style="border-color:var(--accent); text-align:center">
        <h2>{{ __('app.about.update_available', ['version' => $update['latest_version'] ?? ($update['latest_tag'] ?? '')]) }}</h2>
        <p class="small muted">{{ __('app.about.update_hint', ['current' => $update['current_version'] ?? ($version ?? config('nativephp.version', '0.1.0')), 'latest' => $update['latest_version'] ?? '']) }}</p>
        @if ($releaseHtml !== '')
            <div class="small update-release-body" style="text-align:left; margin:10px 0; max-height:220px; overflow:auto">{!! $releaseHtml !!}</div>
        @endif
        <div class="actions" style="justify-content:center; margin-top:12px">
            <a class="btn" href="{{ $update['release_url'] }}" data-external-url="{{ $update['release_url'] }}" rel="noreferrer">{{ __('app.about.open_release') }}</a>
        </div>
    </div>
@endif
