import { describe, expect, it } from 'vitest';
import { FetchLocalAddr, OnlineRequest, PunchHole, RegisterPk, RelayResponse, RequestRelay } from '../gen/rendezvous';

describe('ticket wire compatibility', () => {
  const wire = Uint8Array.of(0xaa, 0x06, 1, 97); // length-delimited field 101, "a"
  const empty = new Uint8Array();

  it('encodes relay tickets on all four paths and omits absent tickets', () => {
    for (const codec of [PunchHole, FetchLocalAddr, RequestRelay, RelayResponse]) {
      expect(codec.decode(wire).relay_ticket).toBe('a');
      expect(codec.decode(empty).relay_ticket).toBe('');
    }
    expect(PunchHole.encode(PunchHole.create({ relay_ticket: 'a' })).finish()).toEqual(wire);
    expect(PunchHole.encode(PunchHole.create()).finish()).toEqual(empty);
    expect(FetchLocalAddr.encode(FetchLocalAddr.create({ relay_ticket: 'a' })).finish()).toEqual(wire);
    expect(FetchLocalAddr.encode(FetchLocalAddr.create()).finish()).toEqual(empty);
    expect(RequestRelay.encode(RequestRelay.create({ relay_ticket: 'a' })).finish()).toEqual(wire);
    expect(RequestRelay.encode(RequestRelay.create()).finish()).toEqual(empty);
    expect(RelayResponse.encode(RelayResponse.create({ relay_ticket: 'a' })).finish()).toEqual(wire);
    expect(RelayResponse.encode(RelayResponse.create()).finish()).toEqual(empty);
  });

  it('encodes registration and online tickets without changing legacy frames', () => {
    for (const codec of [RegisterPk, OnlineRequest]) {
      expect(codec.decode(wire).device_ticket).toBe('a');
      expect(codec.decode(empty).device_ticket).toBe('');
      expect(codec.decode(Uint8Array.of(0xa8, 0x06, 1)).device_ticket).toBe('');
    }
    expect(RegisterPk.encode(RegisterPk.create({ device_ticket: 'a' })).finish()).toEqual(wire);
    expect(RegisterPk.encode(RegisterPk.create()).finish()).toEqual(empty);
    expect(OnlineRequest.encode(OnlineRequest.create({ device_ticket: 'a' })).finish()).toEqual(wire);
    expect(OnlineRequest.encode(OnlineRequest.create()).finish()).toEqual(empty);
  });
});
