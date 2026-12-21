# ACPS 9.1.0 Agent Guide

**Release date:** December 21, 2026

All code and deployment operations run on Windows/UniServerZ paths such as `C:\UniServerZ\www`.

## Core Rules

- Load `config/env.php` before vendor or framework-specific environment code.
- Never commit `.env`, `config/google/*.json`, photos, logs, CSV sales data, or private keys.
- Use `acps_env()` and `acps_env_bool()` instead of hardcoded location checks.
- Preserve 250ms spacing in network hot-folder moves.
- Card/QR amount formula: `($amt * 1.035) * 1.0675`.
- Cash paid receipts preserve the original whole-dollar amount.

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

## The Pantheon

1. **The Spooler Bouncer**
2. **The Payment Agent**
3. **The Mailer & Darkroom Whisperer**
4. **The Gemicunt Daemon**
