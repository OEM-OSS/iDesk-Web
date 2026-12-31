import { afterEach, describe, expect, it, vi } from 'vitest';
import type { UiCommand } from '../core/contracts';
import { decodeEndpoint, DEFAULT_ICE_SERVERS } from '../core/webrtc';
import { buildSessionConfig, iceServersFor, type RdGlobalConfig } from './common';
import { WebRtcHost } from './webrtc-host';

const turn = { urls: 'turns:relay.test:5349', username: 'user', credential: 'password' };
const turnList = 'turns://user:password@relay.test:5349';
const page: RdGlobalConfig = {
  wsIdUrl: 'wss://console.test/id', wsRelayUrl: 'wss://console.test/relay',
  serverKeyB64: 'key', myId: 'web-1', myName: 'tester',
};

afterEach(() => { vi.unstubAllGlobals(); });

describe('ICE server privacy', () => {
  it('matches the native client four built-in public STUN servers', () => {
    expect(DEFAULT_ICE_SERVERS).toEqual([
      { urls: 'stun:stun.cloudflare.com:3478' },
      { urls: 'stun:stun.l.google.com:19302' },
      { urls: 'stun:stun.antisip.com:3478' },
      { urls: 'stun:stun.nextcloud.com:443' },
    ]);
  });

  it('never adds a public endpoint by default, including to a TURN-only list', () => {
    expect(iceServersFor('')).toEqual([]);
    expect(iceServersFor('', false)).toEqual([]);
    expect(iceServersFor(turnList, false)).toEqual([turn]);
    expect(iceServersFor('stun:private.test', false)).toEqual([{ urls: 'stun:private.test:3478' }]);
    expect(iceServersFor('', true)).toEqual(DEFAULT_ICE_SERVERS);
    expect(iceServersFor(turnList, true)).toEqual([...DEFAULT_ICE_SERVERS, turn]);
    expect(iceServersFor('stuns:private.test,' + turnList, true)).toEqual([{ urls: 'stuns:private.test:3478' }, turn]);
  });

  it('applies page policy to all sessions, including share sessions and older pages', () => {
    vi.stubGlobal('RTCPeerConnection', class {});
    const strict = { iceServers: turnList, allowPublicStun: false, relayOnly: true };
    expect(buildSessionConfig({ ...page, webrtc: strict }, '1', '').webrtc).toEqual({ iceServers: [turn], relayOnly: true });
    const share = {
      token: 'share', session: 'session', label: 'test', deviceName: 'device', expiresAt: 10,
      pingSeconds: 5, pingUrl: '/s/ping', endUrl: '/s/end', csrfToken: 'csrf',
    };
    const viewer = { ...page, share, webrtc: { iceServers: '', allowPublicStun: true, relayOnly: false } };
    expect(buildSessionConfig(viewer, '1', '').webrtc).toEqual({ iceServers: DEFAULT_ICE_SERVERS, relayOnly: false });
    expect(buildSessionConfig({ ...page, webrtc: { iceServers: '' } }, '1', '').webrtc?.iceServers).toEqual([]);
    expect(buildSessionConfig({ ...page, webrtc: null }, '1', '').webrtc).toBeUndefined();
  });
});

function browser() {
  const commands: UiCommand[] = [];
  const host = new WebRtcHost((command) => commands.push(command));
  const peers: Peer[] = [];
  class Peer {
    onicecandidate?: (event: { candidate: { candidate: string; toJSON(): { candidate: string } } }) => void;
    channel: { onopen?: () => void } = {};
    constructor(readonly config: RTCConfiguration) { peers.push(this); }
    createDataChannel() { return this.channel; }
    async createOffer() {
      const fingerprint = Array(32).fill('AA').join(':');
      return { type: 'offer', sdp: [
        'm=application 9 UDP/DTLS/SCTP webrtc-datachannel', 'a=fingerprint:sha-256 ' + fingerprint,
        'a=candidate:1 1 udp 2 192.0.2.10 4000 typ host',
      ].join('\r\n') };
    }
    async setLocalDescription() {}
    candidate(candidate: string) {
      this.onicecandidate?.({ candidate: { candidate, toJSON: () => ({ candidate }) } });
    }
    close() {}
  }
  vi.stubGlobal('RTCPeerConnection', Peer);
  return { host, commands, peers };
}

describe('WebRTC relay policy', () => {
  it('enforces relay transport, advertises it, and keeps non-relay candidates and related addresses out of signaling', async () => {
    const { host, commands, peers } = browser();
    host.handle({ t: 'rtcOffer', relayOnly: true, iceServers: [...DEFAULT_ICE_SERVERS, turn] });
    await Promise.resolve();
    const peer = peers[0]!;
    expect(peer.config).toEqual({ iceServers: [turn], iceTransportPolicy: 'relay' });
    const offer = commands.find((cmd) => cmd.c === 'rtcOffer');
    if (!offer || offer.c !== 'rtcOffer' || !offer.endpoint) throw new Error('offer missing');
    const endpoint = decodeEndpoint(offer.endpoint);
    expect(endpoint.icePolicy).toBe('relay');
    expect(endpoint.sdp).not.toContain('192.0.2.10');
    peer.candidate('candidate:1 1 udp 2 192.0.2.10 4000 typ host');
    peer.candidate('candidate:2 1 udp 3 203.0.113.11 5000 typ srflx');
    peer.candidate('candidate:3 1 udp 3 203.0.113.11 5000 typ host typ relay');
    peer.candidate('candidate:4 1 udp 4 203.0.113.12 6000 typ relay raddr 192.0.2.10 rport 4000');
    expect(commands.slice(1)).toEqual([{
      c: 'rtcLocalCandidate', json: JSON.stringify({ candidate: 'candidate:4 1 udp 4 203.0.113.12 6000 typ relay' }),
    }]);
    peer.channel.onopen?.();
    expect(commands.at(-1)).toEqual({ c: 'rtcOpen', viaTurn: true });
    host.close();
  });

  it('uses the console relay instead of relaxing an unusable relay-only configuration', () => {
    const { host, commands, peers } = browser();
    host.handle({ t: 'rtcOffer', relayOnly: true, iceServers: [{ urls: 'stun:private.test:3478' }] });
    expect(peers).toHaveLength(0);
    expect(commands).toEqual([{ c: 'rtcOffer' }]);
  });

  it('allows local candidates without public STUN in normal mode', async () => {
    const { host, commands, peers } = browser();
    host.handle({ t: 'rtcOffer', relayOnly: false, iceServers: [] });
    await Promise.resolve();
    expect(peers[0]!.config).toEqual({ iceServers: [], iceTransportPolicy: 'all' });
    const candidate = 'candidate:1 1 udp 2 192.0.2.10 4000 typ host';
    peers[0]!.candidate(candidate);
    expect(commands.at(-1)).toEqual({ c: 'rtcLocalCandidate', json: JSON.stringify({ candidate }) });
    host.close();
  });
});
