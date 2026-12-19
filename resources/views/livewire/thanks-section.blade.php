<div><span wire:offline role="status">{{ __('functions.title_offline') }}</span>
    <input class="nx-postbtn" type="button" wire:click="thank" value="{{ $vm->buttonLabel }}" wire:loading.attr="disabled" wire:target="thank"@if ($vm->hasThanked) disabled="disabled"@endif /> <i wire:loading wire:target="thank">{{ __('functions.text_loading') }}</i>
    &nbsp;&nbsp;<span>@if ($vm->noThanks){{ $vm->noThanksLabel }}@endif</span><span>@foreach ($vm->thanksBy as $name){{ $name }} @endforeach{{ $vm->andMore }}</span>
    @if ($status !== '')
        <div class="nx-field__error" role="alert">{{ $status }}</div>
    @endif
</div>
