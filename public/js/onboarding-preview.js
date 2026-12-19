/*
 * Sign-up step previews (card 6.11): keeps the phone preview in step with the form beside it.
 * The Branding step has its own phone, shared with the Branding page (card 8.6, branding-preview.js).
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

    var categories = {
        init: function () {
            // Card 8.7: the Home header's tabs (shared with the Branding phone), shown only for a Home screen per
            // top-level category; the first tab carries the selected-tab colour's linked-editing key, if any.
            var tabs = screen.querySelector('[data-yc-home-tabs]');
            var firstTab = tabs.querySelector('.yc-brand-category-tab-on');
            var selectedPart = firstTab ? firstTab.getAttribute('data-yc-part') : null;
            var tiles = part('tiles');
            // The tile's "Shop" word, in the client's language as the page drew it.
            var shopWord = tiles.dataset.shop || 'Shop';
            var empty = part('empty');
            var list = form.querySelector('[data-wz-list]');

            // A store without collections has no list to follow.
            if (!list) {
                return;
            }

            function items() { return Array.prototype.slice.call(list.querySelectorAll('[data-wz-item]')); }

            function layout() {
                var picked = form.querySelector('input[name="home_layout_mode"]:checked');
                return picked ? picked.value : 'single';
            }

            function draw() {
                var chosen = items().filter(function (row) { return row.querySelector('input[type=checkbox]').checked; });

                tabs.textContent = '';
                tiles.textContent = '';
                tabs.hidden = layout() !== 'per_category' || chosen.length === 0;

                chosen.forEach(function (row, index) {
                    var tab = document.createElement('span');
                    tab.className = 'yc-brand-category-tab' + (index === 0 ? ' yc-brand-category-tab-on' : '');
                    tab.dataset.id = row.dataset.id;
                    if (index === 0 && selectedPart) {
                        tab.setAttribute('data-yc-part', selectedPart);
                    }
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
                    shop.textContent = shopWord;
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

            // The Home layout question: the tabs show or hide as the client answers.
            form.querySelectorAll('input[name="home_layout_mode"]').forEach(function (radio) {
                radio.addEventListener('change', draw);
            });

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

    ({ categories: categories, 'store-info': storeInfo })[screen.dataset.wizardPreview].init();
})();
