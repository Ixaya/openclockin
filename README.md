# OpenClockIn

Free, open-source time clock for teams working under Mexican law. Every clock-in can be sealed with a
**NOM-151-SCFI-2016** conservation receipt, so a shift can still be proven months later.

> **Status: scope agreed, no code yet.** This repository holds the decision documents while the first
> milestone is built. Nothing here is installable.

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

## Licence

AGPL-3.0. This is a network service: whoever offers it to others has to publish their changes.

## Name

`OpenClockIn` — no trademark conflict found when it was chosen (GitHub, npm and the `.org`/`.com` domains
checked). The repository is private until the first milestone exists.
