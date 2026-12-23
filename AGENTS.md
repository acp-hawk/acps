# ACPS 9.1.0 Agent Guide

**Release date:** December 21, 2026

The repository root `C:\UniServerZ\www` is the master project and clean release; there is no `Master` subfolder. All code and deployment operations run from this root on Windows/UniServerZ.

## Core Rules

- The application runs on Windows/UniServerZ with PHP 8.3. Load `config/env.php` before Composer or framework code.
- Use `acps_env()` and `acps_env_bool()` for configuration reads; do not hardcode location checks.
- Use the root `cacert.pem` for Google API TLS requests.
- Preserve the card/QR amount formula `($amt * 1.035) * 1.0675`; cash receipts retain the original whole-dollar amount.
- Parse cart codes with `explode('-', $order_code)`.
- Preserve required 250 ms spacing in network hot-folder moves. Check the specific call path before changing delays; distinct paths may intentionally use longer waits.
- Never commit or disclose `.env`, `config/google/*.json`, photos, runtime data, logs, CSV sales data, or private keys. Never print secret values in logs or responses; rotate credentials if exposed.
- Before pushing, verify the current branch and `origin` URL. Never rewrite history or force-push unless the user explicitly requests it.

## Architecture and References

- PHP pages and endpoints implement the kiosk/site and payment workflows; `electron-main.js` is the desktop shell, not the PHP backend.
- The Electron app and `face-worker` have separate Node dependency trees. See [face-worker/AGENTS.md](face-worker/AGENTS.md) before changing or running the worker.
- Use [README.md](README.md) for location setup and environment configuration. Treat `docs/AGENTS.md` and ACPS 9.0 documents as historical; verify operational claims against current code.

## Validation

- The root `npm test` script is a placeholder that exits with an error; it is not a test suite.
- `tests/run_tests.php` calls live localhost endpoints, including checkout, QR generation, and spooler actions. Run it only against an isolated test instance with user authorization; never treat it as a harmless unit test or run it against an active kiosk.
- Choose focused validation for the changed component. Do not start a second long-running worker when its port is already serving the worker.

## Key Components

1. `config/api/checkout.php`
2. `config/api/order_action.php`
3. `config/api/square_cash_sync.php`
4. `scripts/backfill_square_cash.php`
5. `config/api/google_cloud_service.php`
6. `config/api/google_admin_api.php`
7. `gmailer.php`
8. `face-worker/worker.js`
9. `electron-main.js`
