<div><span wire:offline role="status">{{ __('functions.title_offline') }}</span>
    <span @if ($open) class="nx-hidden" @endif><a href="#" wire:click.prevent="show">{{ __('details.text_see_full_list') }}</a></span>
    <span @if (! $open) class="nx-hidden" @endif><a href="#" wire:click.prevent="hide">{{ __('details.text_hide_list') }}</a></span>
    <i wire:loading>{{ __('functions.text_loading') }}</i>
    @if ($open)
        @include('viewfilelist.index', ['vm' => $vm, 'CURUSER' => $CURUSER])
    @endif
</div>
