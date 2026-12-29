/**
 * iDesk console shell: sidebar, theme toggle, fullscreen, password
 * reveal and Bootstrap tooltips. Plain script, no jQuery, no build step.
 * Needs bootstrap.bundle.min.js loaded first.
 *
 * Sidebar states live on <html data-rd-sidebar="...">:
 *   expanded   full-width sidebar (wide screens)
 *   condensed  icon rail; labels fly out on hover (768-1140px, or toggled)
 *   offcanvas  hidden off-screen; the menu button slides it in over a
 *              backdrop (phones, below 768px)
 * Only manual choices above 1140px persist. Smaller screens always start
 * from their viewport default (see theme-init.js).
 */
(function () {
    'use strict';

    var html = document.documentElement;
    var OPEN = 'rd-sidebar-open';
    var scroller;
    var flyout = null;
    var wideChoice;

    function widthState() {
        var w = window.innerWidth;
        if (w <= 1140) {
            return w < 768 ? 'offcanvas' : 'condensed';
        }
        if (!wideChoice) {
            try {
                wideChoice = window.localStorage.getItem('rd-sidebar') || 'expanded';
            } catch (e) {
                // Keep manual choices in memory if storage is disabled.
                wideChoice = 'expanded';
            }
        }
        return wideChoice === 'condensed' ? 'condensed' : 'expanded';
    }

    function setSidebar(state, open) {
        closeFlyout();
        var drawer = state === 'offcanvas' && !!open;
        if (drawer !== html.classList.contains(OPEN)) {
            html.classList.toggle(OPEN, drawer);
            // Keep keyboard navigation inside the drawer, too.
            document.querySelectorAll('.rd-app > .rd-topbar, .rd-app > .rd-main').forEach(function (el) {
                if (drawer) {
                    el.setAttribute('inert', '');
                } else {
                    el.removeAttribute('inert');
                }
            });
        }
        if (html.getAttribute('data-rd-sidebar') !== state) {
            html.setAttribute('data-rd-sidebar', state);
            revealCurrent();
        }
        var toggle = document.querySelector('[data-rd-toggle="sidebar"]');
        if (toggle) {
            toggle.setAttribute('aria-expanded', String(state === 'expanded' || drawer));
        }
        var logs = document.querySelector('[aria-controls="sidebarLogs"]');
        if (logs) {
            // The flyout owns this same submenu on the rail. Preserve the
            // Bootstrap collapse state for the next expanded view.
            if (state === 'condensed') {
                logs.removeAttribute('data-bs-toggle');
            } else {
                logs.setAttribute('data-bs-toggle', 'collapse');
            }
            var expanded = state !== 'condensed' && document.getElementById('sidebarLogs').classList.contains('show');
            logs.setAttribute('aria-expanded', String(expanded));
        }
    }

    function revealCurrent() {
        var current = scroller.querySelector('.rd-current .show .rd-current > a');
        if (!current || !current.offsetHeight) {
            current = scroller.querySelector('.rd-current > .rd-nav-link');
        }
        if (current) {
            var y = current.getBoundingClientRect().top - scroller.getBoundingClientRect().top;
            if (y < 0 || y + current.offsetHeight > scroller.clientHeight) {
                scroller.scrollTop += y - scroller.clientHeight / 2;
            }
        }
    }

    // Fixed descendants escape the scroll clip. Anchor only the open item,
    // placing its submenu on the side with more vertical space.
    function positionFlyout() {
        if (!flyout) {
            return;
        }
        var rect = flyout.firstElementChild.getBoundingClientRect();
        var height = window.innerHeight;
        if (rect.bottom <= scroller.getBoundingClientRect().top || rect.top >= height) {
            closeFlyout();
            return;
        }
        var y = Math.max(0, Math.min(rect.top, height - rect.height));
        flyout.style.setProperty('--rd-flyout-y', y + 'px');
        flyout.classList.toggle('rd-flyout-up', y + rect.height / 2 > height / 2);
    }

    function closeFlyout() {
        if (!flyout) {
            return;
        }
        if (flyout.firstElementChild.hasAttribute('aria-controls')) {
            flyout.firstElementChild.setAttribute('aria-expanded', 'false');
        }
        flyout.classList.remove('rd-flyout', 'rd-flyout-up');
        flyout.style.removeProperty('--rd-flyout-y');
        flyout = null;
    }

    function bindFlyout(item) {
        var link = item.querySelector('.rd-nav-link');
        function show(event) {
            if (html.getAttribute('data-rd-sidebar') !== 'condensed' || flyout === item) {
                return;
            }
            if (event.type === 'mouseenter' && flyout && flyout.querySelector('.rd-nav-sub :focus')) {
                return;
            }
            closeFlyout();
            flyout = item;
            item.classList.add('rd-flyout');
            if (link.hasAttribute('aria-controls')) {
                link.setAttribute('aria-expanded', 'true');
            }
            positionFlyout();
        }
        function leave(event) {
            if (event.type === 'mouseleave' && item.querySelector('.rd-nav-sub :focus')) {
                return;
            }
            if (flyout === item && !item.contains(event.relatedTarget)) {
                closeFlyout();
            }
        }
        item.addEventListener('mouseenter', show);
        item.addEventListener('focusin', show);
        item.addEventListener('mouseleave', leave);
        item.addEventListener('focusout', leave);
        if (link.hasAttribute('aria-controls')) {
            link.addEventListener('click', function (event) {
                if (html.getAttribute('data-rd-sidebar') === 'condensed') {
                    event.preventDefault();
                    show(event);
                }
            });
        }
    }

    function closeOffcanvas() {
        if (html.classList.contains(OPEN)) {
            setSidebar('offcanvas');
            document.querySelector('[data-rd-toggle="sidebar"]').focus();
        }
    }

    function onMenuButton() {
        var state = html.getAttribute('data-rd-sidebar');
        if (state === 'offcanvas') {
            if (html.classList.contains(OPEN)) {
                closeOffcanvas();
            } else {
                setSidebar(state, true);
                document.querySelector('.rd-sidebar-close').focus();
            }
            return;
        }
        var next = state === 'condensed' ? 'expanded' : 'condensed';
        if (window.innerWidth > 1140) {
            wideChoice = next;
            try {
                window.localStorage.setItem('rd-sidebar', next);
            } catch (e) {
                // The current page can still switch.
            }
        }
        setSidebar(next);
    }

    // --- Theme ------------------------------------------------------------

    // The choice is saved on the account (POST /account/theme), so it holds in
    // every tab and browser (issue #94), and in localStorage for the sign-in
    // page. "system" follows the browser's colour scheme until the user picks.
    var systemLight = window.matchMedia ? window.matchMedia('(prefers-color-scheme: light)') : null;

    function resolveTheme(pref) {
        if (pref === 'system') {
            return systemLight && systemLight.matches ? 'light' : 'dark';
        }
        return pref === 'light' ? 'light' : 'dark';
    }

    function paintTheme(pref) {
        var theme = resolveTheme(pref);
        if (html.getAttribute('data-bs-theme') !== theme) {
            html.setAttribute('data-bs-theme', theme);
        }
    }

    function applyTheme(pref) {
        paintTheme(pref);
        if (html.getAttribute('data-rd-theme-pref') === pref) {
            return;
        }
        html.setAttribute('data-rd-theme-pref', pref);
        try {
            window.localStorage.setItem('rd-theme', pref);
        } catch (e) {
            // Storage blocked: the account still keeps the choice.
        }
    }

    function saveTheme(pref) {
        var token = document.querySelector('meta[name="csrf-token"]');
        if (!token || !window.fetch) {
            return;
        }
        window.fetch('/account/theme', {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token.getAttribute('content'),
            },
            body: JSON.stringify({ theme: pref }),
        }).catch(function () {
            // Offline or signed out: this page still switched.
        });
    }

    function toggleTheme() {
        var next = html.getAttribute('data-bs-theme') === 'light' ? 'dark' : 'light';
        applyTheme(next);
        // On My Account, use the same Livewire binding as the radio group.
        // One change, one writer, even when the current preference is system.
        var radio = document.getElementById('theme-' + next);
        if (radio && window.Livewire && radio.getAttribute('wire:model.live') === 'theme') {
            radio.click();
        } else {
            saveTheme(next);
        }
    }

    document.addEventListener('change', function (event) {
        var radio = event.target;
        if (radio.checked && radio.getAttribute('wire:model.live') === 'theme' &&
            radio.id === 'theme-' + radio.value) {
            applyTheme(radio.value);
        }
    });

    if (systemLight && systemLight.addEventListener) {
        systemLight.addEventListener('change', function () {
            if (html.getAttribute('data-rd-theme-pref') === 'system') {
                paintTheme('system');
            }
        });
    }

    // My Account saves the choice through Livewire and announces it here.
    window.addEventListener('rd-theme', function (event) {
        var pref = event.detail && event.detail.theme;
        if (pref === 'dark' || pref === 'light' || pref === 'system') {
            applyTheme(pref);
        }
    });

    // --- Fullscreen -------------------------------------------------------

    function toggleFullscreen(event) {
        event.preventDefault();
        var doc = document;
        var root = doc.documentElement;
        if (!doc.fullscreenElement && !doc.webkitFullscreenElement) {
            var enter = root.requestFullscreen || root.webkitRequestFullscreen;
            if (enter) {
                enter.call(root);
            }
        } else {
            var exit = doc.exitFullscreen || doc.webkitExitFullscreen;
            if (exit) {
                exit.call(doc);
            }
        }
    }

    function syncFullscreenClass() {
        var on = !!(document.fullscreenElement || document.webkitFullscreenElement);
        html.classList.toggle('rd-is-fullscreen', on);
    }

    // --- Password reveal ---------------------------------------------------
    // Markup: an .input-group holding the <input> and a sibling
    // <div data-password="false"> with an eye icon inside.

    function togglePassword(button) {
        var input = button.parentElement && button.parentElement.querySelector('input');
        if (!input) {
            return;
        }
        var reveal = button.getAttribute('data-password') !== 'true';
        input.type = reveal ? 'text' : 'password';
        button.setAttribute('data-password', reveal ? 'true' : 'false');
        button.classList.toggle('show-password', reveal);
    }

    // --- Wire up -----------------------------------------------------------

    function init() {
        document.querySelectorAll('[data-rd-toggle="sidebar"]').forEach(function (el) {
            el.addEventListener('click', onMenuButton);
        });
        document.querySelectorAll('[data-rd-dismiss="sidebar"]').forEach(function (el) {
            el.addEventListener('click', closeOffcanvas);
        });
        document.querySelectorAll('[data-rd-toggle="theme"]').forEach(function (el) {
            el.addEventListener('click', toggleTheme);
        });
        document.querySelectorAll('[data-rd-toggle="fullscreen"]').forEach(function (el) {
            el.addEventListener('click', toggleFullscreen);
        });
        document.addEventListener('fullscreenchange', syncFullscreenClass);
        document.addEventListener('webkitfullscreenchange', syncFullscreenClass);

        document.querySelectorAll('[data-password]').forEach(function (el) {
            el.addEventListener('click', function () { togglePassword(el); });
        });

        if (window.bootstrap) {
            document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
                window.bootstrap.Tooltip.getOrCreateInstance(el);
            });
            document.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) {
                window.bootstrap.Popover.getOrCreateInstance(el);
            });
        }

        scroller = document.querySelector('.rd-sidebar-scroll');
        if (!scroller) {
            return;
        }
        scroller.querySelectorAll('.rd-nav-item').forEach(bindFlyout);
        scroller.addEventListener('scroll', positionFlyout);
        setSidebar(widthState());
        revealCurrent();

        document.addEventListener('show.bs.modal', closeOffcanvas);
        document.addEventListener('click', function (event) {
            if (flyout && !flyout.contains(event.target)) {
                closeFlyout();
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                if (flyout && flyout.contains(document.activeElement)) {
                    flyout.firstElementChild.focus();
                }
                closeFlyout();
                closeOffcanvas();
            }
        });

        var lastWidth = window.innerWidth;
        window.addEventListener('resize', function () {
            // Phones fire resize when the URL bar hides; only a width change
            // means the layout should be re-derived.
            if (window.innerWidth !== lastWidth) {
                lastWidth = window.innerWidth;
                var state = widthState();
                if (state !== html.getAttribute('data-rd-sidebar')) {
                    setSidebar(state);
                    return;
                }
            }
            positionFlyout();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
