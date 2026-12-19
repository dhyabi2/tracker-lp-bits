<div class="nexus-input-box"><span wire:offline role="status">{{ __('functions.title_offline') }}</span>
    <div>
        <input type="text" id="name" name="name" size="60" value="{{ $name }}" wire:model="name" aria-label="{{ __('upload.row_torrent_name') }}"@if ($invalid) aria-invalid="true" aria-describedby="name-error"@endif>
        <span class="medium">{{ __('upload.text_torrent_name_note') }}</span>
    </div>
    <div>
        <input type="button" class="nexus-action-btn nx-postbtn" value="{{ __('upload.fill_setlist') }}" wire:click="lookup" wire:loading.attr="disabled" wire:target="lookup">
        <span class="medium" wire:loading wire:target="lookup">{{ __('upload.fill_setlist_loading') }}</span>
        @if ($error !== '')
            <div class="nx-field__error" role="alert">{{ $error }}</div>
        @endif
    </div>
</div>
