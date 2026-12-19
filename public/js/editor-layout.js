/*
 * The shared editor layout (resources/views/components/editor-layout.blade.php), card 8.5.
 *
 * 1. Fit the phone: the preview column sticks under the top bar, and the phone is scaled so the
 *    whole device is always visible: --yc-editor-top and --yc-editor-phone-scale on <html>
 *    (outside every Livewire component, so a re-render never drops them). Recomputed on resize,
 *    when the preview column changes size and after each Livewire update.
 * 2. One group open at a time: in the form column ([data-yc-accordion]), opening a collapsible
 *    section, builder item or repeater item closes its siblings; an item just added opens and
 *    closes the others.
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
    var GAP = 16;
    var MIN_SCALE = 0.4;

    var root = document.documentElement;

    function stickyTop() {
        var bar = document.querySelector('.fi-topbar-ctn');

        if (!bar) {
            return GAP;
        }

        var position = getComputedStyle(bar).position;

        return (position === 'sticky' || position === 'fixed' ? bar.getBoundingClientRect().height : 0) + GAP;
    }

    // Horizontal padding and borders between the phone and the preview column.
    function horizontalChrome(box, column) {
        var total = 0;

        for (var el = box.parentElement; el && el !== column; el = el.parentElement) {
            var style = getComputedStyle(el);
            total += parseFloat(style.paddingLeft) + parseFloat(style.paddingRight)
                + parseFloat(style.borderLeftWidth) + parseFloat(style.borderRightWidth);
        }

        return total;
    }

    function fit() {
        var column = document.querySelector('[data-yc-editor-preview]');
        var top = stickyTop();

        root.style.setProperty('--yc-editor-top', top + 'px');

        if (!column) {
            return;
        }

        var box = column.querySelector('.yc-phone-box');

        if (!box) {
            return;
        }

        // Everything in the column that isn't the phone (toolbar, "Preview at", card padding).
        var chrome = column.getBoundingClientRect().height - box.getBoundingClientRect().height;
        // Fit where the column starts before the page is scrolled (under the page title), so the phone is
        // whole on arrival as well as once it sticks under the top bar. A layout that starts low on a long
        // page (below half the window) fits the stuck position instead.
        var editor = column.closest('[data-yc-editor]') || column;
        var start = editor.getBoundingClientRect().top + window.scrollY;
        var from = start < window.innerHeight / 2 ? Math.max(top, start) : top;
        var height = window.innerHeight - from - GAP - chrome;
        var width = column.clientWidth - horizontalChrome(box, column);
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

        document.querySelectorAll('[data-yc-editor-preview]').forEach(function (column) {
            if (!observed.has(column)) {
                observed.add(column);
                resizeObserver.observe(column);
            }
        });
    }

    // ---------- One group open at a time ----------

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

    function markSeen(scope) {
        scope.querySelectorAll('[data-yc-accordion] :is(' + ITEM + ')').forEach(function (item) {
            seen.add(item);
        });
    }

    document.addEventListener('click', function (event) {
        var item = event.target instanceof Element ? event.target.closest(ITEM) : null;

        if (!item || !item.closest('[data-yc-accordion]')) {
            return;
        }

        // After Alpine has toggled the item (its own handler runs after this capture listener).
        window.setTimeout(function () {
            var data = alpineData(item);

            if (data && data.isCollapsed === false) {
                closeSiblings(item);
            }
        }, 0);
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
                var data = alpineData(item);

                if (data) {
                    data.isCollapsed = false;
                }

                closeSiblings(item);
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
    // Web fonts change the toolbar height.
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(queueFit);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    window.ycEditorLayout = { fit: fit };
})();
