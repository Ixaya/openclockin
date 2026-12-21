# OpenClockIn

Free, open-source time clock for teams working under Mexican law. Every clock-in can be sealed with a
**NOM-151-SCFI-2016** conservation receipt, so a shift can still be proven months later.

> **Status: v1 lives on the `v1` branch — no version tag and no declared support until G1–G4 close.**
> The `v1` branch carries the docker compose stack, the sealing queue, reports and a verifiable receipt;
> the install rehearsal passed all eight steps. In `main` today: the RFC 3161 client (`TimeStampReq`
> builder, `TimeStampResp` and `TSTInfo` parsers, tested against DER vectors produced by OpenSSL), the
> append-only punch ledger with its deterministic canonicalization and chain verifier, and the clock-in
> web piece. **The installable product is the `v1` branch, not `main`.**

**Live demo: <https://openclockin.ixaya.dev>** — public, synthetic data, reset daily, test seals
(not a NOM-151 conservation receipt).

## What a NOM-151 seal does and does not do

NOM-151 does not sign a document: it records **that a message existed from a given instant and was not
altered afterwards**. The receipt is issued by a *Prestador de Servicios de Certificación* (PSC) accredited
by the Secretaría de Economía, as a time-stamp token per RFC 3161.

Two consequences shape this product:

- **The PSC only ever receives the hash**, never the record itself (NOM-151, Apéndice A, A.2.4). A worker's
  shift data does not leave the server that holds it.
- **Without a contracted PSC there is no valid receipt.** OpenClockIn ships the mechanism and a verifier;
  compliance is the employer's, with their own PSC. This project will never claim to "comply with NOM-151"
  on its own.

## What it will do

- Clock in, clock out, breaks, from the web or a fixed terminal link.
- Shifts, tolerances, day and mixed schedules, overtime detection against the federal labour limits.
- Corrections as **new records** with author and reason — never a silent edit.
- Per record: SHA-256 hash and time-stamp token; downloadable evidence bundle; offline verifier.
- Re-stamping of already-stamped records, as the norm contemplates for extended conservation.
- People, departments, sites and roles; reports by employee, department and period; CSV/XLSX; documented
  HTTP API.
- One instance per customer, PostgreSQL, backups, and a **sealing queue that survives the PSC being down**:
  the record is stored first, sealed when the authority answers.

## Time stamps (RFC 3161)

The sealing core is `src/Timestamp/`. It has no third-party runtime dependency: DER is encoded and decoded
by hand, because the request has to carry the exact structure RFC 3161 defines and because the token has to
be handed on verbatim (NOM-151 A.4.1).

| Class | What it does |
|---|---|
| `TimeStampRequest` | DER of a `TimeStampReq` from a binary hash, the PSC policy OID and an optional nonce; `certReq` asks the PSC for its certificate. |
| `TimeStampResponse` | Parses a `TimeStampResp`: `granted` / `grantedWithMods` / `rejection`, `failInfo`, and the CMS token untouched. |
| `TstInfo` | The five fields of A.4.2 (version, policy, imprint, `serialNumber`, `genTime`); unknown extensions are kept as raw bytes (A.7). |
| `DigestAlgorithm` | SHA-1/256/384/512 with their OIDs; SHA-256 is the default (A.2.3). |

`DerReader` / `DerWriter` (strict DER) and `Oid` are the supporting pieces.

Requirements: PHP 8.2 with `ext-hash`. OpenSSL is only needed to regenerate the test vectors.

```
composer install
composer test      # PHPUnit; no network, no PSC involved
composer fixtures  # regenerates fixtures/ with openssl; see fixtures/README.md
```

Not here yet, by design: HTTP transport to the PSC, verification of the token signature (A.5.1), and the
re-stamping extensions.

## Documents

| File | What it is |
|---|---|
| `docs/SCOPE.md` | Scope of v1, with the norm cited by numeral (in Spanish; it is a decision document). |
| `docs/EVIDENCE.md` | Evidence chain design: append-only ledger, deterministic canonicalization, how the hash is recomputed years later (in Spanish). |

## Development setup

This is **development setup, not an installation**: it prepares the schema, runs the suite and verifies an
existing ledger. There is still no HTTP entry point, no authentication and no reports, so it does not give
you a product a team can clock in with. That is what v1 is for; see the status note above.

Requirements: PHP 8.2 with `pdo_pgsql`, PostgreSQL 16 or newer, Composer.

```sh
composer install
export DATABASE_URL=postgres://user:pass@127.0.0.1:5432/openclockin
php bin/migrate status      # list migrations and whether they are applied
php bin/migrate up          # create the schema
php bin/migrate down --steps=1
php bin/migrate reset       # revert everything
composer test               # the suite creates and drops its own databases
```

To check an existing ledger (mark → canonical document → hash → time stamp):

```sh
OPENCLOCKIN_TSA_CAFILE=/path/to/psc-ca.pem php bin/verify-chain
php bin/verify-chain --punch=<uid> --json
```

`bin/verify-chain` exits with 1 when anything does not add up. Token signatures are checked
with `openssl ts -verify`, not with our own code: if `openssl` is missing or no CA file is
configured, the seal is reported as *not verified* rather than as good.


## Licence

AGPL-3.0. This is a network service: whoever offers it to others has to publish their changes.

## Name

`OpenClockIn` — no trademark conflict found when it was chosen (GitHub, npm and the `.org`/`.com` domains
checked).
