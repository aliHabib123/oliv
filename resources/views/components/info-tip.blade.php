@props([
    // What the button is called for screen readers, e.g. "About categories".
    'label',
    // Ties the button to its popover; give each tip on a page its own id.
    'id',
])
{{-- A small "i" button that opens a short help popover. Works with keyboard and touch, closes on Escape or a click away. Plain Tailwind classes, so it works on the sign-up pages too. --}}
<span class="relative inline-block align-middle" data-info-tip>
    <button type="button" aria-label="{{ $label }}" aria-expanded="false" aria-controls="{{ $id }}" data-info-tip-button
        class="inline-flex h-6 w-6 items-center justify-center rounded-full border border-gray-300 text-gray-500 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-500">
        <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/></svg>
    </button>
    <span id="{{ $id }}" role="note" tabindex="-1" hidden data-info-tip-panel
        class="absolute left-1/2 top-full z-20 mt-2 w-72 -translate-x-1/2 rounded-lg border border-gray-200 bg-white p-3 text-left text-sm font-normal leading-snug text-gray-700 shadow-lg [-webkit-text-fill-color:#374151] [background-clip:border-box] max-sm:fixed max-sm:top-32 max-sm:inset-x-4 max-sm:left-4 max-sm:w-auto max-sm:translate-x-0">
        {{ $slot }}
    </span>
</span>
@once
    <script>
        (function () {
            function closeAll(except) {
                document.querySelectorAll('[data-info-tip]').forEach(function (tip) {
                    if (tip === except) return;
                    tip.querySelector('[data-info-tip-panel]').hidden = true;
                    tip.querySelector('[data-info-tip-button]').setAttribute('aria-expanded', 'false');
                });
            }
            document.addEventListener('focusout', function (event) {
                var tip = event.target.closest('[data-info-tip]');
                if (tip && !tip.contains(event.relatedTarget)) closeAll(null);
            });
            document.addEventListener('click', function (event) {
                if (event.target.closest('[data-info-tip-panel]')) return;
                var button = event.target.closest('[data-info-tip-button]');
                var tip = button ? button.closest('[data-info-tip]') : null;
                closeAll(tip);
                if (!tip) return;
                var panel = tip.querySelector('[data-info-tip-panel]');
                panel.hidden = !panel.hidden;
                button.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
            });
            document.addEventListener('keydown', function (event) {
                if (event.key !== 'Escape') return;
                var open = document.querySelector('[data-info-tip-button][aria-expanded="true"]');
                closeAll(null);
                if (open) open.focus();
            });
        })();
    </script>
@endonce
