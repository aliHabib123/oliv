/*
 * Sign-up step previews (card 6.11): keeps the phone preview in step with the form beside it.
 * The page draws the preview on the server; this only moves what the client just changed.
 * [data-wizard-preview] is the phone screen, [data-wizard-form] the form, [data-wz="..."] the parts to update.
 */
(function () {
    'use strict';

    var screen = document.querySelector('[data-wizard-preview]');
    var form = document.querySelector('[data-wizard-form]');

    if (!screen || !form) {
        return;
    }

    var part = function (name) { return screen.querySelector('[data-wz="' + name + '"]'); };
    var field = function (name) { return form.elements[name]; };

    // Black or white text for a background, like ThemeBranding::onColor().
    function onColor(hex) {
        var channels = [1, 3, 5].map(function (i) {
            var c = parseInt(hex.substr(i, 2), 16) / 255;
            return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
        });
        var l = 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
        return 1.05 / (l + 0.05) >= (l + 0.05) / 0.05 ? '#FFFFFF' : '#000000';
    }

    var branding = {
        init: function () {
            var live = JSON.parse(screen.dataset.live || '{}');
            var name = part('name');
            var logo = part('logo');

            field('app_name').addEventListener('input', function () {
                name.textContent = this.value.trim() || 'Your app';
            });

            [['primary_color', 'primary'], ['secondary_color', 'secondary']].forEach(function (pair) {
                var input = field(pair[0]);
                var follow = live[pair[1]] || {};

                if (!Object.keys(follow).length) {
                    follow['--yc-app-' + pair[1]] = '--yc-app-on-' + pair[1];
                }

                input.addEventListener('input', function () {
                    Object.keys(follow).forEach(function (variable) {
                        screen.style.setProperty(variable, input.value);
                        if (follow[variable]) {
                            screen.style.setProperty(follow[variable], onColor(input.value));
                        }
                    });
                });
            });

            field('logo').addEventListener('change', function () {
                if (!this.files || !this.files[0]) {
                    return;
                }
                logo.src = URL.createObjectURL(this.files[0]);
                logo.hidden = false;
            });
        },
    };

    var categories = {
        init: function () {
            var tabs = part('tabs');
            var tiles = part('tiles');
            var empty = part('empty');
            var list = form.querySelector('[data-wz-list]');

            // A store without collections has no list to follow.
            if (!list) {
                return;
            }

            function items() { return Array.prototype.slice.call(list.querySelectorAll('[data-wz-item]')); }

            function draw() {
                var chosen = items().filter(function (row) { return row.querySelector('input[type=checkbox]').checked; });

                tabs.textContent = '';
                tiles.textContent = '';

                chosen.forEach(function (row, index) {
                    var tab = document.createElement('span');
                    tab.className = 'yc-app-tab yc-app-label' + (index === 0 ? ' yc-app-tab-on' : '');
                    tab.dataset.id = row.dataset.id;
                    tab.textContent = row.dataset.title;
                    tabs.appendChild(tab);

                    var tile = document.createElement('div');
                    tile.className = 'yc-app-tile yc-app-tile-category';
                    tile.dataset.id = row.dataset.id;
                    var media = document.createElement('div');
                    media.className = 'yc-app-media yc-app-ratio-tile';
                    if (row.dataset.image) {
                        var img = document.createElement('img');
                        img.src = row.dataset.image;
                        img.alt = '';
                        media.appendChild(img);
                    }
                    var over = document.createElement('div');
                    over.className = 'yc-app-tile-over';
                    var title = document.createElement('span');
                    title.className = 'yc-app-headline';
                    title.textContent = row.dataset.title;
                    var shop = document.createElement('span');
                    shop.className = 'yc-app-label yc-app-shop';
                    shop.textContent = 'Shop';
                    over.appendChild(title);
                    over.appendChild(shop);
                    media.appendChild(over);
                    tile.appendChild(media);
                    tiles.appendChild(tile);
                });

                empty.hidden = chosen.length > 0;
            }

            // The arrows need this script, so they only show once it runs.
            list.querySelectorAll('[data-wz-controls]').forEach(function (controls) {
                controls.hidden = false;
                controls.classList.add('flex');
            });

            list.addEventListener('change', draw);

            // Moving a row moves its tick box with it, so the order that is saved is the order on the page.
            list.addEventListener('click', function (event) {
                var button = event.target.closest('[data-wz-move]');
                if (!button) {
                    return;
                }
                event.preventDefault();
                var row = button.closest('[data-wz-item]');
                if (button.dataset.wzMove === 'up' && row.previousElementSibling) {
                    list.insertBefore(row, row.previousElementSibling);
                } else if (button.dataset.wzMove === 'down' && row.nextElementSibling) {
                    list.insertBefore(row.nextElementSibling, row);
                }
                button.focus();
                draw();
            });
        },
    };

    var storeInfo = {
        init: function () {
            function show(element, visible) { element.hidden = !visible; }
            function value(name) { return (field(name) ? field(name).value : '').trim(); }
            function row(name) { return screen.querySelector('[data-wz-row="' + name + '"]'); }

            function draw() {
                ['shipping_policy', 'return_policy', 'privacy_policy'].forEach(function (key) {
                    show(row(key), value('static_pages[' + key + ']') !== '');
                });
                show(row('about'), value('static_pages[about_us]') !== '');

                var anySocial = false;
                ['facebook', 'instagram', 'twitter', 'tiktok'].forEach(function (key) {
                    var on = value('social_media[' + key + ']') !== '';
                    anySocial = anySocial || on;
                    show(screen.querySelector('[data-wz-social="' + key + '"]'), on);
                });
                show(row('social'), anySocial);

                var anyContact = false;
                ['email', 'phone', 'address'].forEach(function (key) {
                    var text = value('contact[' + key + ']');
                    var line = screen.querySelector('[data-wz-contact="' + key + '"]');
                    line.textContent = text;
                    show(line, text !== '');
                    anyContact = anyContact || text !== '';
                });
                show(row('contact'), anyContact);
            }

            form.addEventListener('input', draw);
        },
    };

    ({ branding: branding, categories: categories, 'store-info': storeInfo })[screen.dataset.wizardPreview].init();
})();
