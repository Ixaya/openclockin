# OpenClockIn

Free, open-source time clock for teams working under Mexican law. Every clock-in can be sealed with a
**NOM-151-SCFI-2016** conservation receipt, so a shift can still be proven months later.

> **Status: v1 — packaged, not yet tagged.** All the v1 pieces are merged: the HTTP layer with
> sessions and roles, `POST /fichar` writing to the ledger with the database clock, the sealing
> queue and the RFC 3161 transport, the period report with CSV, punch corrections, the Nuxt
> interface on top of the PHP API, and the packaging in this repository
> (`docker-compose.yml`, `Dockerfile`, `.env.example`). «Installable» is not declared here: it is
> demonstrated by the third-party install trial, and the `v0.1.0` tag is issued only when that
> trial passes. Until then, treat what is on `main` as the release candidate.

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
| `docs/ANCHORING.md` | Public anchoring (OpenTimestamps, transparency logs) as **additional evidence, never a NOM-151 constancia**: levels, what travels (the hash and nothing else), offline verification, irreversible activation (in Spanish). |
| `docs/ALTERNATIVO.md` | Alternative register (STPS Séptima VI): offline kiosk queue, signed contingency file, idempotent incorporation keeping the original hour, and the clock-skew declaration (in Spanish). |

## Install and run

### The short way: four containers

Requirements: Docker with Compose v2. Nothing else — PHP, Node and PostgreSQL live in the
images.

```sh
git clone --branch v1 <this repo> openclockin && cd openclockin
cp .env.example .env && chmod 0600 .env    # change the marked secrets
docker compose up -d                       # builds and starts
docker compose ps                          # wait until everything is (healthy)
```

The Compose project name is **not fixed in `docker-compose.yml`**: it comes from the
directory you clone into (here, `openclockin`), so its containers, network and data volume
are named after it (`openclockin_db-data`). That is deliberate: a second installation on the
same host must not adopt the first one's project and recreate its containers. To coexist
with an installation already named `openclockin`, clone into another directory or pick the
name yourself — and use the same `-p` in every command:

```sh
git clone --branch v1 <this repo> openclockin-2 && cd openclockin-2
docker compose -p openclockin-2 up -d      # volume: openclockin-2_db-data
```

What you get, and where:

| Service | What it is | Reachable from outside? |
|---|---|---|
| `db` | PostgreSQL 17, data in a volume named after the Compose project | no |
| `php` | php-fpm with the HTTP layer (`public/index.php`) | no |
| `nginx` | the only public door, on `${OPENCLOCKIN_PORT}` (8080 by default) | yes |
| `web` | the Nuxt/Nitro interface (SSR) | no |

The entry screen answers at `http://localhost:8080/entrar` and the health of the whole chain
(nginx → php → db) at `http://localhost:8080/salud`. TLS is not included: put whichever
reverse proxy you already run in front, and it must send `X-Forwarded-Proto: https` so the
session cookie comes out `Secure`.

The first administrator, once the stack is healthy:

```sh
docker compose exec -e OPENCLOCKIN_ADMIN_PASSWORD='<a long password>' php \
    php bin/seed-admin --code=admin --name="Administración"
```

`bin/seed-admin` is idempotent: run it again and it says the account already exists and
changes nothing. Then create the site and the people from `/admin/centros` and
`/admin/trabajadores` with that account.

The database is migrated by the `php` container on start (`deploy/php/bootstrap.php`): it
waits for PostgreSQL, applies whatever migrations are missing and says so in
`docker compose logs php`. Migrations already applied are skipped, each one runs in its own
transaction, and the container's healthcheck fails while any migration is pending — so a
`docker compose down && docker compose up` never applies half a migration.

Data lives in the volume: `docker compose down` keeps it, `docker compose down -v` deletes
it.

### Sealing

**Without a contracted PSC (Prestador de Servicios de Certificación) this installation
works and records punches, but issues no valid time evidence.** Marks stay «en cola de
sellado» and the screen says so; nothing pretends otherwise. The startup log says it too.

With a PSC, put `OPENCLOCKIN_PSC_URL`, `OPENCLOCKIN_PSC_POLICY_OID` and
`OPENCLOCKIN_PSC_CAFILE` in `.env`, plus `OPENCLOCKIN_TSA_CAFILE` for verification, and run
the queue from a timer (once a minute):

```sh
docker compose exec php php bin/seal-worker --status
docker compose exec php php bin/seal-worker
```

The queue is not a fifth container on purpose: whether it runs, how often, and on which
schedule is a deployment decision, not something the package should impose.

### The long way: without Docker

Requirements: PHP 8.2 with `pdo_pgsql`, PostgreSQL 16 or newer, Composer, and — for the
interface — Node 20 or newer.

```sh
composer install
export DATABASE_URL=postgres://usuario:CLAVE@127.0.0.1:5432/openclockin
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

To register a sealing provider and pick it for this instance (the list is the source of
truth; a bare URL is never accepted):

```sh
php bin/seal-provider --list                    # who is registered, who is active, who passed
php bin/seal-provider --add=seguridata.json      # register (never active on creation)
php bin/psc-conformance --provider=seguridata    # seal a synthetic record and verify it
php bin/seal-provider --activate=seguridata      # choose it for this instance
```

A provider only reaches production after `bin/psc-conformance` passes against its **test**
endpoint and `openssl ts -verify` accepts the token with **that provider's** certificate chain.
Each seal stores the chain it was issued under, so `bin/verify-chain` keeps verifying old seals
after the instance moves to another PSC (`docs/SEALING.md` §5, in Spanish).

To seal the marks that are still waiting for the PSC (run it from a timer, once a minute):

```sh
export OPENCLOCKIN_PSC_URL=https://psc.example/tst
export OPENCLOCKIN_PSC_POLICY_OID=1.2.3.4.1
export OPENCLOCKIN_TSA_CAFILE=/path/to/psc-ca.pem
php bin/seal-worker             # one pass over the work that is due
php bin/seal-worker --status    # pending, age of the oldest one, last errors
```

Those variables are the path for an installation with **no** provider registered; once one is
active in the registry, its row wins and the `OPENCLOCKIN_PSC_*` variables are not read.

With `APP_ENV=production` the worker refuses to use the local test TSA
(`fixtures/local-tsa`): those tokens are signed with a self-signed certificate and are not
evidence. Without a configured PSC the product says «en cola de sellado», never «sellada».


## Alternative register (no network)

When the kiosk has no network, the mark is kept in the terminal's own storage with the time of
its **last synchronized reference clock**, signed, and marked as `alternative`. It is
incorporated later through the normal ledger path, **once** per event id, keeping the original
`occurred_at`; the incorporation time and the terminal's declared clock skew stay recorded.
`bin/verify-chain` verifies these marks like any other.

```sh
export OPENCLOCKIN_ALTERNATIVE_KEY='<long secret>'   # HMAC per event, required
export OPENCLOCKIN_ALTERNATIVE_TOKEN='<long secret>' # authorizes the terminal endpoint
php bin/import-alternativas --file=contingencia.json # or .csv, signed, idempotent
```

`POST /api/alternativos` takes `{"eventos": [...]}` with `X-Terminal-Token`; the export
`GET /registro.csv` / `GET /registro.json` is the Disposición Cuarta document and declares
`origen_registro` (`en_linea` / `alternativo`) plus the clock skew. Details in
`docs/ALTERNATIVO.md`.

## Licence

AGPL-3.0 (`LICENSE` at the root). This is a network service: whoever offers it to others has
to publish their changes.

§13 is part of the packaging, not a formality: the interface carries a visible link to the
source of the version being served (footer, every screen), and it is configurable —
`OPENCLOCKIN_SOURCE_URL` for the PHP screens, `NUXT_PUBLIC_SOURCE_URL` for the Nuxt one. If
you modified OpenClockIn, point both at **your** copy with your changes: that is what the
licence asks of you.

The shipped default is `https://github.com/Ixaya/openclockin`, the public repository of this
package: it answers without an account, so the link really delivers the source. A URL that
lands on a login screen, a private tracker or a 404 does not satisfy §13 — check with
`curl -L` that what you configure returns the code.

## Name

`OpenClockIn` — no trademark conflict found when it was chosen (GitHub, npm and the `.org`/`.com` domains
checked).
