import { describe, it, expect } from 'vitest';
import { ConnType, RendezvousMessage } from '../gen/rendezvous';
import { buildRequestRelay, normalizeRelayServer } from './relay';

describe('relay TCP endpoint comparison', () => {
  it.each([
    ['EDGE.Example.Org', 'edge.example.org:21117'],
    ['edge.example.org.:80', 'edge.example.org:80'],
    ['192.0.2.1:31117', '192.0.2.1:31117'],
    ['[2001:DB8:0::4]', '[2001:db8::4]:21117'],
    ['2001:db8::4', '[2001:db8::4]:21117'],
    ['[2001:db8::4]:31117', '[2001:db8::4]:31117'],
  ])('normalizes %s', (input, expected) => {
    expect(normalizeRelayServer(input)).toBe(expected);
  });

  it.each(['', 'edge:0', 'edge:65536', 'edge:', 'wss://edge', 'edge/relay', 'user@host', '[bad]'])
    ('rejects %s', (input) => expect(normalizeRelayServer(input)).toBeNull());
});

describe('buildRequestRelay', () => {
  it('encodes id/uuid/licence_key with DEFAULT_CONN by default', () => {
    const bytes = buildRequestRelay({ licenceKey: 'key-1', peerId: '987654321', uuid: 'uuid-xyz' });
    const rmsg = RendezvousMessage.decode(bytes);
    expect(rmsg.union?.$case).toBe('request_relay');
    if (rmsg.union?.$case !== 'request_relay') return;
    const rr = rmsg.union.request_relay;
    expect(rr.id).toBe('987654321');
    expect(rr.uuid).toBe('uuid-xyz');
    expect(rr.licence_key).toBe('key-1');
    expect(rr.conn_type).toBe(ConnType.DEFAULT_CONN);
    expect(rr.secure).toBe(false);
    expect(rr.socket_addr.length).toBe(0);
  });

  it('honors an explicit conn type', () => {
    const bytes = buildRequestRelay({
      licenceKey: '',
      peerId: 'p',
      uuid: 'u',
      connType: ConnType.FILE_TRANSFER,
    });
    const rmsg = RendezvousMessage.decode(bytes);
    if (rmsg.union?.$case !== 'request_relay') throw new Error('wrong case');
    expect(rmsg.union.request_relay.conn_type).toBe(ConnType.FILE_TRANSFER);
  });
});
