# ACPS 9.1.0 Copilot Instructions

- Work only inside `C:\UniServerZ\www\Master` for the clean release.
- PHP 8.3, Windows/UniServerZ paths, session carts, AJAX modals.
- Load `config/env.php`; use `acps_env()` and `acps_env_bool()`.
- Card/QR: `($amt * 1.035) * 1.0675`; cash: preserve whole-dollar amount.
- Parse cart codes with `explode('-', $order_code)`.
- Never commit credentials, `.env`, photo/runtime data, or service-account JSON.
