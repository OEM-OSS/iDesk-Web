import { afterEach, describe, expect, it, vi } from 'vitest';
import { RdApp } from './app';
import { ExtraKeysBar } from './extra-keys-bar';

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('advanced-mode capability and lifecycle gates', () => {
  it('retires a held extra key before dropping the keyboard DOM', () => {
    vi.useFakeTimers();
    const button = new EventTarget();
    const bar = Object.assign(Object.create(ExtraKeysBar.prototype), {
      el: { remove: vi.fn() }, keyTimers: new Set(), press: vi.fn(),
    });
    bar.wire(button, { id: 'bksp' });
    button.dispatchEvent(new Event('pointerdown'));
    vi.advanceTimersByTime(500);
    expect(bar.press).toHaveBeenCalled();
    bar.destroy();
    expect(vi.getTimerCount()).toBe(0);
    expect(bar.el.remove).toHaveBeenCalledOnce();
  });

  it.each([false, true])('login refusal ends the session and clears the wait hint (share: %s)', share => {
    vi.useFakeTimers();
    const app = new RdApp() as any;
    if (share) app.cfg = { share: { label: 'guest' } };
    app.state = 'needAccept';
    app.el = {
      root: { dataset: {} }, peerSub: {}, toast: { classList: { remove: vi.fn() } },
      passwordInput: { focus: vi.fn(), select: vi.fn() },
    };
    app.teardown = vi.fn();
    app.hideTwoFactor = vi.fn();
    app.closeSide = vi.fn();
    app.showOverlay = vi.fn();
    app.setOverlayBusy = vi.fn();
    app.setOverlayError = vi.fn();
    app.syncShareCard = vi.fn();
    app.watchShareWait('needAccept');
    app.onEvent({ t: 'loginError', message: 'declined' });
    expect(app.state).toBe('error');
    expect(app.el.root.dataset.state).toBe('error');
    expect(app.teardown).toHaveBeenCalledOnce();
    expect(app.el.passwordInput.focus).toHaveBeenCalledTimes(share ? 0 : 1);
    vi.advanceTimersByTime(46_000);
    expect(app.setOverlayError).toHaveBeenCalledOnce();
    expect(app.setOverlayError).toHaveBeenCalledWith(expect.stringContaining('declined'));
  });

  it('disposes page listeners, viewport observers, keyboard repeats and pending UI timers once', () => {
    vi.useFakeTimers();
    const app = new RdApp() as any;
    const page = Object.assign(new EventTarget(), { __rdApp: app });
    const late = vi.fn();
    vi.stubGlobal('window', page);
    vi.stubGlobal('cancelAnimationFrame', vi.fn());
    page.addEventListener('resize', late, { signal: app.lifetime.signal });
    app.teardown = vi.fn();
    app.stopViewport = vi.fn();
    app.resizeObserver = { disconnect: vi.fn() };
    app.el = { root: { replaceChildren: vi.fn() } };
    app.ckbd = { destroy: vi.fn() };
    app.xkeys = { destroy: vi.fn() };
    app.keyboardFrame = 123;
    app.ticker = setInterval(late, 100);
    app.shareWaitTimer = setTimeout(late, 100);
    app.toastTimer = setTimeout(late, 100);
    app.tpCursorFade = setTimeout(late, 100);
    app.restartFlow = { timer: setTimeout(late, 100), deadlineTimer: setTimeout(late, 100) };
    app.dispose();
    app.dispose();
    expect(app.stopViewport).toHaveBeenCalledOnce();
    expect(app.resizeObserver.disconnect).toHaveBeenCalledOnce();
    expect(app.ckbd.destroy).toHaveBeenCalledOnce();
    expect(app.xkeys.destroy).toHaveBeenCalledOnce();
    expect(app.el.root.replaceChildren).toHaveBeenCalledOnce();
    expect(page.__rdApp).toBeUndefined();
    expect(cancelAnimationFrame).toHaveBeenCalledWith(123);
    page.dispatchEvent(new Event('resize'));
    vi.advanceTimersByTime(1000);
    expect(late).not.toHaveBeenCalled();
    expect(vi.getTimerCount()).toBe(0);
  });

  it('destroys independent terminal and camera sessions with the primary session', () => {
    const terminal = { destroy: vi.fn() };
    const camera = { destroy: vi.fn() };
    const app = Object.create(RdApp.prototype) as any;
    app.resetView = app.updateView = () => {}; // peerInfo queues these; no viewport here
    app.terminalPanel = terminal;
    app.cameraPanel = camera;

    app.destroyAdvancedPanels();

    expect(terminal.destroy).toHaveBeenCalledOnce();
    expect(camera.destroy).toHaveBeenCalledOnce();
    expect(app.terminalPanel).toBeUndefined();
    expect(app.cameraPanel).toBeUndefined();
  });

  it('destroys advanced sessions on a primary closed state', () => {
    const app = Object.create(RdApp.prototype) as any;
    app.resetView = app.updateView = () => {}; // peerInfo queues these; no viewport here
    app.state = 'streaming';
    app.el = {
      root: { dataset: {} },
      peerSub: { textContent: '' },
      toast: { classList: { remove: vi.fn() } },
    };
    app.refreshPeerSub = vi.fn();
    app.teardown = vi.fn();
    app.destroyAdvancedPanels = vi.fn();
    app.closeSide = vi.fn();
    app.closePop = vi.fn();
    app.showOverlay = vi.fn();
    app.setOverlayBusy = vi.fn();
    app.setOverlayStatusText = vi.fn();

    app.setState('closed');

    expect(app.destroyAdvancedPanels).toHaveBeenCalledOnce();
  });

  it.each([false, true])('uses explicit capabilities and respects the share page title (share: %s)', share => {
    vi.stubGlobal('document', { title: 'Guest — iDesk' });
    const app = Object.create(RdApp.prototype) as any;
    app.resetView = app.updateView = () => {}; // peerInfo queues these; no viewport here
    app.peerId = '123';
    if (share) app.cfg = { share: { label: 'guest' } };
    app.platformAdditions = '';
    app.dbg = vi.fn();
    app.refreshPeerSub = vi.fn();
    app.el = {
      peerLabel: { textContent: '' },
      statVersion: { textContent: '' },
      statUser: { textContent: '' },
      statPlatform: { textContent: '' },
      btnMonitors: { hidden: false },
      remoteCursor: { hidden: false },
    };

    app.onEvent({
      t: 'peerInfo',
      displays: [],
      username: '',
      hostname: 'peer',
      platform: 'unknown',
      platformAdditions: '',
      version: '1.4.1',
      current: 0,
      privacyModeSupported: false,
      privacyModeImpls: [],
      terminalSupported: true,
      viewCameraSupported: true,
    });

    expect(app.terminalSupported).toBe(true);
    expect(app.cameraSupported).toBe(true);
    expect(document.title).toBe(share ? 'Guest — iDesk' : '123 — iDesk');
  });
});
