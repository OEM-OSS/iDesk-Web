import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { RdApp } from './app';
import { showWindowsSessions, watchFirstFrame, type WindowsOffer } from './windows-sessions';

vi.mock('./windows-sessions', () => ({
  showWindowsSessions: vi.fn(() => vi.fn()),
  watchFirstFrame: vi.fn(() => vi.fn()),
}));

const offer: WindowsOffer = {
  t: 'windowsSessions', currentSid: 8,
  sessions: [{ sid: 1, name: 'Console' }, { sid: 8, name: 'RDP (running)' }],
};
const streaming = { t: 'state', state: 'streaming' };

function rig(): any {
  const app = Object.create(RdApp.prototype) as any;
  app.el = { root: { dataset: {} }, reconnectCancel: { hidden: true } };
  app.relayAttempt = { connected: vi.fn() };
  app.state = 'login';
  app.reconnectConfig = { sessionId: '123', password: '', peerId: 'test' };
  app.sessionHashHex = 'a'.repeat(64);
  app.view = { view: { scale: 1, x: 0, y: 0 } };
  app.post = vi.fn(() => true);
  app.setState = vi.fn((state: string) => { app.state = state; });
  app.teardown = vi.fn(() => app.clearDesktopWait());
  for (const name of [
    'disconnectByUser', 'hideTwoFactor', 'showOverlay', 'setOverlayBusy', 'setOverlayStatusText',
    'startSession', 'clearSecurityState', 'closeSide', 'closePop', 'softKeyboardFocused', 'dbg',
  ]) app[name] = vi.fn();
  return app;
}

function pick(app: any, sid: number): void {
  app.onEvent(offer);
  app.onEvent(streaming);
  const choose = vi.mocked(showWindowsSessions).mock.calls.at(-1)![3];
  choose(sid);
}

describe('Windows session selection and reconnect', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
  });
  afterEach(() => { vi.useRealTimers(); });

  it('holds the desktop until the user selects, then confirms the current SID once', () => {
    const app = rig();
    app.onEvent(offer);
    app.onEvent(streaming);
    app.onEvent(streaming);
    expect(showWindowsSessions).toHaveBeenCalledOnce();
    expect(app.setState).not.toHaveBeenCalled();
    expect(app.post).not.toHaveBeenCalled();
    const choose = vi.mocked(showWindowsSessions).mock.calls[0][3];
    choose(99);
    expect(app.post).not.toHaveBeenCalled();
    choose(8);
    choose(8);
    expect(app.post).toHaveBeenCalledExactlyOnceWith({ c: 'selectWindowsSession', sid: 8 });
    expect(app.state).toBe('streaming');
    expect(watchFirstFrame).toHaveBeenCalledOnce();
    const stop = vi.mocked(watchFirstFrame).mock.results[0].value;
    app.onEvent({ t: 'firstFrame' });
    expect(stop).toHaveBeenCalledOnce();
  });

  it('keeps single desktops uninterrupted and never prompts a guest to change sessions', () => {
    const normal = rig();
    normal.onEvent(streaming);
    expect(normal.post).not.toHaveBeenCalled();
    expect(normal.state).toBe('streaming');
    const guest = rig();
    guest.cfg = { share: {} };
    guest.onEvent(offer);
    guest.onEvent(streaming);
    expect(guest.post).toHaveBeenCalledExactlyOnceWith({ c: 'selectWindowsSession', sid: 8 });
    expect(showWindowsSessions).not.toHaveBeenCalled();
  });

  it('reconnects on a switch, retaining the connection ID and confirming only the matching SID', () => {
    const app = rig();
    pick(app, 1);
    expect(app.state).not.toBe('streaming');
    app.onEvent({ t: 'state', state: 'error', detail: 'connection reset' });
    vi.advanceTimersByTime(1000);
    expect(app.startSession).toHaveBeenCalledWith(expect.objectContaining({
      sessionId: '123', password: '', savedHashHex: app.sessionHashHex,
    }));
    app.onEvent({ ...offer, currentSid: 1 });
    app.onEvent(streaming);
    expect(showWindowsSessions).toHaveBeenCalledOnce();
    expect(app.post).toHaveBeenLastCalledWith({ c: 'selectWindowsSession', sid: 1 });
    expect(app.restartFlow).toBeUndefined();
    expect(app.state).toBe('streaming');
    vi.advanceTimersByTime(31_000);
    expect(app.state).toBe('streaming');
  });

  it('asks again if the host returned on a different SID, without looping', () => {
    const app = rig();
    pick(app, 1);
    app.onEvent({ t: 'state', state: 'closed' });
    vi.advanceTimersByTime(1000);
    app.onEvent(offer);
    app.onEvent(streaming);
    expect(showWindowsSessions).toHaveBeenCalledTimes(2);
    expect(vi.mocked(showWindowsSessions).mock.calls[1][2]).toBe(true);
    vi.advanceTimersByTime(60_000);
    expect(app.post).toHaveBeenCalledOnce();
    expect(app.state).not.toBe('streaming');
  });

  it('stops when the new connection cannot confirm a chosen SID', () => {
    const app = rig();
    pick(app, 1);
    app.onEvent({ t: 'state', state: 'closed' });
    vi.advanceTimersByTime(1000);
    app.onEvent(streaming);
    expect(app.state).toBe('error');
    expect(app.restartFlow).toBeUndefined();
    expect(app.post).toHaveBeenLastCalledWith({ c: 'disconnect' });
  });

  it('does not accept frames from the old session or wait forever for a switch', () => {
    for (const action of ['frame', 'timeout']) {
      const app = rig();
      pick(app, 1);
      if (action === 'frame') app.onEvent({ t: 'firstFrame' });
      else vi.advanceTimersByTime(10_000);
      expect(app.state).toBe('error');
      expect(app.post).toHaveBeenLastCalledWith({ c: 'disconnect' });
      app.teardown();
    }
  });

  it('does not reconnect after peer refusal or resurrect a choice after teardown', () => {
    const app = rig();
    pick(app, 1);
    app.onEvent({ t: 'state', state: 'closed', peerInitiated: true });
    app.teardown();
    vi.advanceTimersByTime(35_000);
    expect(app.startSession).not.toHaveBeenCalled();
    expect(app.state).toBe('closed');
    app.onEvent(offer);
    app.onEvent(streaming);
    const choose = vi.mocked(showWindowsSessions).mock.calls.at(-1)![3];
    app.teardown();
    choose(8);
    expect(app.post).toHaveBeenCalledOnce();
  });
});
