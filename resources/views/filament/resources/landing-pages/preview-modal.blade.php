{{--
    The editor's Preview button: the phone preview of the editor's current content, larger and
    on its own (useful on small screens where the live preview sits under the form).
--}}
<div>
    @livewire(\App\Livewire\LandingPagePreview::class, ['content' => $content, 'followsEditor' => false], key('landing-preview-modal-'.md5(json_encode($content))))
</div>
