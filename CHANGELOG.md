## v0.7.0

- Use nl.idaas/openid-server ^0.4.4 to preserve requested UserInfo claims during refresh (limosa-io/openid-connect-server#21). Configure `preserve_claims_on_refresh` or bind a scoped transfer policy to restrict transfers.
- Apply Passport's configured access and refresh token lifetimes to OpenID code exchanges and refreshes. Review these settings when upgrading.
- For default storage of explicit claims, run `php artisan vendor:publish --tag=openid-claims-migrations` and `php artisan migrate` after Passport's migrations. Existing columns and custom models are supported. Rollback retains stored data.
- Correct the README and license files to match Composer's LGPL-3.0-only declaration for this release. Include LGPLv3 and GPLv3 texts.
