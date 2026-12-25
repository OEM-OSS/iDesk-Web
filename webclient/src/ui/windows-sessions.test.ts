// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { setCatalog } from '../i18n';
import { showWindowsSessions, watchFirstFrame, type WindowsOffer } from './windows-sessions';

const offer: WindowsOffer = {
  t: 'windowsSessions', currentSid: 8,
  sessions: [{ sid: 0, name: '<img src=x>' }, { sid: 8, name: 'RDP: Operator (running)' }],
};

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
  document.body.replaceChildren();
  setCatalog(undefined);
  vi.useRealTimers();
});

describe('Windows desktop picker', () => {
  it('preselects the advertised current SID, escapes names and needs confirmation', () => {
    setCatalog({ windows_session_running: '运行中' });
    const select = vi.fn();
    const dismiss = showWindowsSessions(document.body, offer, false, select, vi.fn());
    const dialog = document.querySelector('dialog')!;
    expect(dialog.querySelector('img')).toBeNull();
    expect(dialog.textContent).toContain('<img src=x>');
    expect(dialog.textContent).toContain('运行中');
    expect(dialog.textContent).not.toContain('(running)');
    expect(dialog.querySelector<HTMLInputElement>('input:checked')?.value).toBe('8');
    expect(select).not.toHaveBeenCalled();
    const form = dialog.querySelector('form')!;
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    expect(select).toHaveBeenCalledExactlyOnceWith(8);
    dismiss();
    expect(document.querySelector('dialog')).toBeNull();
  });

  it('honours a manual choice including SID zero, and supports cancelling', () => {
    const select = vi.fn();
    const cancel = vi.fn();
    const dismiss = showWindowsSessions(document.body, offer, true, select, cancel);
    const dialog = document.querySelector('dialog')!;
    expect(dialog.textContent).toContain('Could not switch');
    dialog.dispatchEvent(new Event('cancel', { cancelable: true }));
    expect(cancel).toHaveBeenCalledOnce();
    expect(select).not.toHaveBeenCalled();
    dismiss();
    const close = showWindowsSessions(document.body, offer, false, select, cancel);
    const input = document.querySelector<HTMLInputElement>('input[value="0"]')!;
    input.checked = true;
    input.dispatchEvent(new Event('change'));
    document.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    expect(select).toHaveBeenCalledExactlyOnceWith(0);
    close();
  });
});

describe('first desktop picture', () => {
  it('requests a refresh once and offers a way out, then clears a late warning', () => {
    const refresh = vi.fn();
    const disconnect = vi.fn();
    const stop = watchFirstFrame(document.body, refresh, disconnect);
    vi.advanceTimersByTime(5_000);
    expect(refresh).toHaveBeenCalledOnce();
    expect(document.body.textContent).toContain('Waiting for the remote screen');
    vi.advanceTimersByTime(10_000);
    expect(document.body.textContent).toContain('no screen image');
    const buttons = document.querySelectorAll('button');
    buttons[0].click();
    expect(refresh).toHaveBeenCalledTimes(2);
    buttons[1].click();
    expect(disconnect).toHaveBeenCalledOnce();
    stop();
    expect(document.body.textContent).toBe('');
  });

  it('does not warn after a prompt first frame or a disconnect', () => {
    const refresh = vi.fn();
    const stop = watchFirstFrame(document.body, refresh, vi.fn());
    stop();
    vi.advanceTimersByTime(20_000);
    expect(refresh).not.toHaveBeenCalled();
    expect(document.body.textContent).toBe('');
  });
});
