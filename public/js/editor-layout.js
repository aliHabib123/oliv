/*
 * The shared editor layout (resources/views/components/editor-layout.blade.php), card 8.5.
 *
 * 1. Fit the phone: the preview column sticks under the top bar, and the phone is scaled so the
 *    whole device is always visible. Variables on <html> (outside every Livewire component, so a
 *    re-render never drops them): --yc-editor-top, --yc-editor-phone-scale, and for a layout that is
 *    the page's main content ([data-yc-editor-lift]) --yc-editor-lift and --yc-editor-form-w, which
 *    move the preview column up level with the page title and narrow the title to the form column.
 *    Recomputed on resize, when the preview column changes size and after each Livewire update.
 * 2. One group open at a time: in the form column ([data-yc-accordion]), opening a collapsible
 *    section, builder item or repeater item closes its siblings; an item just added opens and
 *    closes the others.
 * 3. Linked editing: a form group and the part of the phone it changes share data-yc-part="key".
 *    Focusing a field outlines its part of the phone (and scrolls the phone to it); clicking a part
 *    of the phone opens its group in the form and scrolls to it. A phone part may carry several keys
 *    (space separated) and several parts may share one (card 8.6: every button follows the primary
 *    colour); all of them are outlined. Form markers with data-yc-hover also outline on hover.
 * 4. Small screens (below 1024px): the preview is a sheet. [data-yc-editor-open] (or
 *    ycEditorLayout.open(button)) opens it; the rest of the page is inert while it is open; the
 *    Close button, Esc or a click on the backdrop closes it and focus goes back to the button
 *    that opened it.
 *
 * Plain script, no build step: the portal loads it with a head hook (AdminPanelProvider) and the
 * sign-up pages through partials/yottocode-head.
 */
(function () {
    'use strict';

    if (window.ycEditorLayout) {
        return;
    }

    // The device in CSS px at scale 1 (phone-frame.css: 393 x 852 screen, 12 px bezel).
    var DEVICE_W = 417;
    var DEVICE_H = 876;
    var STATUS_BAR = 54;
    var GAP = 16;
    var MIN_SCALE = 0.4;
    var SHEET_OPEN = 'yc-editor-sheet-open';

    var root = document.documentElement;
    var narrow = window.matchMedia('(max-width: 1023.98px)');

    function column() {
        return document.querySelector('[data-yc-editor-preview]');
    }

    function stickyTop() {
        var bar = document.querySelector('.fi-topbar-ctn');

        if (!bar) {
            return GAP;
        }

        var position = getComputedStyle(bar).position;

        return (position === 'sticky' || position === 'fixed' ? bar.getBoundingClientRect().height : 0) + GAP;
    }

    // Horizontal padding and borders between the phone and the edge of the preview column.
    function horizontalChrome(box, col) {
        var total = 0;

        for (var el = box.parentElement; el; el = el.parentElement) {
            var style = getComputedStyle(el);
            total += parseFloat(style.paddingLeft) + parseFloat(style.paddingRight)
                + parseFloat(style.borderLeftWidth) + parseFloat(style.borderRightWidth);

            if (el === col) {
                break;
            }
        }

        return total;
    }

    function setVar(name, value) {
        if (root.style.getPropertyValue(name) !== value) {
            root.style.setProperty(name, value);
        }
    }

    // ---------- 1. Fit ----------

    function fit() {
        var col = column();
        var top = stickyTop();

        setVar('--yc-editor-top', top + 'px');

        if (!col) {
            return;
        }

        var editor = col.closest('[data-yc-editor]') || col;
        var inner = col.querySelector('.yc-editor-preview-inner') || col;
        var box = col.querySelector('.yc-phone-box');
        var lift = 0;

        // Level with the page title: the title narrows to the form column, the preview column moves up.
        if (editor.hasAttribute('data-yc-editor-lift') && !narrow.matches) {
            var form = editor.querySelector('.yc-editor-form');
            var header = editor.closest('.fi-page-header-main-ctn');
            header = header ? header.querySelector(':scope > .fi-header') : null;

            if (form) {
                setVar('--yc-editor-form-w', Math.round(form.getBoundingClientRect().width) + 'px');
            }

            if (header) {
                lift = Math.max(0, Math.round(editor.getBoundingClientRect().top - header.getBoundingClientRect().top));
            }
        }

        setVar('--yc-editor-lift', lift + 'px');

        if (!box) {
            return;
        }

        // Everything in the column that isn't the phone (the row under it, a label).
        var chrome = inner.getBoundingClientRect().height - box.getBoundingClientRect().height;
        var height;

        if (narrow.matches) {
            // The sheet: the whole window, less its padding.
            height = window.innerHeight - 2 * GAP - chrome;
        } else {
            // Fit where the column starts before the page is scrolled, so the phone is whole on arrival
            // as well as once it sticks under the top bar. A layout that starts low on a long page
            // (below half the window) fits the stuck position instead.
            var start = editor.getBoundingClientRect().top + window.scrollY - lift;
            var from = start < window.innerHeight / 2 ? Math.max(top, start) : top;
            height = window.innerHeight - from - GAP - chrome;
        }

        var width = col.clientWidth - horizontalChrome(box, col);
        var scale = Math.max(MIN_SCALE, Math.min(1, height / DEVICE_H, width / DEVICE_W));
        var current = parseFloat(root.style.getPropertyValue('--yc-editor-phone-scale')) || 0;

        if (Math.abs(current - scale) > 0.002) {
            root.style.setProperty('--yc-editor-phone-scale', scale.toFixed(4));
        }
    }

    var queued = false;

    function queueFit() {
        if (queued) {
            return;
        }

        queued = true;
        window.requestAnimationFrame(function () {
            queued = false;
            fit();
        });
    }

    var observed = new WeakSet();
    var resizeObserver = 'ResizeObserver' in window ? new ResizeObserver(queueFit) : null;

    function observeColumns() {
        if (!resizeObserver) {
            return;
        }

        document.querySelectorAll('[data-yc-editor-preview], [data-yc-editor-preview] .yc-editor-preview-inner, [data-yc-editor] > .yc-editor-form').forEach(function (el) {
            if (!observed.has(el)) {
                observed.add(el);
                resizeObserver.observe(el);
            }
        });
    }

    // ---------- 2. One group open at a time ----------

    var ITEM = '.fi-section.fi-collapsible, .fi-fo-builder-item, .fi-fo-repeater-item';
    var seen = new WeakSet();

    function alpineData(el) {
        return window.Alpine && el._x_dataStack ? window.Alpine.$data(el) : null;
    }

    // The list an item belongs to: a builder or repeater list, or the schema around a section (sections
    // sit in wrapper elements, so they are not direct siblings).
    function group(item) {
        return item.parentElement ? item.parentElement.closest('.fi-fo-builder-items, .fi-fo-repeater-items, .fi-sc') : null;
    }

    function siblings(item) {
        var list = group(item);

        if (!list) {
            return [];
        }

        return Array.prototype.filter.call(list.querySelectorAll(ITEM), function (el) {
            return el !== item && group(el) === list;
        });
    }

    function closeSiblings(item) {
        siblings(item).forEach(function (sibling) {
            var data = alpineData(sibling);

            if (data && data.isCollapsed === false) {
                data.isCollapsed = true;
            }
        });
    }

    function openItem(item) {
        var data = alpineData(item);

        if (data) {
            data.isCollapsed = false;
        }

        closeSiblings(item);
    }

    function markSeen(scope) {
        scope.querySelectorAll('[data-yc-accordion] :is(' + ITEM + ')').forEach(function (item) {
            seen.add(item);
        });
    }

    // ---------- 3. Linked editing ----------

    var highlightStyle = document.createElement('style');
    highlightStyle.setAttribute('data-yc-editor-highlight', '');
    var highlighted = null;

    function escapeKey(key) {
        return window.CSS && CSS.escape ? CSS.escape(key) : key.replace(/["\\]/g, '\\$&');
    }

    // The key of the group a form element is in: the nearest marked ancestor, or the marker inside the
    // nearest collapsible item (a builder item carries its key on a hidden field).
    function partOf(el) {
        for (var node = el; node && !node.matches('[data-yc-accordion]'); node = node.parentElement) {
            if (node.hasAttribute('data-yc-part')) {
                return node.getAttribute('data-yc-part');
            }

            if (node.matches(ITEM)) {
                // A builder that keys its items by item key: data-yc-part-items="prefix" on the builder.
                var keyed = node.matches('.fi-fo-builder-item') ? node.closest('[data-yc-part-items]') : null;

                if (keyed && node.getAttribute('x-sortable-item')) {
                    return keyed.getAttribute('data-yc-part-items') + node.getAttribute('x-sortable-item');
                }

                var markers = node.querySelectorAll('[data-yc-part]');

                for (var i = 0; i < markers.length; i++) {
                    if (markers[i].closest(ITEM) === node) {
                        return markers[i].getAttribute('data-yc-part');
                    }
                }
            }
        }

        return null;
    }

    // The parts of the phone a key changes that are drawn now (a part in a hidden view has no box).
    function phoneParts(key) {
        var col = column();

        if (!col) {
            return [];
        }

        return Array.prototype.filter.call(col.querySelectorAll('[data-yc-part~="' + escapeKey(key) + '"]'), function (part) {
            return part.getClientRects().length > 0;
        });
    }

    function highlight(key) {
        if (key === highlighted) {
            return;
        }

        highlighted = key;
        highlightStyle.textContent = key
            ? '[data-yc-editor-preview] [data-yc-part~="' + escapeKey(key) + '"] { outline-color: var(--yc-blue-strong, #2aabee); }'
            : '';

        if (!highlightStyle.isConnected) {
            document.head.appendChild(highlightStyle);
        }

        var found = key ? phoneParts(key) : [];
        var screen = found.length ? found[0].closest('.yc-phone-screen') : null;

        if (!screen) {
            return;
        }

        // Scroll the phone (not the page) so a part shows under the status bar; not when one already shows.
        var scale = screen.getBoundingClientRect().width / screen.offsetWidth || 1;
        var where = function (part) {
            var offset = (part.getBoundingClientRect().top - screen.getBoundingClientRect().top) / scale;

            return { top: offset, bottom: offset + part.getBoundingClientRect().height / scale };
        };
        var inView = found.some(function (part) {
            var at = where(part);

            return at.top >= STATUS_BAR && at.bottom <= screen.clientHeight;
        });

        if (!inView) {
            screen.scrollTo({ top: Math.max(0, screen.scrollTop + where(found[0]).top - STATUS_BAR - 8), behavior: 'smooth' });
        }
    }

    // ---------- Hover: form markers with data-yc-hover outline their parts while the pointer is on them ----------

    var hovered = null;
    // The part of the group opened last (a click on a section's row): outlined when nothing else is.
    var lastOpened = null;

    function focusedPart() {
        var active = document.activeElement;

        return active instanceof Element && active.closest('[data-yc-editor] .yc-editor-form') ? partOf(active) : null;
    }

    document.addEventListener('mouseover', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        var marker = target ? target.closest('[data-yc-editor] .yc-editor-form [data-yc-hover][data-yc-part]') : null;
        var key = marker ? marker.getAttribute('data-yc-part') : null;

        if (key === hovered) {
            return;
        }

        hovered = key;
        highlight(key || focusedPart() || lastOpened);
    });

    // The form group for a key: the marked element, then the collapsible item it is or holds.
    function formItem(key) {
        var form = document.querySelector('[data-yc-editor] .yc-editor-form');
        var marker = form ? form.querySelector('[data-yc-part="' + escapeKey(key) + '"]') : null;

        if (!marker && form) {
            form.querySelectorAll('[data-yc-part-items]').forEach(function (builder) {
                var prefix = builder.getAttribute('data-yc-part-items');

                if (!marker && key.indexOf(prefix) === 0) {
                    marker = builder.querySelector('.fi-fo-builder-item[x-sortable-item="' + escapeKey(key.slice(prefix.length)) + '"]');
                }
            });
        }

        if (!marker) {
            return null;
        }

        return marker.matches(ITEM) ? marker : (marker.querySelector(ITEM) || marker.closest(ITEM) || marker);
    }

    function openPart(keys) {
        // A part with several keys opens the first group found.
        var key = null;
        var target = null;

        String(keys).split(/\s+/).some(function (candidate) {
            target = candidate ? formItem(candidate) : null;
            key = candidate;

            return target !== null;
        });

        if (!target) {
            return;
        }

        // Open the group and every group around it, one open per list.
        for (var item = target.matches(ITEM) ? target : target.closest(ITEM); item; item = item.parentElement ? item.parentElement.closest(ITEM) : null) {
            openItem(item);
        }

        lastOpened = key;
        highlight(key);

        window.setTimeout(function () {
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 60);
    }

    document.addEventListener('focusin', function (event) {
        var form = event.target instanceof Element ? event.target.closest('[data-yc-editor] .yc-editor-form') : null;

        if (form) {
            highlight(partOf(event.target));
        }
    });

    // Card 8.8: a section added from the gallery (HomeScreen::addSection()) opens in place, comes into view
    // and the phone scrolls to it, once Livewire has drawn it.
    window.addEventListener('yc-section-added', function (event) {
        var key = event.detail && event.detail.key;

        window.setTimeout(function () {
            var item = key ? document.querySelector('[data-yc-editor] .fi-fo-builder-item[x-sortable-item="' + escapeKey(key) + '"]') : null;

            if (!item) {
                return;
            }

            openItem(item);
            highlight(partOf(item));
            item.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 150);
    });

    // ---------- 4. Preview sheet on small screens ----------

    var opener = null;
    var madeInert = [];

    // While the sheet is open everything else on the page is inert (no focus, no clicks, hidden from
    // screen readers): the other children of each element on the way from the sheet up to <body>.
    function inertOutside(col) {
        for (var el = col; el && el !== document.body; el = el.parentElement) {
            Array.prototype.forEach.call(el.parentElement ? el.parentElement.children : [], function (sibling) {
                if (sibling !== el && !sibling.hasAttribute('inert') && !/^(SCRIPT|STYLE|LINK|TEMPLATE)$/.test(sibling.tagName)) {
                    sibling.setAttribute('inert', '');
                    madeInert.push(sibling);
                }
            });
        }
    }

    function restoreInert() {
        madeInert.forEach(function (el) {
            el.removeAttribute('inert');
        });
        madeInert = [];
    }

    function sheetOpen() {
        return root.classList.contains(SHEET_OPEN);
    }

    function open(button) {
        var col = column();

        if (!col) {
            return;
        }

        opener = button || document.activeElement;
        root.classList.add(SHEET_OPEN);
        col.setAttribute('role', 'dialog');
        col.setAttribute('aria-modal', 'true');
        inertOutside(col);
        queueFit();

        var close = col.querySelector('[data-yc-editor-close]');

        if (close) {
            window.setTimeout(function () {
                close.focus();
            }, 20);
        }
    }

    function close() {
        var col = column();

        root.classList.remove(SHEET_OPEN);
        restoreInert();

        if (col) {
            col.removeAttribute('role');
            col.removeAttribute('aria-modal');
        }

        if (opener && opener.isConnected) {
            opener.focus();
        }

        opener = null;
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && sheetOpen()) {
            event.preventDefault();
            close();
        }
    });

    // Leaving the small-screen layout closes the sheet.
    if (narrow.addEventListener) {
        narrow.addEventListener('change', function () {
            if (!narrow.matches && sheetOpen()) {
                close();
            }

            queueFit();
        });
    }

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;

        if (!target) {
            return;
        }

        if (target.closest('[data-yc-editor-open]')) {
            open(target.closest('[data-yc-editor-open]'));

            return;
        }

        if (target.closest('[data-yc-editor-close]')) {
            close();

            return;
        }

        var col = target.closest('[data-yc-editor-preview]');

        if (!col) {
            return;
        }

        // The sheet's backdrop: around the phone, not on it.
        if (sheetOpen() && (target === col || target.classList.contains('yc-editor-preview-inner'))) {
            close();

            return;
        }

        // A part of the phone: open its fields (the phone's own buttons, like Next, keep their job).
        var part = target.closest('[data-yc-part]');

        if (part && !target.closest('button, a, input, select, textarea, .yc-phone-inert')) {
            if (sheetOpen()) {
                close();
            }

            openPart(part.getAttribute('data-yc-part'));
        }
    });

    // One group open at a time (capture: builder headers stop the click from bubbling, x-on:click.stop).
    // Card 8.8 / 8.17 QA: opening a section's row also outlines that section on the phone and scrolls the
    // phone to it, replacing the outline of a field focused before.
    document.addEventListener('click', function (event) {
        var item = event.target instanceof Element ? event.target.closest(ITEM) : null;

        if (!item || !item.closest('[data-yc-accordion]')) {
            return;
        }

        var header = event.target.closest('.fi-fo-builder-item-header');
        var row = header && header.closest(ITEM) === item ? item : null;

        // After Alpine has toggled the item (its own handler runs after this capture listener).
        window.setTimeout(function () {
            var data = alpineData(item);

            if (data && data.isCollapsed === false) {
                closeSiblings(item);
            }
        }, 0);

        if (row) {
            window.setTimeout(function () {
                var data = alpineData(row);

                if (data && data.isCollapsed === false) {
                    lastOpened = partOf(row);
                    highlight(lastOpened);
                }
            }, 80);
        }
    }, true);

    var mutationObserver = new MutationObserver(function (mutations) {
        var added = [];

        mutations.forEach(function (mutation) {
            mutation.addedNodes.forEach(function (node) {
                if (!(node instanceof Element)) {
                    return;
                }

                if (node.matches(ITEM) && node.closest('[data-yc-accordion]') && !seen.has(node)) {
                    // A new item in a list that already had items: the client just added it.
                    if (siblings(node).some(function (sibling) { return seen.has(sibling); })) {
                        added.push(node);
                    }
                }

                if (node.querySelector) {
                    markSeen(node);
                }
            });
        });

        added.forEach(function (item) {
            seen.add(item);
            window.setTimeout(function () {
                openItem(item);
            }, 50);
        });

        observeColumns();
        queueFit();
    });

    function start() {
        markSeen(document);
        observeColumns();
        fit();
        mutationObserver.observe(document.body, { childList: true, subtree: true });
    }

    window.addEventListener('resize', queueFit);
    document.addEventListener('livewire:navigated', queueFit);
    window.addEventListener('load', queueFit);
    // Web fonts change the height of the rows around the phone.
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(queueFit);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    window.ycEditorLayout = { fit: fit, open: open, close: close, highlight: highlight, openPart: openPart };
})();
