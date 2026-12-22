# ACPS 9.1.0 Copilot Instructions

- The repository root `C:\UniServerZ\www` is the master project and clean release; do not expect or create a `Master` subfolder.
- The Google CA bundle is `C:\UniServerZ\www\cacert.pem`.
- PHP 8.3, Windows/UniServerZ paths, session carts, AJAX modals.
- Load `config/env.php`; use `acps_env()` and `acps_env_bool()`.
- Card/QR: `($amt * 1.035) * 1.0675`; cash: preserve whole-dollar amount.
- Parse cart codes with `explode('-', $order_code)`.
- Never commit or disclose credentials, `.env`, photo/runtime data, or service-account JSON. Never print secret values in logs or responses; rotate credentials if exposed.
