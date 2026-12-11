# Dawat — notes for AI assistants

Homemade-food marketplace for Dhaka. Laravel 13 + MySQL 8 API (`/api/v1`), Vue 3 PWA in `resources/js`, Filament 5 admin at `/admin`. The product owner writes in Bangla; all user-facing text is Bangla.

## Rules

- Branches and deploys (owner's rule, 29 Nov): start every task from the latest `origin/main` (`git fetch origin main` first — other threads ship to main all day), one branch per feature, PR straight to `main`. Merging to `main` deploys production; the Deploy workflow then brings `develop` up to `main` and deploys staging (staging.dawat.cloud), so live and staging stay the same. Use `develop` for something first only when the owner says so; never leave `develop` behind `main`.
- One commit per feature, message `feat(F<n>): …`. Feature numbers are shared by every thread: right before committing, take the next free number from README → MVP ফিচার *and* `git log origin/main --oneline | grep -o 'F[0-9]*' | sort -V | tail -1`, and add the README row in the same commit.
- Run `vendor/bin/pint` and `php artisan test` before committing. Tests need MySQL (spatial functions); `phpunit.xml` points at the `dawat_test` database.
- Never expose a kitchen's or post's `location` (lat/lng) in any API response. Send rounded distances only. Exceptions (owner's decisions): the area manager on an office round gets the map link to each cook's house and the office on that round (`OfficeRounds::forShahidar`, F95), and the area manager of a box gets the map link to that cook's house and that customer's home pin on his day's list (`ShahidarController::row`), and the area manager on a box round gets the map link to each of his cooks on it (`BoxRounds::view`, owner 3 Dec) — nobody else.
- Money is integer paisa (`price_paisa`).
- Phone numbers are stored normalised as `01XXXXXXXXX` via `App\Support\PhoneNumber`.
- New SMS gateways implement `App\Services\Otp\OtpSender` and are bound in `AppServiceProvider` by `OTP_DRIVER`.
- Locations: `App\Support\Geo\GeoPoint` + `App\Casts\AsGeoPoint`; MySQL stores SRID 4326 points as X=longitude, Y=latitude.
- Enums in `app/Enums` carry Bangla labels (`label()`) and Filament badge colours.
- Never commit secrets. Deploy credentials live in GitHub Actions secrets; production settings in `/var/www/dawat/shared/.env`.
- Chat bots (Messenger now, WhatsApp later) know only what is in `bot_facts` (admin → "বটের জ্ঞান", `App\Models\BotFact::promptText()`). Whenever a feature changes what cooks, customers or shahidars are told, add or update its rows in a migration in the same commit, written in Bangla.
- Office-round travel times come from `App\Services\Routing\TravelTimes` (our own OSRM on the server, `deploy/setup-osrm.sh` + the "Build road map" workflow; straight-line fallback). Never call paid map APIs (Google Routes etc.) — owner's decision, 1 Dec.
- Test phone numbers (owner, 3 Dec; roles changed 11 Dec) — staging/local test and training people always follow this, counting up from 1 (`01X000000NN`): admin `0130000000x`, delivery men (area managers) `0140000000x`, Customer Experience `0150000000x`, Operation Head `0160000000x`, cooks `0170000000x`, customers `0180000000x`. Training sets: `php artisan demo:training ops|cx|delivery` (staging only; workflow "Training demo (staging)") — `App\Services\Training\TrainingDemo`. Staff log in to the admin panel with phone or email.
