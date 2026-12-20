</main>

<footer class="nxm-footer" role="contentinfo">
    <nav class="nxm-footer__links" aria-label="{{ __('functions.text_footer_nav') }}">
        <a href="/web/rules">{{ __('functions.text_rules') }}</a>
        <a href="/web/faq">{{ __('faq.head_faq') }}</a>
        <a href="/web/staff">{{ __('functions.text_staff') }}</a>
        @if($chrome->enableDonation)<a href="/web/donate">{{ __('donate.text_donate') }}</a>@endif
    </nav>
    <span class="nxm-footer__copy">(c) <a href="{{ $chrome->baseUrl }}">{{ $chrome->siteName }}</a>
        {{ $chrome->footer->icpLicense !== '' ? $chrome->footer->icpLicense.' ' : '' }}{{ $chrome->footer->yearFounded != date('Y') ? $chrome->footer->yearFounded.'-' : '' }}{{ date('Y') }} {{ $chrome->footer->versionHtml }}</span>
    @if($chrome->footer->debugEnabled)
    <div id="sql_debug">{{ __('functions.sql_query_list') }} <ul>
        @foreach($chrome->footer->debugQueries as $query)
        <li>{{ $query['query'] }} [{{ $query['time'] }}]</li>
        @endforeach
        @foreach($chrome->footer->debugLaravelQueries as $query)
        <li>{{ $query['query'] }} [{{ $query['time'] }} ms]</li>
        @endforeach
    </ul>
    Redis key read: <ul>
        @foreach($chrome->footer->debugRedisReads as $keyName => $hits)
        <li>{{ $keyName }} : {{ $hits }}</li>
        @endforeach
    </ul>
    Redis key write: <ul>
        @foreach($chrome->footer->debugRedisWrites as $keyName => $hits)
        <li>{{ $keyName }} : {{ $hits }}</li>
        @endforeach
    </ul>
    </div>
    @endif
    {{ $chrome->footer->keyShortcutHtml }}
    {{ $chrome->footer->analyticsHtml }}
</footer>

<img id="nexus-preview" alt="" role="presentation" class="nx-hidden" />
@if($chrome->variant !== 'auth')
@if($chrome->head->cspNonce !== '')
<script type="text/javascript" nonce="{{ $chrome->head->cspNonce }}">
@else
<script type="text/javascript">
@endif
    window.nexusLayerOptions = {
        confirm: {btnAlign: 'c', title: @json(__('functions.text_confirm')), btn: [@json(__('functions.text_ok')), @json(__('label.cancel'))]},
        alert: {btnAlign: 'c', title: @json(__('functions.text_info')), btn: [@json(__('functions.text_ok')), @json(__('label.cancel'))]},
        labels: {close: @json(__('functions.text_close')), loading: @json(__('functions.text_loading'))}
    }
</script>
@endif
@foreach($chrome->footer->footScripts as $src)
<script type="text/javascript" src="{{ \App\Support\AssetAppender::versionedSrc($src) }}"></script>
@endforeach
@foreach (\App\Support\AssetAppender::getAppendFootersSafe() as $html)
{{ $html }}
@endforeach
{{-- livewire.js carries the bundled Alpine runtime for its own wire:*
     evaluation; auto-injection stays off on pages with no components.
     Plain Alpine components stay banned (ADR 0043) — interactivity is
     Livewire for server state or vanilla data-* hooks for client state. --}}
@livewireScripts
</body></html>
