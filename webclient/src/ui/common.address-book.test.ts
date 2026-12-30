import { describe, expect, it, vi } from 'vitest';
import { RdApp } from './app';
import { addressBookReady, buildSessionConfig, peerStorageKey, type RdGlobalConfig } from './common';

const g: RdGlobalConfig = {
  peerId: '123 456 789',
  serverKeyB64: 'k',
  wsIdUrl: 'ws://x/id',
  wsRelayUrl: 'ws://x/relay',
  myId: 'web-1',
  myName: 'Tester',
  addressBook: { url: '/webclient/address-book-password', csrfToken: 't', available: true },
};

describe('address-book session config', () => {
  it('asks again on the refused peer but still looks up a different peer in the same page', () => {
    const app = Object.create(RdApp.prototype) as any;
    app.cfg = g;
    app.refusedAddressBookPeers = new Set<string>();
    app.el = {
      root: { dataset: {} },
      peerSub: { textContent: '' },
      toast: { classList: { remove: vi.fn() } },
      saveCheckbox: { checked: false },
      peerIdInput: { value: '123 456 789' },
      passwordInput: { value: '', focus: vi.fn(), select: vi.fn() },
    };
    for (const name of [
      'clearRestartFlow', 'teardown', 'hideTwoFactor', 'closeSide', 'showOverlay', 'setOverlayBusy',
      'setOverlayError', 'setLoggedOutFlag', 'secureContextProblem', 'startSession',
    ]) app[name] = vi.fn();
    const connect = (id: string) => {
      app.el.peerIdInput.value = id;
      app.onConnectClick();
      return app.startSession.mock.calls.at(-1)[0];
    };
    expect(connect('123 456 789').addressBook).toBeDefined();
    app.onEvent({ t: 'bookSignIn' });
    expect(app.connectedWithAddressBook).toBe(true);
    expect(app.pendingHashHex).toBeUndefined();
    expect(app.sessionHashHex).toBeUndefined();
    app.onEvent({ t: 'loginError', message: 'wrong password' });
    expect(app.state).toBe('error');
    expect(app.el.root.dataset.state).toBe('error');
    const prompt = app.el.passwordInput.placeholder;
    app.hydrateSavedPassword('123456789');
    expect(app.el.passwordInput.placeholder).toBe(prompt);
    expect(connect('123456789').addressBook).toBeUndefined();
    expect(connect('987 654 321').addressBook).toBeDefined();
    expect(connect('123 456 789').addressBook).toBeUndefined();
  });

  it('isolates a shared launch from personal storage and every other target', () => {
    const scoped = {
      ...g, serverKeyB64: 'k'.repeat(43), ticketRefresh: { url: '/ticket', csrfToken: 't', book: 'fleet' },
      addressBook: { ...g.addressBook!, book: 'fleet' },
    };
    expect(buildSessionConfig(scoped, '123456789', '').addressBook?.book).toBe('fleet');
    expect(buildSessionConfig(scoped, '987654321', '').addressBook).toBeUndefined();
    expect(peerStorageKey('rdpw', scoped, '123456789')).toBeNull();
    const login = { ...g, serverKeyB64: 'k'.repeat(43), accountUid: 'first' };
    expect(peerStorageKey('rdpw', login, '1')).not.toEqual(peerStorageKey('rdpw', { ...login, accountUid: 'second' }, '1'));
  });

  it('asks the address book only for a password nobody gave', () => {
    expect(buildSessionConfig(g, '123456789', '').addressBook).toEqual({
      url: '/webclient/address-book-password',
      csrfToken: 't',
    });
    expect(buildSessionConfig(g, '123456789', 'typed').addressBook).toBeUndefined();
    expect(buildSessionConfig(g, '123456789', '', 'ab'.repeat(32)).addressBook).toBeUndefined();
    expect(buildSessionConfig(g, '123456789', '', undefined, undefined, false).addressBook).toBeUndefined();
    expect(buildSessionConfig({ ...g, addressBook: null }, '123456789', '').addressBook).toBeUndefined();
  });

  it('skips the lookup for the page device when the console said it has no entry', () => {
    const none = { ...g, addressBook: { ...g.addressBook!, available: false } };
    expect(buildSessionConfig(none, '123456789', '').addressBook).toBeUndefined();
    // Another device typed into the connect box still asks.
    expect(buildSessionConfig(none, '987654321', '').addressBook).toEqual({
      url: '/webclient/address-book-password',
      csrfToken: 't',
    });
  });

  it('auto-connects only for the device the page was opened for', () => {
    expect(addressBookReady(g, '123456789')).toBe(true);
    expect(addressBookReady(g, '987654321')).toBe(false);
    expect(addressBookReady({ ...g, addressBook: { ...g.addressBook!, available: false } }, '123456789')).toBe(false);
    expect(addressBookReady({ ...g, addressBook: null }, '123456789')).toBe(false);
  });
});
