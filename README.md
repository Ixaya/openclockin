# OpenClockIn

Free, open-source time clock for teams working under Mexican law. Every clock-in can be sealed with a
**NOM-151-SCFI-2016** conservation receipt, so a shift can still be proven months later.

> **Status: v1 in progress — the sealing core, the ledger and the clock-in web piece are merged.**
> In `main` today: the RFC 3161 client (`TimeStampReq` builder, `TimeStampResp` and `TSTInfo` parsers,
> tested against DER vectors produced by OpenSSL), the append-only punch ledger with its deterministic
> canonicalization and chain verifier, and the clock-in web piece. Not yet: the sealing queue, reports and
> the PSC integration. **Nothing here is installable as an end-user product yet.**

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

The transport that talks to the PSC and the sealing queue live outside this core (`src/Seal/`,
`bin/seal-worker`): a mark is stored first and sealed when the authority answers, with retries
that survive the PSC being down. See `docs/SEALING.md`.

Not here yet, by design: the scheduled re-stamping (refresh) extensions.

## Documents

| File | What it is |
|---|---|
| `docs/SCOPE.md` | Scope of v1, with the norm cited by numeral (in Spanish; it is a decision document). |
| `docs/EVIDENCE.md` | Evidence chain design: append-only ledger, deterministic canonicalization, how the hash is recomputed years later (in Spanish). |
| `docs/SEALING.md` | Transport to the PSC and sealing queue: states, retry schedule, environment variables, what `bin/seal-worker --status` means (in Spanish). |

## Install and run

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

To seal the marks that are still waiting for the PSC (run it from a timer, once a minute):

```sh
export OPENCLOCKIN_PSC_URL=https://psc.example/tst
export OPENCLOCKIN_PSC_POLICY_OID=1.2.3.4.1
export OPENCLOCKIN_TSA_CAFILE=/path/to/psc-ca.pem
php bin/seal-worker             # one pass over the work that is due
php bin/seal-worker --status    # pending, age of the oldest one, last errors
```

With `APP_ENV=production` the worker refuses to use the local test TSA
(`fixtures/local-tsa`): those tokens are signed with a self-signed certificate and are not
evidence. Without a configured PSC the product says «en cola de sellado», never «sellada».


## Licence

AGPL-3.0. This is a network service: whoever offers it to others has to publish their changes.

## Name

`OpenClockIn` — no trademark conflict found when it was chosen (GitHub, npm and the `.org`/`.com` domains
checked).
