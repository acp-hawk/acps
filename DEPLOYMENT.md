# ACPS 9.1.0 Deployment

1. Copy the release to `C:\UniServerZ\www`.
2. Run `scripts\init-location.bat hawksnest`, `moonshine`, or `zipnslip`.
3. Review `.env`; set LAN host and location-specific Square credentials.
4. Run `composer install --no-dev --no-interaction`.
5. Securely install `config/google/service-account.json` or upload it in Admin.
6. Verify the location Drive folder and send a test email.
7. Verify the face-worker health endpoint and kiosk checkout.
8. For Hawk's Nest, set Fireside `MASTER_HOST` to the LAN server IP.
