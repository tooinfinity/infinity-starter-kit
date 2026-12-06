# Package Strategy (Current State)

## Purpose

Infinity Starter Kit is a Laravel application template published for `composer create-project`, not a reusable Laravel library. It provides a working Laravel, Inertia, and React application plus an installer that removes optional features the new project does not select.

This document describes the implementation currently in this repository. It does not describe proposed or removed features.

## Architecture

- `App\Chisel\FeatureRegistry` is the source of truth for feature metadata and pruning paths.
- `chisel.php` connects the registry to Laravel Chisel and runs installer orchestration.
- Runtime business logic remains in application code; installer-only code is removed from generated projects.
- Feature requests own validation and authorization; controllers delegate to actions or queries.
- Generated-project and feature-combination tests verify pruning, dependency cleanup, and application boot/build behavior.

## Optional Modules

The registry currently defines these six optional modules:

| Module | Required modules | Implementation |
|---|---|---|
| `authorization` | — | Spatie Laravel Permission, permission/role enums, request authorization, and the Super Admin gate bypass. |
| `settings` | `authorization` | Application-owned settings model, query, update action, middleware, and UI. |
| `user-management` | `authorization` | Application-owned administration flows using Laravel Data and Spatie Permission. |
| `localization` | — | Locale middleware and UI with `erag/laravel-lang-sync-inertia`. |
| `notifications` | — | Laravel notifications with application-owned preferences, retention, and UI. |
| `audit-trails` | `authorization` | Spatie Activitylog with the application `Activity` model, recording, access control, anonymization, and retention. |

Authentication capabilities are selected separately from optional modules. The available selections are defined in `App\Chisel\Features\AuthFeatures`.

There is no `reporting` module in the current feature registry.

## Dependency Choices

- **Authorization:** `spatie/laravel-permission` provides role and permission storage and checks.
- **Audit trails:** `spatie/laravel-activitylog` provides the activity-log foundation. The application customizes its model, schema, and lifecycle behavior.
- **Settings:** The current small settings surface is implemented in the application; it does not use a settings package.
- **Notifications:** Uses Laravel's notification system and does not add a notification-vendor dependency.
- **Exports/reporting:** No reporting or spreadsheet-export module is included.

Optional dependencies are removed from generated projects when their owning features are not selected. Shared dependencies are retained when another selected feature still requires them.

## Runtime and CI Support

Composer currently requires PHP `^8.5.0` and Laravel `^13.40.0`. The frontend versions and scripts are declared in `package.json` and pinned for installs by `bun.lock`.

The CI database integration matrix runs SQLite, MySQL 8.0, and PostgreSQL 16. CI configures PHP 8.5. Other PHP/Laravel version combinations, MariaDB, and SQL Server are not covered by this matrix; this document makes no compatibility claim for them.

## Persistence and Privacy

- The activity log is stored in `activity_log`, using UUID activity IDs and string-compatible polymorphic subject/causer IDs.
- Audit change values redact credential-like field names before persistence.
- Request context stored in a new audit event is limited to the URL path; query strings are excluded.
- User deletion can anonymize related activity records according to `audit.anonymize_on_delete`.
- User-owned records should follow the application's cascade or explicit-deletion behavior and have regression coverage.

## Verification

The repository's CI workflows cover linting, static analysis, type coverage, unit and feature tests, browser tests, dependency audits, database integration, and generated-project combinations. Use the workflow matrix as the source of truth for verified environments; do not infer support for untested framework or database versions.
