import { describe, expect, it } from 'vitest';
import { RendezvousMessage } from '../gen/rendezvous';
import {
  MAX_FRAGMENT_PAYLOAD,
  Reassembler,
  applicationMid,
  buildIceCandidate,
  candidateAddress,
  decodeEndpoint,
  encodeEndpoint,
  fragment,
  inCidrs,
  parseCidrs,
  parseIceServers,
  parseRemoteCandidate,
  routeLocalCandidate,
  sdpFingerprint,
  shouldSendCandidate,
  stripCandidates,
} from './webrtc';

const FP = `sha-256 ${Array(32).fill('AB').join(':')}`;
const CHROME_OFFER = [
  'v=0',
  'o=- 4611731400430051336 2 IN IP4 127.0.0.1',
  's=-',
  't=0 0',
  'a=group:BUNDLE 0',
  'a=msid-semantic: WMS',
  'm=application 9 UDP/DTLS/SCTP webrtc-datachannel',
  'c=IN IP4 0.0.0.0',
  'a=candidate:1 1 udp 2122260223 192.0.2.10 54321 typ host generation 0',
  'a=end-of-candidates',
  'a=ice-ufrag:abcd',
  'a=ice-pwd:0123456789012345678901',
  `a=fingerprint:${FP}`,
  'a=setup:actpass',
  'a=mid:0',
  'a=sctp-port:5000',
  '',
].join('\r\n');

describe('endpoint envelope', () => {
  it('round-trips, without candidate lines, and declares all-ICE', () => {
    const s = encodeEndpoint({ type: 'offer', sdp: CHROME_OFFER, icePolicy: 'all' });
    expect(s.startsWith('webrtc://')).toBe(true);
    const json = JSON.parse(atob(s.slice('webrtc://'.length)));
    expect(Object.keys(json).sort()).toEqual(['ice_policy', 'sdp', 'type']);
    const e = decodeEndpoint(s);
    expect(e.type).toBe('offer');
    expect(e.icePolicy).toBe('all');
    expect(e.sdp).not.toContain('a=candidate:');
    expect(e.sdp).not.toContain('a=end-of-candidates');
    expect(e.sdp).toContain(`a=fingerprint:${FP}\r\n`);
  });

  it('refuses anything else', () => {
    expect(() => decodeEndpoint('nope')).toThrow();
    expect(() => decodeEndpoint('webrtc://' + btoa('{"type":"pranswer","sdp":"v=0"}'))).toThrow();
    expect(() => decodeEndpoint('webrtc://' + btoa('{"type":"answer"}'))).toThrow();
    expect(() => decodeEndpoint('webrtc://%%%')).toThrow();
  });

  it('keeps CRLF line endings when stripping', () => {
    expect(stripCandidates('v=0\na=candidate:x\na=mid:0\n')).toBe('v=0\r\na=mid:0\r\n');
  });
});

describe('fingerprint and mid', () => {
  const app = 'm=application 9 UDP/DTLS/SCTP webrtc-datachannel';
  const attr = `a=fingerprint:${FP}`;
  it.each([256, 384, 512])('normalizes a single SHA-%i session or application fingerprint', bits => {
    const digest = Array(bits / 8).fill('aB').join(':');
    const input = `a=fingerprint:SHA-${bits}  ${digest}`;
    const expected = `sha-${bits} ${digest.toUpperCase()}`;
    expect(sdpFingerprint(`v=0\r${input}\r${app}\r`)).toBe(expected);
    expect(sdpFingerprint(`v=0\n${app}\n${input}\n`)).toBe(expected);
    expect(sdpFingerprint(CHROME_OFFER)).toBe(FP);
  });

  it('rejects absent, conflicting, repeated, unrelated, weak and malformed fingerprints', () => {
    for (const lines of [
      [attr], [app], ['m=applicationX 9 x', attr], [app, attr, app],
      [app, attr, app.toUpperCase()], ['m=application ', attr],
      [attr, app, attr.replace('AB', 'CD')], [app, attr, attr],
      ['m=audio 9 x', attr, app], [app, attr, 'm=audio 9 x', attr],
      [app, attr, `\r${attr.toUpperCase()}`], [app, attr, ` ${attr}`],
      [app, attr.replace('sha-256', 'sha-1')], [app, attr.replace('sha-256', 'md5')],
      [app, attr.replace('sha-256', 'sha-512')], [app, attr.replace('AB', 'GH')],
      [app, attr.slice(0, -3)], [app, attr + ' extra'], [app, attr + '\0'],
    ]) expect(sdpFingerprint(['v=0', ...lines].join('\r\n'))).toBe('');
    expect(sdpFingerprint(`${app}\r\n${attr}\r${attr}`)).toBe('');
    expect(sdpFingerprint('v=0\r\n')).toBe('');
  });

  it('finds the application mid', () => {
    expect(applicationMid(CHROME_OFFER)).toBe('0');
    expect(applicationMid('v=0\r\nm=audio 9\r\na=mid:a\r\n')).toBeNull();
  });
});

describe('candidates', () => {
  it('sends UDP candidates only, never mDNS names', () => {
    expect(shouldSendCandidate({ candidate: 'candidate:1 1 udp 1 203.0.113.5 5000 typ srflx' })).toBe(true);
    expect(shouldSendCandidate({ candidate: 'candidate:1 1 UDP 1 203.0.113.5 5000 typ relay' })).toBe(true);
    expect(shouldSendCandidate({ candidate: 'candidate:1 1 udp 1 4b1c-x.local 5000 typ host' })).toBe(false);
    expect(shouldSendCandidate({ candidate: 'candidate:1 1 tcp 1 203.0.113.5 9 typ host tcptype active' })).toBe(false);
    expect(shouldSendCandidate({ candidate: '' })).toBe(false);
  });

  it('reads the address and type of a candidate', () => {
    expect(candidateAddress('candidate:1 1 udp 1 203.0.113.5 5000 typ srflx raddr 0.0.0.0 rport 0')).toEqual({ address: '203.0.113.5', type: 'srflx' });
    expect(candidateAddress('candidate:1 1 udp 1 2001:DB8::1 5000 typ host')).toEqual({ address: '2001:db8::1', type: 'host' });
    expect(candidateAddress('garbage')).toBeNull();
  });

  it('matches IPv4 and IPv6 networks', () => {
    const nets = parseCidrs(['203.0.113.0/24', ' 198.51.100.7 ', '2001:db8::/33', 'bad', '10.0.0.0/33', '192.0.2.0/23']);
    expect(nets.length).toBe(4);
    expect(inCidrs('203.0.113.17', nets)).toBe(true);
    expect(inCidrs('203.0.114.17', nets)).toBe(false);
    expect(inCidrs('198.51.100.7', nets)).toBe(true);
    expect(inCidrs('198.51.100.8', nets)).toBe(false);
    expect(inCidrs('192.0.3.255', nets)).toBe(true);
    expect(inCidrs('2001:db8:7fff::1', nets)).toBe(true);
    expect(inCidrs('2001:db8:8000::1', nets)).toBe(false);
    expect(inCidrs('::ffff:203.0.113.1', nets)).toBe(true);
    expect(inCidrs('x.local', nets)).toBe(false);
    expect(inCidrs('203.0.113.1', [])).toBe(false);
  });

  it('keeps a public candidate from a device behind the same non-hairpinning NAT', () => {
    const srflx = 'candidate:1 1 udp 1 203.0.113.17 5000 typ srflx raddr 0.0.0.0 rport 0';
    const relay = 'candidate:1 1 udp 1 203.0.113.20 5000 typ relay raddr 0.0.0.0 rport 0';
    const nets = parseCidrs(['203.0.113.0/24']);
    const none = new Set<string>();
    // Without a configured network: only an identical public address is dropped.
    expect(routeLocalCandidate(srflx, none, [])).toBe('send');
    expect(routeLocalCandidate(srflx, new Set(['203.0.113.17']), [])).toBe('drop');
    expect(routeLocalCandidate(srflx, new Set(['203.0.113.16']), [])).toBe('send');
    // In a configured network: wait for the device, then drop when it is there too.
    expect(routeLocalCandidate(srflx, none, nets)).toBe('hold');
    expect(routeLocalCandidate(srflx, new Set(['203.0.113.16']), nets)).toBe('drop');
    expect(routeLocalCandidate(relay, new Set(['198.51.100.1', '203.0.113.140']), nets)).toBe('drop');
    expect(routeLocalCandidate(srflx, new Set(['198.51.100.1']), nets)).toBe('send');
    // Host candidates and addresses elsewhere are not affected.
    expect(routeLocalCandidate('candidate:1 1 udp 1 203.0.113.5 5000 typ host', new Set(['203.0.113.5']), nets)).toBe('send');
    expect(routeLocalCandidate('candidate:1 1 udp 1 192.0.2.9 5000 typ srflx', none, nets)).toBe('send');
  });

  it('repairs an empty sdpMid from the device', () => {
    const json = JSON.stringify({ candidate: 'candidate:1 1 udp 1 198.51.100.7 6000 typ host', sdpMid: '', sdpMLineIndex: 0, usernameFragment: null });
    expect(parseRemoteCandidate(json, '0')).toEqual({ candidate: 'candidate:1 1 udp 1 198.51.100.7 6000 typ host', sdpMid: '0', sdpMLineIndex: 0 });
    expect(parseRemoteCandidate('{"candidate":""}', '0')).toBeNull();
    expect(parseRemoteCandidate('not json', '0')).toBeNull();
  });

  it('addresses an IceCandidate to the device', () => {
    const m = RendezvousMessage.decode(buildIceCandidate({ peerId: '123', sessionKey: 'sha-256 AA', candidate: '{"candidate":"c"}' }));
    expect(m.union?.$case).toBe('ice_candidate');
    if (m.union?.$case !== 'ice_candidate') return;
    expect(m.union.ice_candidate.id).toBe('123');
    expect(m.union.ice_candidate.session_key).toBe('sha-256 AA');
    expect(m.union.ice_candidate.candidate).toBe('{"candidate":"c"}');
  });
});

describe('framing', () => {
  it('sends an empty message as one end byte', () => {
    expect(fragment(new Uint8Array())).toEqual([Uint8Array.of(0)]);
  });

  it('splits at 60000 bytes and marks all but the last', () => {
    const msg = new Uint8Array(MAX_FRAGMENT_PAYLOAD * 2 + 5).map((_, i) => i & 0xff);
    const frags = fragment(msg);
    expect(frags.map((f) => [f[0], f.length])).toEqual([
      [1, MAX_FRAGMENT_PAYLOAD + 1],
      [1, MAX_FRAGMENT_PAYLOAD + 1],
      [0, 6],
    ]);
    const r = new Reassembler();
    expect(r.push(frags[0]!)).toBeNull();
    expect(r.push(frags[1]!)).toBeNull();
    expect(r.push(frags[2]!)).toEqual(msg);
    // and it is ready for the next one
    expect(r.push(Uint8Array.of(0, 9))).toEqual(Uint8Array.of(9));
  });

  it('keeps an exactly-full message in one fragment', () => {
    expect(fragment(new Uint8Array(MAX_FRAGMENT_PAYLOAD)).length).toBe(1);
  });

  it('treats framing errors as the end of the stream', () => {
    expect(() => new Reassembler().push(new Uint8Array())).toThrow();
    expect(() => new Reassembler().push(Uint8Array.of(2, 1))).toThrow();
    expect(() => new Reassembler().push(Uint8Array.of(1))).toThrow();
    const small = new Reassembler(4);
    small.push(Uint8Array.of(1, 1, 2, 3));
    expect(() => small.push(Uint8Array.of(0, 4, 5))).toThrow();
  });
});

describe('ICE servers', () => {
  it('turns the console list into RTCIceServer entries', () => {
    expect(parseIceServers('stun:stun.example.com, turn://rd:p%2Cw@turn.example.com:3479, stuns://[2001:db8::1]')).toEqual([
      { urls: 'stun:stun.example.com:3478' },
      { urls: 'turn:turn.example.com:3479', username: 'rd', credential: 'p,w' },
      { urls: 'stuns:[2001:db8::1]:3478' },
    ]);
  });

  it('skips what the client would skip', () => {
    expect(parseIceServers('turn:turn.example.com, stun:2001:db8::1, stun:x.example.com:99999, http://x, , stun:a.example.com/p')).toEqual([]);
  });
});
