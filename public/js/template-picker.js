/*
 * Card 8.4: the industry and template picker (resources/views/components/template-picker.blade.php),
 * on the sign-up Template step and in Branding's "Change industry or template" window.
 *
 * - Picking an industry shows its templates and ticks its first template when the ticked one
 *   belongs to another industry.
 * - Preview opens a larger, scrollable phone with a copy of that template's preview.
 * - Without this script every industry's templates show and the Preview buttons stay hidden.
 *
 * Event delegation on the document, so pickers added later (a Filament modal) work as well.
 */
(function () {
    'use strict';

    document.documentElement.classList.add('yc-js');

    var lastOpener = null;

    function picker(el) {
        return el && el.closest('[data-template-picker]');
    }

    function showIndustry(root, id) {
        root.querySelectorAll('[data-industry-panel]').forEach(function (panel) {
            panel.hidden = panel.dataset.industryPanel !== id;
        });

        var open = root.querySelector('[data-industry-panel="' + id + '"]');

        if (open && !open.querySelector('[data-template-choice]:checked')) {
            var first = open.querySelector('[data-template-choice]');

            if (first) {
                first.checked = true;
                first.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
    }

    // The largest phone that fits the window (never above real size).
    function fitScale(dialog) {
        var panel = dialog.querySelector('.yc-picker-dialog-panel');
        var host = dialog.querySelector('[data-template-preview-host]');
        var chrome = panel.offsetHeight - host.offsetHeight;
        var height = window.innerHeight - 48 - chrome;
        var width = Math.min(window.innerWidth - 48, panel.clientWidth - 32);

        return Math.max(0.4, Math.min(1, height / 876, width / 417));
    }

    function openPreview(button) {
        var root = picker(button);
        var card = root && root.querySelector('[data-template-card="' + button.dataset.templatePreviewOpen + '"]');
        var dialog = root && root.querySelector('[data-template-preview-dialog]');

        if (!card || !dialog || typeof dialog.showModal !== 'function') {
            return;
        }

        var phone = card.querySelector('.yc-phone-wrap').cloneNode(true);
        phone.querySelectorAll('[aria-hidden]').forEach(function (el) {
            if (el.classList.contains('yc-phone')) {
                el.removeAttribute('aria-hidden');
            }
        });
        phone.querySelectorAll('.yc-phone-inert').forEach(function (el) {
            el.classList.remove('yc-phone-inert');
            el.setAttribute('tabindex', '0');
            el.setAttribute('role', 'region');
            el.setAttribute('aria-label', 'Home screen preview, scrollable');
        });
        phone.querySelectorAll('[data-template-preview]').forEach(function (el) {
            el.removeAttribute('data-template-preview');
        });

        var host = dialog.querySelector('[data-template-preview-host]');
        host.replaceChildren(phone);

        var name = card.querySelector('[data-template-name]');
        var best = card.querySelector('[data-template-best-for]');
        dialog.querySelector('[data-template-preview-title]').textContent = (name ? name.firstChild.textContent.trim() : 'Template') + ' template';
        dialog.querySelector('[data-template-preview-best]').textContent = best ? best.textContent.trim() : '';
        dialog.dataset.templateId = button.dataset.templatePreviewOpen;

        lastOpener = button;
        phone.style.setProperty('--yc-phone-scale', '0.6');
        dialog.showModal();
        phone.style.setProperty('--yc-phone-scale', String(fitScale(dialog)));
        dialog.querySelector('[data-template-preview-close]').focus();
    }

    function closePreview(dialog) {
        if (dialog.open) {
            dialog.close();
        }
    }

    document.addEventListener('change', function (event) {
        var target = event.target;

        if (target.matches && target.matches('[data-industry-choice]') && picker(target)) {
            showIndustry(picker(target), target.value);
        }
    });

    document.addEventListener('click', function (event) {
        var opener = event.target.closest && event.target.closest('[data-template-preview-open]');

        if (opener) {
            openPreview(opener);

            return;
        }

        var dialog = event.target.closest && event.target.closest('[data-template-preview-dialog]');

        if (!dialog) {
            return;
        }

        // A click on the backdrop (the dialog itself, outside its panel) or Close.
        if (event.target === dialog || event.target.closest('[data-template-preview-close]')) {
            closePreview(dialog);

            return;
        }

        if (event.target.closest('[data-template-preview-choose]')) {
            var radio = picker(dialog).querySelector('[data-template-choice][value="' + dialog.dataset.templateId + '"]');

            if (radio) {
                radio.checked = true;
                radio.dispatchEvent(new Event('change', { bubbles: true }));
                lastOpener = radio;
            }

            closePreview(dialog);
        }
    });

    // Esc closes the preview only, not a window the picker sits in (Filament listens on window).
    window.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && event.target.closest && event.target.closest('[data-template-preview-dialog][open]')) {
            event.stopPropagation();
        }
    }, true);

    // Focus goes back to where it was (the Preview button, or the template just chosen).
    document.addEventListener('close', function (event) {
        if (event.target.matches && event.target.matches('[data-template-preview-dialog]')) {
            event.target.querySelector('[data-template-preview-host]').replaceChildren();

            if (lastOpener && document.contains(lastOpener)) {
                lastOpener.focus();
            }

            lastOpener = null;
        }
    }, true);
})();
