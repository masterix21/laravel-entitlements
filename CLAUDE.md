# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Package overview

`masterix21/laravel-entitlements` — a Laravel package for entitlement management: plans, features, limits, and usage tracking. Built on the Spatie package skeleton (`spatie/laravel-package-tools`). Requires PHP ^8.2 and Laravel 11/12/13.

The domain is fully implemented: plans (with categories and items), licenses grouped under an anchor, usage tracking via pluggable strategies (`SlotStrategy`, `PoolStrategy`, `ComputedStrategy`, `BooleanStrategy`), plan transitions, and an optional Filament plugin. The host app defines a backed enum implementing `Contracts\EntitlementType` (config key `entitlements.type_enum`) that maps each case to a strategy. Public API lives on the `Entitlements` singleton (facade `Facades\Entitlements`). The package is headless: no routes and no authorization.

## Commands

- `composer test` — run the Pest test suite (alias for `vendor/bin/pest`).
- `vendor/bin/pest --filter='test name'` — run a single test.
- `composer test-coverage` — Pest with coverage.
- `composer analyse` — PHPStan (larastan) static analysis; baseline at `phpstan-baseline.neon`, config `phpstan.neon.dist`.
- `composer format` — Laravel Pint code style fixer.
- `composer prepare` — runs Testbench's `package:discover` (runs automatically post-autoload-dump).

## Architecture

- **Service provider**: `src/LaravelEntitlementsServiceProvider.php` configures the package via Spatie's fluent `Package` API (config file, the `entitlement_*` migrations, `entitlements:apply-transitions` command). It also registers the `Entitlements` singleton, validates `entitlements.type_enum` at boot, and loads/publishes JSON translations from `lang/`. Add new migrations/commands here using `hasMigrations()`, `hasCommand()`, etc.
- **Namespace**: `LucaLongo\LaravelEntitlements\` → `src/`; factories at `LucaLongo\LaravelEntitlements\Database\Factories\` → `database/factories/`.
- **Migrations**: stub files in `database/migrations/` ending in `.php.stub` — published to the host app via `vendor:publish --tag="entitlements-migrations"`. Do NOT include `down()` methods in migrations (per user guidelines).
- **Config**: `config/entitlements.php` published with tag `entitlements-config`.
- **Tests**: Pest 4 + Orchestra Testbench 9/10/11. `tests/TestCase.php` wires the package provider, the optional Filament/Livewire providers, and the factory namespace resolver. `tests/Pest.php` configures the base test case. Suites: `tests/Feature/` + `tests/ArchTest.php`.
- **Workbench**: dev-only app at `workbench/app/` (namespace `Workbench\App\`) for Testbench-based integration scenarios; provides the `TestType` enum and the Filament `AdminPanelProvider` used by the tests.
- **Boost guidelines**: `resources/boost/guidelines/laravel-entitlements/core.blade.php` ships AI guidelines for host apps using Laravel Boost — keep it in sync when the public API changes.

## Conventions specific to this repo

- Migrations have no `down()` method.
- The package targets PHP 8.2+ — use modern features (typed properties, constructor property promotion, enums, readonly properties), but nothing beyond 8.2 (no property hooks or asymmetric visibility).
- Follow Spatie Laravel/PHP guidelines (already configured via Pint + Larastan).
