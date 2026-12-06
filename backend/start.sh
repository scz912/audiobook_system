#!/bin/sh
# How the backend starts on Railway (railway.json and nixpacks.toml both run
# this, so it works with either builder - Railpack ignores nixpacks.toml).
#
# 1. Update the database. If this fails, stop: don't serve a half-migrated app.
# 2. Put the shipped media in place and link storage so pictures and audio
#    can be reached.
# 3. In the background:
#    - the queue worker, which draws AI book pictures (QUEUE_CONNECTION=database);
#    - music:analyse, which tags background music the AI hasn't heard yet;
#    - books:draw-defaults, which draws the default books' missing pictures
#      (retried a few times, so a run cut short finishes by itself).
#    Their output goes to the Deploy Logs (and storage/logs), so errors show.
# 4. Serve the app on Railway's port.

php artisan migrate --force || exit 1

# Media that ships with the app (built-in music, older pictures) is kept in
# storage/app/seed, because a Railway Volume mounted on storage/app/public
# hides whatever the repo put there. Copy in what's missing (never overwrite).
mkdir -p storage/app/public
cp -Rn storage/app/seed/. storage/app/public/ 2>/dev/null || true
php artisan storage:link || true

php artisan queue:work --sleep=1 --tries=1 --timeout=1800 &
(php artisan music:analyse --retag 2>&1 | tee storage/logs/music-analyse.log) &
# Missing pictures: the default books' (books:draw-defaults), then any
# book's (books:draw-missing: AI books whose pictures failed, say when the
# image credit ran out, and pictures whose files were lost). Tried again
# every 15 minutes for the first 1.5 hours, so a run cut short finishes by
# itself. Once every picture exists a try only checks: no Gemini requests.
(for attempt in 1 2 3 4 5 6; do
  php artisan books:draw-defaults 2>&1 | tee -a storage/logs/draw-defaults.log
  php artisan books:draw-missing 2>&1 | tee -a storage/logs/draw-missing.log
  sleep 900
done) &

# Several workers so one slow request (like making a story) doesn't hold up the rest.
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}"
exec php artisan serve --host 0.0.0.0 --port "${PORT:-8080}"
