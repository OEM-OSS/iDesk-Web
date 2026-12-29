import { beforeAll, describe, expect, it } from 'vitest';
import { Message } from '../gen/message';
import type { SessionConfig, SessionEvent } from './contracts';
import { computeLoginH1, loginHashFromH1 } from './auth';
import { PlainChannel, sodiumReady } from './crypto';
import { Session, type SessionSinks } from './session';

const hex = (b: Uint8Array): string => Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');

function harness(config: Partial<SessionConfig>, addressBookProof?: (salt: string, challenge: string) => Promise<string | null>) {
  const sent: Uint8Array[] = [];
  const events: SessionEvent[] = [];
  const sinks: SessionSinks = {
    sendSignaling: () => {},
    sendRelay: (b) => sent.push(b),
    relayBuffered: () => 0,
    emit: (ev) => events.push(ev),
    onVideo: () => {},
    onAudioFormat: () => {},
    onAudioFrame: () => {},
    openRelay: () => {},
    closeAll: () => {},
    ...(addressBookProof ? { addressBookProof } : {}),
  };
  const session = new Session(
    {
      peerId: '123456789',
      serverKeyB64: 'A'.repeat(43) + '=',
      wsIdUrl: 'ws://x/id',
      wsRelayUrl: 'ws://x/relay',
      password: '',
      myId: 'web-1',
      myName: 'Tester',
      ...config,
    },
    sinks,
  );
  // Past the key exchange: the login travels on the session channel.
  (session as unknown as { cipher: PlainChannel }).cipher = new PlainChannel();
  const challenge = async (salt: string, chal: string) =>
    (session as unknown as { dispatch(m: Message): Promise<void> }).dispatch(
      Message.fromPartial({ union: { $case: 'hash', hash: { salt, challenge: chal } } }),
    );
  const loginPassword = (): Uint8Array => {
    const msg = Message.decode(sent[sent.length - 1]!);
    if (msg.union?.$case !== 'login_request') throw new Error('no login request');
    return msg.union.login_request.password;
  };
  return { session, sent, events, challenge, loginPassword };
}

describe('address-book sign-in', () => {
  beforeAll(async () => {
    await sodiumReady();
  });

  it('answers only once per connection and gets a fresh proof on reconnect without storing credentials', async () => {
    const h1 = await computeLoginH1('escrowed-pw', 'device-salt');
    const asked: string[] = [];
    const connect = () => harness({ addressBook: { url: '/u', csrfToken: 't' } }, async (salt, challenge) => {
      asked.push(salt, challenge);
      return hex(await loginHashFromH1(h1, challenge));
    });

    const h = connect();
    await h.challenge('device-salt', 'chal-1');

    expect(asked).toEqual(['device-salt', 'chal-1']);
    expect(h.loginPassword()).toEqual(await loginHashFromH1(h1, 'chal-1'));
    expect(h.events).toContainEqual({ t: 'bookSignIn' });
    await h.challenge('device-salt', 'next');
    expect(h.sent).toHaveLength(1);
    expect(asked).toEqual(['device-salt', 'chal-1']);
    const next = connect();
    await next.challenge('device-salt', 'next');
    expect(asked).toEqual(['device-salt', 'chal-1', 'device-salt', 'next']);
    expect([...h.events, ...next.events].some((e) => e.t === 'credentials')).toBe(false);
    expect(next.loginPassword()).toEqual(await loginHashFromH1(h1, 'next'));
  });

  it('claims the challenge before awaiting a proof and discards a late result after disconnect', async () => {
    let finish!: (proof: string) => void;
    const pending = new Promise<string>((resolve) => { finish = resolve; });
    const asked: string[] = [];
    const h = harness({ addressBook: { url: '/u', csrfToken: 't' } }, (_, challenge) => {
      asked.push(challenge);
      return pending;
    });
    const first = h.challenge('s', 'first');
    const duplicate = h.challenge('s', 'again');
    h.session.disconnect();
    finish('ab'.repeat(32));
    await Promise.all([first, duplicate]);
    expect(asked).toEqual(['first']);
    expect(h.sent).toHaveLength(0);
    expect(h.events.some((ev) => ev.t === 'bookSignIn')).toBe(false);
    expect(h.session.currentState).toBe('closed');
  });

  it('never publishes pending saved or typed credentials after a disconnect', async () => {
    for (const config of [{ password: 'typed' }, { savedHashHex: 'ab'.repeat(32) }]) {
      const h = harness(config);
      const login = h.challenge('s', 'c');
      h.session.disconnect();
      await login;
      expect(h.events.some((ev) => ev.t === 'credentials')).toBe(false);
      expect(h.sent).toHaveLength(0);
    }
  });

  it.each(['streaming', 'closed', 'error'] as const)('ignores the first hash in state %s', async (state) => {
    const h = harness({ password: 'typed' });
    (h.session as any).setState(state);
    await h.challenge('s', 'c');
    expect(h.session.currentState).toBe(state);
    expect(h.sent).toHaveLength(0);
    expect(h.events).toEqual([{ t: 'state', state }]);
  });

  it('does not reset a pending Windows selection after login was sent', async () => {
    const h = harness({});
    const inner = h.session as any;
    inner.loginSent = true;
    inner.pendingWindowsSids = new Set([2]);
    await h.challenge('s', 'c');
    expect(inner.pendingWindowsSids).toEqual(new Set([2]));
    expect(h.events).toHaveLength(0);
    expect(h.sent).toHaveLength(0);
  });

  it('agrees with the console on the final response for a fixed vector (raw digests, hex only on the wire)', async () => {
    // Same vector as tests/Feature/WebClientAddressBookPasswordTest.php.
    const h1Hex = 'a3359ea34ba87a32d2701ea1eec9b1873ba1f634c2880715e1ad40a37dbe182a';
    expect(hex(await computeLoginH1('Escrowed-Pa55', 'Zx8pQ2'))).toBe(h1Hex);

    const h = harness({ addressBook: { url: '/u', csrfToken: 't' } }, async () => 'd650dada78a542a115d1fdb8094819d8fecfa0b79f78e58e057ee67aee88a2ec');
    await h.challenge('Zx8pQ2', 'chal-2');
    // What a typed password produces for the same device and challenge.
    expect(h.loginPassword()).toEqual(
      await loginHashFromH1(await computeLoginH1('Escrowed-Pa55', 'Zx8pQ2'), 'chal-2'),
    );
    expect(h.loginPassword()).toHaveLength(32);
  });

  it('falls back to an empty password when the console has nothing', async () => {
    const h = harness({ addressBook: { url: '/u', csrfToken: 't' } }, async () => null);
    await h.challenge('s', 'c');
    expect(h.loginPassword()).toHaveLength(0);
    expect(h.events.some((e) => e.t === 'credentials')).toBe(false);
  });

  it('never asks the console when a password was typed', async () => {
    let asked = false;
    const h = harness({ password: 'typed', addressBook: { url: '/u', csrfToken: 't' } }, async () => {
      asked = true;
      return null;
    });
    await h.challenge('s', 'c');
    expect(asked).toBe(false);
    expect(h.loginPassword()).toEqual(await loginHashFromH1(await computeLoginH1('typed', 's'), 'c'));
  });

  it('never asks the console without an address-book config', async () => {
    let asked = false;
    const h = harness({}, async () => {
      asked = true;
      return 'ab'.repeat(32);
    });
    await h.challenge('s', 'c');
    expect(asked).toBe(false);
    expect(h.loginPassword()).toHaveLength(0);
  });
});
