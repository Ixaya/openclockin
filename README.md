# OpenClockIn

Free, open-source time clock for teams working under Mexican law. Every clock-in can be sealed with a
**NOM-151-SCFI-2016** conservation receipt, so a shift can still be proven months later.

> **Status: scope agreed, first milestone in progress.** The append-only ledger, its
> deterministic canonicalization and the chain verifier exist and are tested; the clock UI,
> the RFC 3161 client and the sealing queue are not merged yet. Nothing here is installable
> as an end-user product.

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

## Documents

| File | What it is |
|---|---|
| `docs/SCOPE.md` | Scope of v1, with the norm cited by numeral (in Spanish; it is a decision document). |
| `docs/EVIDENCE.md` | Evidence chain design: append-only ledger, deterministic canonicalization, how the hash is recomputed years later (in Spanish). |

## Running it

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
checked). The repository is private until the first milestone exists.
