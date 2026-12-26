# Changelog

Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versioning: SemVer.

## [Unreleased]

### Added

- **`GET /health`** — the unified Venture health document ventHub reads (`Content-Type: application/health+json`):
  `{"status":"pass|warn|fail","version":"<image tag>|null","checks":{"database"|"redis"|"search"|"queue":
  [{"status","componentType"}]}}`. `fail` (503) only when the database or Redis is down; Meilisearch (`search`, when
  `SCOUT_DRIVER=meilisearch`) or Horizon (`queue`, when `QUEUE_CONNECTION=redis`) down is `warn` (200). Cached ~10 s,
  rate-limited, outside the web group (no session or cookie), no token, no error messages, hosts or versions.
- `config('app.version')` from `APP_VERSION`; `deploy/compose.prod.yml` sets it to `VENTTASK_TAG` on the `app` service.

### Changed

- **`GET /up`** answers `{"status":"pass"}` as `application/health+json` instead of Laravel's HTML page; still the
  cheap liveness probe for deploy.sh and the container healthcheck (no dependency checks), still up in maintenance mode.
