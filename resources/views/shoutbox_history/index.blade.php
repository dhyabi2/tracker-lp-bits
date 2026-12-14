@extends('layouts.app')

@section('title', $title ?? (__('shoutbox.text_history_title')))

@section('content')
<script nonce="{{ $cspNonce ?? '' }}">var SHOUT_CSRF = '{{ $vm->csrfToken ?? '' }}';@include('shoutbox._js_lang')</script>
<script src="{{ \App\Support\AssetAppender::versionedSrc('js/shoutbox.js') }}" type="text/javascript"></script>

<x-page :title="__('shoutbox.text_history_title')" width="list">
<section class="nx-idx-card">
<form action="/web/shoutbox_history" method="get" class="sbx-filter">
<span class="sbx-filter-fl">{{ __('shoutbox.text_username')}} <input type="text" name="user" value="{{ $vm->filters['user'] ?? '' }}" aria-label="{{ __('shoutbox.text_username') }}" /></span>
<span class="sbx-filter-fl">{{ __('shoutbox.text_from')}} <input type="date" name="from" value="{{ $vm->filters['from'] ?? '' }}" aria-label="{{ __('shoutbox.text_from') }}" /></span>
<span class="sbx-filter-fl">{{ __('shoutbox.text_to')}} <input type="date" name="to" value="{{ $vm->filters['to'] ?? '' }}" aria-label="{{ __('shoutbox.text_to') }}" /></span>
<span class="sbx-filter-fl">{{ __('shoutbox.text_search')}} <input type="text" name="search" value="{{ $vm->filters['search'] ?? '' }}" aria-label="{{ __('shoutbox.text_search') }}" /></span>
<button type="submit" class="nx-btn nx-btn--primary">{{ __('shoutbox.text_filter')}}</button>
@if (array_filter((array) $vm->filters, fn ($v) => $v !== '' && $v !== null))<a class="sbx-filter-reset" href="/web/shoutbox_history">{{ __('shoutbox.text_history_reset') }}</a>@endif
</form>
</section>

<section class="nx-idx-card nx-shout-log">
@if (empty($vm->items))
<x-empty-state :title="__('shoutbox.text_history_empty')" />
@else
@foreach ($vm->items as $item)
    @if ($item['newDay'])<div class="sbx-daydiv">{{ $item['dayLabel'] }}</div>@endif
    <div class="{{ $item['rowClass'] }} sbx-row">
        <div class="sbx-avcol"><x-shoutbox.avatar :url="$item['avatarUrl']" :user-id="$item['avatarUserId']" :tooltip="$item['avatarTooltip']" :spacer="$item['avatarSpacer']" /></div>
        <div class="sbx-body">
            @unless ($item['avatarSpacer'])
                <div class="sbx-hd">@if ($item['classBadge'] !== null)<x-shoutbox.class-badge :modifier="$item['classBadge']['modifier']" :tooltip="$item['classBadge']['tooltip']" :label="$item['classBadge']['label']" />@endif@if (! empty($item['isGuest']))<b>{{ $item['username'] }}</b>@else{{ $item['username'] }}@endif <span class="sbx-time">{{ $item['clock'] }}</span></div>
            @endunless
            <div class="sbx-text"><x-shoutbox.message :id="$item['msgId']" :is-long="$item['msgLong']" :raw="$item['msgRaw']" :formatted="$item['msgFormatted']" :edited-time="$item['editedTime']" :label-more="$item['labelMore']" :label-less="$item['labelLess']" /></div>
            @if ($item['reactions'] !== null)<span class="shout-reactions sbx-rx"><x-shoutbox.reactions :shout-id="$item['reactions']['shoutId']" :reactions="$item['reactions']['reactions']" :show-picker="$item['reactions']['showPicker']" :picker-emojis="$item['reactions']['pickerEmojis']" /></span>@endif
        </div>
        @if ($item['actions'] !== null)<span class="shout-actions sbx-act"><x-shoutbox.actions :msg-id="$item['actions']['msgId']" :can-edit="$item['actions']['canEdit']" :can-delete="$item['actions']['canDelete']" /></span>@endif
    </div>
@endforeach
@endif
</section>

@if (($vm->totalPages ?? 0) > 1)
    <div class="sbx-pager">
    @if (($vm->page ?? 1) > 1)<a class="sbx-pager-nav" href="{{ $vm->paginationBase.($vm->page - 1) }}">{{ __('shoutbox.text_prev') }}</a>@endif
    @foreach (($vm->pages ?? []) as $p)
        @if ($p === '…')<span class="sbx-pager-gap">…</span>
        @elseif ($p === ($vm->page ?? 1))<b>{{ $p }}</b>
        @else<a href="{{ $vm->paginationBase.$p }}">{{ $p }}</a>@endif
    @endforeach
    @if (($vm->page ?? 1) < $vm->totalPages)<a class="sbx-pager-nav" href="{{ $vm->paginationBase.($vm->page + 1) }}">{{ __('shoutbox.text_next') }}</a>@endif
    </div>
    <div class="sbx-total">{{ __('shoutbox.text_history_total', ['total' => number_format((int) ($vm->total ?? 0)), 'pages' => $vm->totalPages]) }}</div>
@endif
</x-page>
@endsection
