import { describe, expect, it } from 'vitest';
import { mappedRelay, routeHints, trustedMap } from './relay-routing';
import { PunchHoleRequest, RegisterPeer, RegisterPkResponse, RequestRelay, RelayResponse } from '../gen/rendezvous';

const uid = '243a6107-da66-4831-b649-340e2a61fd84';
const other = '21b76b65-1910-48a4-a237-d6358c13282d';
const node = { uid, relay_server: 'edge.test', ws_url: 'wss://bridge.test/relay' };
const route = { wsRelayUrl: '', relayCandidateVersion: 1, relayCandidates: [node] };

describe('bounded relay report', () => {
  it('uses only field 100 and preserves protobuf defaults', () => {
    const relay_hints = new Uint8Array([7]);
    expect([...RegisterPeer.encode(RegisterPeer.create({ relay_hints })).finish()]).toEqual([162, 6, 1, 7]);
    expect([...PunchHoleRequest.encode(PunchHoleRequest.create({ relay_hints })).finish()]).toEqual([162, 6, 1, 7]);
    expect([...RequestRelay.encode(RequestRelay.create({ relay_hints })).finish()]).toEqual([162, 6, 1, 7]);
    expect(RegisterPkResponse.decode(new Uint8Array([160, 6, 1])).relay_reporting).toBe(true);
    expect(RelayResponse.decode(new Uint8Array([162, 6, 1, 97])).relay_uid).toBe('a');
    expect(RegisterPeer.decode(new Uint8Array()).relay_hints.length).toBe(0);
  });

  it('rejects malicious, ambiguous, mismatched or excluded targets', () => {
    expect(mappedRelay(route, 'EDGE.TEST:21117', uid)?.ws_url).toBe(node.ws_url);
    expect(mappedRelay(route, 'edge.test', other)).toBeUndefined();
    expect(mappedRelay({ ...route, excludedRelays: [uid] }, 'edge.test')).toBeUndefined();
    expect(trustedMap([node, { ...node, uid: other }], 1)).toEqual([]);
    expect(trustedMap([node, { ...node, relay_server: 'other.test' }], 1)).toEqual([]);
    expect(trustedMap(Array(17).fill(node), 1)).toEqual([]);
    for (const url of ['ws://edge.test', 'wss://user@edge.test', 'wss://edge.test/#x', 'https://edge.test', 'wss://127.0.0.1', 'wss://[::1]']) {
      expect(trustedMap([{ ...node, ws_url: url }], 1)).toEqual([]);
    }
  });

  it('keeps exclusions while dropping stale samples', () => {
    const bytes = routeHints({ ...route, relaySamples: [[uid, 2, true, 300000]], excludedRelays: [other] });
    expect(JSON.parse(new TextDecoder().decode(bytes))).toEqual({
      schema: 1, candidates: [uid], pool_version: 1, samples: [], excluded_relays: [other],
    });
    expect(routeHints({ wsRelayUrl: 'ws://legacy' })).toBeUndefined();
  });
});
