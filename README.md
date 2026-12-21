# ACPS 9.1.0 - AlleyCat PhotoStation

ACPS is a Windows/UniServerZ event photography kiosk using session carts, AJAX modals, Square/eProcessingNetwork payments, photo spooling, email delivery, facial recognition, and optional Santa/Fireside workflows.

## Configuration

Copy `env-presets/.env.<location>.example` to `.env`, or run `scripts\init-location.bat <location>`. Supported locations: `hawksnest`, `moonshine`, and `zipnslip`.

`config/env.php` loads `.env`, then `.env.local`, before vendor dependencies. It provides `acps_env()`, `acps_env_bool()`, and atomic `acps_update_env_file()` updates.

## Payments

Card/QR totals use `($amt * 1.035) * 1.0675`. Cash paid receipts remain at the whole-dollar sale amount. Paid cash orders can be reported to Square with `source_id: "CASH"` and `ENABLE_SQUARE_CASH_SYNC=true`.

```bat
php scripts\backfill_square_cash.php --date=2026-12-21
php scripts\backfill_square_cash.php --date=2026/12/21 --dry-run
```

## Cloud and Email

The Admin `Cloud & Email Setup` panel manages `config/google/service-account.json`, Google Drive verification, and Gmail SMTP/App Password or OAuth/DWD configuration. The service account email is `hawksnest@acps-hawksnest.iam.gserviceaccount.com`.
