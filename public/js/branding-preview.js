/*
 * The Branding phone (resources/views/components/branding-preview.blade.php), card 8.6. Shared by the
 * sign-up Branding step and the Branding page.
 *
 * 1. The switch under the phone (Home, Product, Cart, Sign in, App icon) is a radio group: click, or arrow keys,
 *    Home and End. The view on show is kept as data-yc-brand-view on <html> and the splash screen as
 *    data-yc-brand-splash, outside every Livewire component, so re-rendering the form never resets them;
 *    the CSS shows the matching view. After every re-render the buttons are synced back to it.
 * 2. Focusing the logo field shows Sign in (the screen with the logo); the app icon or splash fields show
 *    App icon (and the splash screen for the splash).
 * 3. Plain forms (the sign-up step): fields marked data-yc-brand-input move the phone as they change,
 *    before anything is saved. On the Branding page the form is a Livewire form and the phone is drawn
 *    again from its state on every change instead.
 *
 * Plain script, no build step: the portal loads it with a head hook (AdminPanelProvider), the sign-up
 * step with a script tag.
 */
(function () {
    'use strict';

    if (window.ycBrandingPreview) {
        return;
    }

    var root = document.documentElement;
    var VIEWS = ['home', 'product', 'cart', 'sign-in', 'icon'];

    // Fields whose part only shows on one view: focusing them shows that view.
    var FIELD_VIEWS = { logo: 'sign-in', 'app-icon': 'icon', splash: 'icon' };

    function currentView() {
        var view = root.getAttribute('data-yc-brand-view');

        return VIEWS.indexOf(view) === -1 ? 'home' : view;
    }

    function splashOn() {
        return root.getAttribute('data-yc-brand-splash') === 'on';
    }

    // ---------- 1. The switch ----------

    function sync() {
        var view = currentView();

        document.querySelectorAll('[data-yc-brand-show]').forEach(function (button) {
            var on = button.getAttribute('data-yc-brand-show') === view;
            var checked = on ? 'true' : 'false';

            if (button.getAttribute('aria-checked') !== checked) {
                button.setAttribute('aria-checked', checked);
            }

            if (button.getAttribute('tabindex') !== (on ? '0' : '-1')) {
                button.setAttribute('tabindex', on ? '0' : '-1');
            }
        });

        document.querySelectorAll('[data-yc-brand-splash-toggle]').forEach(function (button) {
            var pressed = splashOn() ? 'true' : 'false';

            if (button.getAttribute('aria-pressed') !== pressed) {
                button.setAttribute('aria-pressed', pressed);
            }
        });
    }

    function show(view, focus) {
        if (VIEWS.indexOf(view) === -1) {
            return;
        }

        root.setAttribute('data-yc-brand-view', view);
        sync();

        // Each view starts at its top.
        document.querySelectorAll('[data-yc-brand-preview] .yc-phone-screen').forEach(function (screen) {
            screen.scrollTop = 0;
        });

        if (focus) {
            var button = document.querySelector('[data-yc-brand-show="' + view + '"]');

            if (button) {
                button.focus();
            }
        }
    }

    function splash(on) {
        root.setAttribute('data-yc-brand-splash', on ? 'on' : 'off');
        sync();
    }

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        var option = target ? target.closest('[data-yc-brand-show]') : null;

        if (option) {
            show(option.getAttribute('data-yc-brand-show'), false);

            return;
        }

        if (target && target.closest('[data-yc-brand-splash-toggle]')) {
            splash(!splashOn());
        }
    });

    document.addEventListener('keydown', function (event) {
        var option = event.target instanceof Element ? event.target.closest('[data-yc-brand-show]') : null;

        if (!option) {
            return;
        }

        var index = VIEWS.indexOf(option.getAttribute('data-yc-brand-show'));
        var rtl = getComputedStyle(option).direction === 'rtl';
        var next = null;

        switch (event.key) {
            case 'ArrowRight':
                next = index + (rtl ? -1 : 1);
                break;
            case 'ArrowLeft':
                next = index + (rtl ? 1 : -1);
                break;
            case 'ArrowDown':
                next = index + 1;
                break;
            case 'ArrowUp':
                next = index - 1;
                break;
            case 'Home':
                next = 0;
                break;
            case 'End':
                next = VIEWS.length - 1;
                break;
            case ' ':
            case 'Enter':
                event.preventDefault();
                show(VIEWS[index], true);

                return;
            default:
                return;
        }

        event.preventDefault();
        show(VIEWS[(next + VIEWS.length) % VIEWS.length], true);
    });

    // ---------- 2. Fields that only show on the App icon view ----------

    document.addEventListener('focusin', function (event) {
        var field = event.target instanceof Element ? event.target.closest('.yc-editor-form [data-yc-part]') : null;
        var key = field ? field.getAttribute('data-yc-part') : null;

        if (!document.querySelector('[data-yc-brand-preview]') || !FIELD_VIEWS[key]) {
            return;
        }

        if (currentView() !== FIELD_VIEWS[key]) {
            show(FIELD_VIEWS[key], false);
        }

        if (FIELD_VIEWS[key] === 'icon') {
            splash(key === 'splash');
        }
    });

    // ---------- 3. Plain forms: move the phone as the fields change ----------

    // Black or white text for a background, like ThemeBranding::onColor().
    function onColor(hex) {
        var channels = [1, 3, 5].map(function (i) {
            var c = parseInt(hex.substr(i, 2), 16) / 255;

            return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
        });
        var l = 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];

        return 1.05 / (l + 0.05) >= (l + 0.05) / 0.05 ? '#FFFFFF' : '#000000';
    }

    function parts(name) {
        return document.querySelectorAll('[data-yc-brand-preview] [data-yc-brand="' + name + '"]');
    }

    function showImage(name, file) {
        if (!file) {
            return;
        }

        var url = URL.createObjectURL(file);

        parts(name).forEach(function (el) {
            // The logo is a mask filled with the text colour (as the app tints it); the others are images.
            if (el.tagName === 'IMG') {
                el.src = url;
            } else {
                el.style.setProperty('--yc-brand-logo', 'url("' + url + '")');
            }
            el.hidden = false;
        });
    }

    function wire() {
        var screen = document.querySelector('[data-yc-brand-preview] .yc-phone-screen');

        if (!screen) {
            return;
        }

        var live = {};

        try {
            live = JSON.parse(screen.getAttribute('data-live') || '{}');
        } catch (error) {
            live = {};
        }

        document.querySelectorAll('[data-yc-brand-input]').forEach(function (input) {
            var kind = input.getAttribute('data-yc-brand-input');

            if (kind === 'name') {
                input.addEventListener('input', function () {
                    var name = input.value.trim() || 'Your app';

                    parts('name').forEach(function (el) {
                        el.textContent = name;
                    });
                    parts('icon-empty').forEach(function (el) {
                        el.textContent = name.charAt(0).toUpperCase();
                    });
                });
            }

            if (kind === 'primary' || kind === 'secondary') {
                // The theme variables that hold this colour now (or just the colour itself).
                var follow = live[kind] && Object.keys(live[kind]).length ? live[kind] : {};

                if (!Object.keys(follow).length) {
                    follow['--yc-app-' + kind] = '--yc-app-on-' + kind;
                }

                input.addEventListener('input', function () {
                    Object.keys(follow).forEach(function (variable) {
                        screen.style.setProperty(variable, input.value);

                        if (follow[variable]) {
                            screen.style.setProperty(follow[variable], onColor(input.value));
                        }
                    });
                });
            }

            if (kind === 'logo' || kind === 'icon' || kind === 'splash') {
                input.addEventListener('change', function () {
                    var file = input.files && input.files[0];

                    showImage(kind, file);

                    if (file && kind === 'icon') {
                        parts('icon-empty').forEach(function (el) {
                            el.hidden = true;
                        });
                    }

                    if (file && kind === 'logo') {
                        show('sign-in', false);
                    }

                    if (file && kind === 'splash') {
                        parts('splash-screen').forEach(function (el) {
                            el.hidden = false;
                        });
                        document.querySelectorAll('[data-yc-brand-splash-toggle]').forEach(function (button) {
                            button.hidden = false;
                        });
                        show('icon', false);
                        splash(true);
                    }
                });
            }
        });
    }

    function start() {
        sync();
        wire();

        // Livewire re-renders the phone and its switch (morphing the buttons' state back to Home): bring the
        // buttons back in line with the view on show. sync() only writes what differs, so this settles at once.
        var queued = false;

        new MutationObserver(function () {
            if (queued) {
                return;
            }

            queued = true;
            window.requestAnimationFrame(function () {
                queued = false;
                sync();
            });
        }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-checked', 'aria-pressed'] });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    window.ycBrandingPreview = { show: show, splash: splash, sync: sync };
})();
