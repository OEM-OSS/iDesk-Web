/**
 * iDesk front-end helpers. Plain script, no build step.
 */
(function () {
    'use strict';

    /**
     * Copy text to the clipboard and confirm it on the button.
     *
     * navigator.clipboard only exists in a secure context — HTTPS or
     * localhost — so on a plain-HTTP LAN install, which is a documented way to
     * run this, calling it directly throws and the button silently does
     * nothing. The execCommand path is deprecated but works on any origin, so
     * it covers exactly the case the modern API refuses.
     */
    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve, reject) {
            var field = document.createElement('textarea');
            field.value = text;
            // Off-screen rather than hidden: execCommand needs a real
            // selection, and display:none cannot hold one.
            field.setAttribute('readonly', '');
            field.style.position = 'fixed';
            field.style.top = '-1000px';
            field.style.opacity = '0';
            document.body.appendChild(field);

            try {
                field.select();
                field.setSelectionRange(0, field.value.length);
                document.execCommand('copy') ? resolve() : reject(new Error('Copy was refused'));
            } catch (error) {
                reject(error);
            } finally {
                document.body.removeChild(field);
            }
        });
    }

    /**
     * Copy `text`, then say so on `button` for a moment.
     *
     * Silent success is its own problem: without feedback nobody knows whether
     * the click registered, and they click again.
     */
    window.rdCopy = function (text, button) {
        copyText(text).then(
            function () { flash(button, 'ri-check-line', 'Copied'); },
            function () { flash(button, 'ri-error-warning-line', 'Press Ctrl+C to copy'); }
        );
    };

    /** Copy the value of the input immediately before the button. */
    window.rdCopyPrevious = function (button) {
        window.rdCopy(button.previousElementSibling.value, button);
    };

    // Modal focus traps must keep the HTTP fallback selection inside the dialog.
    window.rdCopyTarget = async function (button) {
        var field = document.getElementById(button.dataset.copyTarget);
        if (!field || !field.matches('input[readonly], textarea[readonly]') ||
            field.closest('.modal') !== button.closest('.modal') || !field.value) {
            return;
        }

        try {
            if (window.isSecureContext && navigator.clipboard) {
                await navigator.clipboard.writeText(field.value);
            } else {
                field.focus({ preventScroll: true });
                field.select();
                field.setSelectionRange(0, field.value.length);
                if (!document.execCommand('copy')) {
                    throw new Error('Copy was refused');
                }
                field.setSelectionRange(0, 0);
                button.focus({ preventScroll: true });
            }
            flash(button, 'ri-check-line', button.dataset.copySuccess);
        } catch (error) {
            field.focus({ preventScroll: true });
            field.select();
            flash(button, 'ri-error-warning-line', button.dataset.copyFailure);
        }
    };

    var feedback = new WeakMap();

    function flash(button, icon, label) {
        if (!button) {
            return;
        }

        var mark = button.querySelector('i');
        var caption = button.querySelector('span[aria-live]');
        var original = feedback.get(button) || {
            icon: mark && mark.className,
            caption: caption && caption.textContent,
            title: button.getAttribute('title'),
            aria: button.getAttribute('aria-label')
        };
        window.clearTimeout(original.timer);
        if (caption) {
            caption.textContent = label;
        }

        button.setAttribute('aria-label', label);
        button.setAttribute('title', label);

        if (mark) {
            mark.className = icon + (original.icon.includes('me-1') ? ' me-1' : '');
        }

        original.timer = window.setTimeout(function () {
            if (original.aria === null) button.removeAttribute('aria-label');
            else button.setAttribute('aria-label', original.aria);
            if (original.title === null) button.removeAttribute('title');
            else button.setAttribute('title', original.title);
            if (mark) mark.className = original.icon;
            if (caption) caption.textContent = original.caption;
            feedback.delete(button);
        }, 1800);
        feedback.set(button, original);
    }
})();
