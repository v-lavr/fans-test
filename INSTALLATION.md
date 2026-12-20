# FansAPI local installation

## Setup

1. From the project root, install dependencies and configure a fresh checkout.

   ```sh
   composer install
   npm ci --omit=dev
   cp -n .env.example .env
   php artisan key:generate
   ```

2. Set db creds in `.env` before starting MySQL. Keep `PROFILE_PROVIDER=scraper` for live requests or use `fixture` for the offline test.

3. Run `docker compose up -d`. 

   ```sh
   php artisan config:clear
   php artisan migrate
   php artisan db:seed --class=LocalUserSeeder
   ```

4. Run each command in a separate terminal.

   ```sh
   php artisan horizon
   php artisan schedule:work
   php artisan serve
   ```

5. [Sign in locally](http://127.0.0.1:8000/login), add `madison420ivy` and refresh the page to check the latest successful update.


## Components

- PHP 8.4
- Laravel 13, Blade, Horizon, Scout
- Node.js and npm for `@imperatrona/onlyfans-scraper`
- Docker Compose for MySQL 8.4 and Redis 7