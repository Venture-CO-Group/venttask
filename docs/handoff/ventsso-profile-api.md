# Handoff → ventSSO: profile write API for apps (ventTask H42) + erasure confirmations (H19)

Owner decisions 2026-12-01 (ventTask HUMAN-QUEUE H42, H19). To be done from a Claude Code session opened in
the `ventsso` repo. **First re-check everything below on `origin/master`** — the facts were read from a local
branch (`feat/v1.10-quick-account`, CHANGELOG 1.9.0 + Unreleased) while ventTask assumes v1.11.

## Decisions
- **Auth model: a narrow admin key** (not a user-token `/me` endpoint) — ventTask stores no user tokens.
- **ventSSO owns time zone and language** for the whole family; apps read them from claims and write them
  back through this API.
- Photo upload is **not** part of this: storage belongs to ventVault (`TODO ventVault`); no ventSSO S3 upload.

## 1. Extend `PATCH /api/admin/v1/users/{id}` (additive within /v1)
- **New scope `admin:users:profile:write`**: profile fields only; cannot disable, enable or end sessions.
- **Bound to the key's client**: the key may write only users who have a token or `client_roles` row for the
  key's client (same query as `DsarService` uses), otherwise `404`. `is_admin` users → `403 administrator_account`
  (as `disable`).
- **Payload** (all `sometimes`): `name` (1–255), `display_name` (nullable ≤255 → `users.display_name`),
  `locale` (one of `localization.supported`), `zoneinfo` (nullable IANA id; new `ClaimValidators` name
  `timezone` = `in_array($v, DateTimeZone::listIdentifiers())`; catalog claim, scope `profile`, source
  `attribute`), `job_title`, `department` (nullable ≤120; catalog claims under a new `venture:work` scope,
  not sensitive). `reason` stays required.
- **Concurrency / idempotency**: new `users.profile_version` int, bumped on every profile write (account page
  too); `ETag: "<version>"` on `GET /users/{id}` and on the PATCH response; `If-Match` on PATCH → `409` with the
  current `UserResource` on mismatch, accepted when absent (backward compatible). `IdempotentRequest`
  middleware on PATCH too (same key scoping as POST).
- **Output**: `UserResource` gains `display_name`, `zoneinfo`, `job_title`, `department`, `version` (add-only).
- **Claims**: `zoneinfo` (profile scope) and `nickname` = `display_name` in userinfo and the ID token;
  `job_title`, `department` under `venture:work`. The `venttask` client requests `venture:work`.
- **Audit / webhook**: masked before/after audit as today; `user.updated {user, fields}` on every profile
  write incl. the account page — check that catalog attribute names land in `fields`.
- **Return URL**: `/account/profile` and `/account/security` accept `return_to` through the existing
  `ReturnTo` allowlist (registered client origins).

**Tests (Pest)**: no scope → 403; profile scope cannot `disable` (403); other client's user → 404; admin
user → 403; bad `zoneinfo` → 422; `If-Match` mismatch → 409 with current state; same `Idempotency-Key` twice →
one write, one audit row, one `user.updated` delivery; `fields` = exactly the changed fields; userinfo exposes
`zoneinfo` / `nickname` / `job_title` only with the right scope + consent; the masked audit holds no raw values.

## 2. Erasure (H19) — confirmations, optional changes
ventTask already handles `user.deleted` (from `dsar.erased`). It adds a nightly reconcile (behind a flag) that
calls `GET /api/admin/v1/users/{id}` and treats `404` as erased. Please:
- (a) If master has any admin-side user deletion / anonymisation, route it through `DsarService::erase` so it
  also emits `user.deleted`. Test: exactly one `user.deleted` delivery with `data = {user}`.
- (b) Confirm `GET /users/{id}` returns `404` for an erased user (not 200 with a soft-deleted record), and that
  `admin:users:read` can be granted to the `venttask-prod` key.

## Human steps after release (owner)
- Grant the ventTask key `admin:users:profile:write` and `admin:users:read`.
- ventTask: flip `VENTSSO_PROFILE_API_LIVE` (already true) stays; new `VENTSSO_RECONCILE_LIVE=true` — the owner
  flips it.
- Make sure the global webhook endpoint (`user.deleted`, `user.updated`, `organization.member.*`) and
  `VENTSSO_WEBHOOK_SECRET` are set in production (HUMAN-QUEUE H33).

## ventTask side after the release
Extend `SSO_WRITABLE` in `VentSsoIdentityDirectory` (display_name, zoneinfo, job_title, department), send
`If-Match` (409 → `VersionConflict` with ventSSO's state), the new scope, Fake driver + contract tests.
