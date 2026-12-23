# iDesk browser remote desktop

The console serves `/webclient` and share pages. The TypeScript sources
in [src](src/) build into `public/rdclient/` alongside the tracked icons
and manifest. The [Web tests workflow](../.github/workflows/tests.yml)
checks the locked dependencies, types, tests and browser assets.
Deploy the matching main module, worker, styles, chunks and licenses together.

## Regenerating protobuf types

Review the [schema provenance](protos/VERSION.txt) before changing the
vendored files. The original upstream revision is not fully pinned. Record
the exact source commit and review the documented WebRTC additions before
replacing either schema.

In a clean Node 22 CI checkout, use `webclient/` as the working directory.
Install the locked dependencies with `npm ci --ignore-scripts --no-audit --no-fund`.
Run `npm run gen` to invoke Buf with [buf.gen.yaml](buf.gen.yaml). This
recreates `src/gen/`, so keep handwritten code outside that directory.
Review the resulting `message.ts` and `rendezvous.ts` diffs with both
schemas. Keep message field numbers and oneof names compatible with the
native client. Run the Web checks in CI before publishing any updated assets.
