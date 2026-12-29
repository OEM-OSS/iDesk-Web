import { describe, expect, it, vi } from 'vitest';
import { RdApp } from './app';
import { FilePanel } from './file-panel';
import { remoteInputAllowed } from './view-only-policy';

describe('view-only remote input policy', () => {
  it.each(['pointer', 'keyboard', 'clipboard', 'terminal', 'files'] as const)(
    'blocks the %s channel while view-only mode is enabled',
    (channel) => {
      expect(remoteInputAllowed(true, channel)).toBe(false);
    },
  );

  it.each(['pointer', 'keyboard', 'clipboard', 'terminal', 'files'] as const)(
    'allows the %s channel when view-only mode is disabled',
    (channel) => {
      expect(remoteInputAllowed(false, channel)).toBe(true);
    },
  );

  it('rejects a direct terminal-open attempt in view-only mode', () => {
    const app = Object.create(RdApp.prototype) as any;
    app.viewOnly = true;
    app.terminalSupported = true;
    app.state = 'streaming';
    app.terminalPanel = undefined;
    app.toast = vi.fn();
    app.el = { root: {} };

    expect(() => app.openTerminalPanel()).not.toThrow();
    expect(app.terminalPanel).toBeUndefined();
    expect(app.toast).toHaveBeenCalledWith('Remote terminal is unavailable in view-only mode');
  });

  it.each(['restartRemoteDevice', 'requestElevation', 'privacyMode', 'blockInput',
    'lockAfterSessionEnd', 'displayResolution', 'virtualDisplay'])('blocks %s at the worker boundary', c => {
    const app = Object.create(RdApp.prototype) as any;
    app.worker = { postMessage: vi.fn() };
    app.viewOnly = true;
    expect(app.post({ c })).toBe(false);
    expect(app.worker.postMessage).not.toHaveBeenCalled();
  });

  it.each(['blockInput', 'privacyMode', 'lockAfterSessionEnd'])(
    'allows only explicit %s release in view-only mode',
    c => {
      const app = Object.create(RdApp.prototype) as any;
      const postMessage = vi.fn();
      app.worker = { postMessage };
      app.viewOnly = true;
      const cmd = c === 'privacyMode' ? { c, implKey: 'display' } : { c };
      expect(app.post({ ...cmd, on: true })).toBe(false);
      expect(app.post({ ...cmd, on: 0 })).toBe(false);
      expect(app.post({ c: 'virtualDisplay', display: 1, on: false })).toBe(false);
      expect(app.post({ ...cmd, on: false })).toBe(true);
      expect(postMessage.mock.calls).toEqual([[{ ...cmd, on: false }]]);
    },
  );

  it('releases confirmed and pending restrictions before switching to view-only', () => {
    const app = Object.create(RdApp.prototype) as any;
    app.viewOnly = false;
    app.blockInputOn = true;
    app.privacyModePending = true;
    app.activePrivacyImplKey = 'display';
    app.el = { btnViewOnly: { setAttribute: vi.fn(), classList: { toggle: vi.fn() } } };
    app.setLatches = app.removeClipboardSyncOffer = app.syncFileAccess = app.toast = vi.fn();
    app.xkeys = { clearLatches: vi.fn() };
    const sent: unknown[] = [];
    app.worker = { postMessage: (msg: unknown) => sent.push([app.viewOnly, msg]) };
    app.toggleViewOnly();
    expect(app.viewOnly).toBe(true);
    expect(app.blockInputOn).toBe(false);
    expect(app.privacyModePending).toBe(false);
    expect(sent).toEqual([
      [false, { c: 'blockInput', on: false }],
      [false, { c: 'privacyMode', implKey: 'display', on: false }],
    ]);
    app.toggleViewOnly();
    expect(sent).toHaveLength(2);
  });

  it('blocks clipboard text at the worker command boundary', () => {
    const app = Object.create(RdApp.prototype) as any;
    const postMessage = vi.fn();
    app.viewOnly = true;
    app.worker = { postMessage };
    app.displays = [];
    app.current = 0;
    app.latchCtrl = false;
    app.latchAlt = false;

    app.post({ c: 'clipboardText', text: 'must not leave the browser' });

    expect(postMessage).not.toHaveBeenCalled();
  });

  it('blocks file commands from both workers while still allowing disconnect', () => {
    const app = Object.create(RdApp.prototype) as any;
    app.viewOnly = true;
    const postMessage = vi.fn();
    app.worker = { postMessage };
    const files = Object.create(FilePanel.prototype) as any;
    files.worker = app.worker;
    files.opts = { allowed: () => app.canUseFiles() };
    for (const c of ['connectFile', 'ftReadDir', 'ftSend', 'ftReceive', 'ftBlock', 'ftRename', 'ftRemoveFile']) {
      expect(app.post({ c })).toBe(false);
      files.post({ c });
    }
    expect(postMessage).not.toHaveBeenCalled();
    files.post({ c: 'disconnect' });
    expect(postMessage).toHaveBeenCalledWith({ c: 'disconnect' });
  });

  it('closes active files and terminal, and reapplies peer permissions when leaving view-only', () => {
    const app = Object.create(RdApp.prototype) as any;
    const destroy = vi.fn();
    const files = { destroy: vi.fn() };
    const buttons = Array.from({ length: 4 }, () => ({ disabled: false }));
    app.viewOnly = false;
    app.terminalPanel = { destroy };
    app.filePanel = files;
    app.permissions = { File: true };
    app.sideTab = 'files';
    app.closeSide = vi.fn();
    app.el = {
      root: { querySelectorAll: () => buttons },
      side: { classList: { contains: () => true } },
      btnViewOnly: {
        setAttribute: vi.fn(),
        classList: { toggle: vi.fn() },
      },
    };
    app.setLatches = vi.fn();
    app.xkeys = { clearLatches: vi.fn() };
    app.removeClipboardSyncOffer = vi.fn();
    app.toast = vi.fn();

    app.toggleViewOnly();

    expect(destroy).toHaveBeenCalledOnce();
    expect(app.terminalPanel).toBeUndefined();
    expect(files.destroy).toHaveBeenCalledOnce();
    expect(app.filePanel).toBeUndefined();
    expect(app.closeSide).toHaveBeenCalledOnce();
    expect(buttons.every(b => b.disabled)).toBe(true);
    app.ensureFilePanel();
    expect(app.filePanel).toBeUndefined();
    app.permissions.File = false;
    app.toggleViewOnly();
    expect(buttons.every(b => b.disabled)).toBe(true);
    app.permissions.File = true;
    app.syncFileAccess();
    expect(buttons.every(b => !b.disabled)).toBe(true);
  });
});
