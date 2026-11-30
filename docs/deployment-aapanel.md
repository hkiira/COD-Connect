# Production deployment with aaPanel

GitHub Actions connects to aaPanel over SSH on pushes to `main` and runs `scripts/deploy.sh main` in the server checkout.
The same workflow supports a manual run from `main`. It deploys the latest commit on `origin/main` when it runs.

## One-time server setup

1. Create a dedicated Linux user such as `codconnect-deploy` with Bash and regular user privileges. Give it ownership
   of an empty project directory such as `/www/wwwroot/codconnect`. Use a reachable SSH port for the GitHub-hosted runner.
2. For a private repo, create an SSH key as `codconnect-deploy` on the VPS and add its public key under **GitHub → Settings
   → Deploy keys** with read-only access. Verify GitHub's host key on the VPS before the first clone. As the deploy user,
   clone `git@github.com:hkiira/COD-Connect.git` into the project directory. Once the workflow is on `main`, make sure the
   checkout contains the updated `scripts/deploy.sh` before configuring Actions. [GitHub SSH fingerprints](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/githubs-ssh-key-fingerprints)
3. Set the aaPanel site document root to the Laravel `public` directory. Select PHP 8.4 for the site and check that
   `/www/server/php/84/bin/php -v` reports at least PHP 8.4.1 for the current `composer.lock`. Install Composer, `flock`
   (available in `util-linux`) and `setfacl` (available in `acl`).
4. For a migration, restore the production database, `.env`, `storage/app`, Passport keys under `storage/oauth-*.key`
   and any existing files in `public/qrcodes`. Use the original `APP_KEY` so stored credentials can be decrypted. Update
   the database connection and paths for this VPS, and set `APP_ENV=production` and `APP_DEBUG=false`. For a fresh install,
   configure `.env` from `.env.example` and generate Laravel and Passport keys once.
5. Give both the deploy user and the aaPanel PHP user runtime access. Run these commands as a server administrator from
   the project directory, using the actual PHP user if it differs from `www`.

   ```bash
   deploy_user=codconnect-deploy
   web_user=www
   sudo install -d -m 755 -o "$deploy_user" -g "$deploy_user" public/qrcodes
   sudo setfacl -R -m "u:$deploy_user:rwX,u:$web_user:rwX" storage bootstrap/cache public/qrcodes
   sudo find storage bootstrap/cache public/qrcodes -type d \
       -exec setfacl -m "d:u:$deploy_user:rwx,d:u:$web_user:rwx" {} +

   for file in .env storage/oauth-*.key storage/app/google/credentials.json; do
       [ -f "$file" ] || continue
       sudo chown "$deploy_user:$deploy_user" "$file"
       sudo setfacl -b "$file"
       sudo chmod 600 "$file"
       sudo setfacl -m "u:$web_user:r--" "$file"
   done
   ```

6. Once the new site is live, run this in **aaPanel → Cron → Shell Script** every minute. The scheduler imports
   WooCommerce orders and starts the WooCommerce and Afra queue workers.

   ```bash
   cd /www/wwwroot/codconnect && /www/server/php/84/bin/php artisan schedule:run
   ```

## Configure GitHub Actions

Generate a dedicated key for GitHub Actions to connect to the VPS. On a trusted workstation, choose an unused key path.

```bash
ssh-keygen -t ed25519 -N '' -C codconnect-actions -f ~/.ssh/codconnect-actions
```

Append the `.pub` key, prefixed by `restrict `, to `~/.ssh/authorized_keys` for `codconnect-deploy` on the VPS. Set
permissions to `700` on its `.ssh` directory and `600` on `authorized_keys`. For the known-hosts value, read the VPS's
public SSH host key from the aaPanel terminal using the exact host set in `AAPANEL_HOST`.

```bash
sudo awk -v host='203.0.113.10' '{ print host, $1, $2 }' /etc/ssh/ssh_host_ed25519_key.pub
```

Replace the example address with the VPS IP or hostname. For a custom SSH port, use the corresponding known-hosts
format, such as `host='[203.0.113.10]:2222'`. Use the active SSH host public key if the server uses a different key file.

In the GitHub repo, open **Settings → Secrets and variables → Actions** and add the following repository secrets.

| Secret | Value |
| --- | --- |
| `AAPANEL_HOST` | SSH hostname or public IP of the new VPS |
| `AAPANEL_SSH_KEY` | Full private key `codconnect-actions` generated on the workstation |
| `AAPANEL_KNOWN_HOSTS` | Full known-hosts line from the VPS terminal |

Add these under **Variables** on the same page. [GitHub Actions secrets documentation](https://docs.github.com/en/actions/how-tos/write-workflows/choose-what-workflows-do/use-secrets)

| Variable | Value |
| --- | --- |
| `AAPANEL_APP_PATH` | Required absolute Laravel project path, for example `/www/wwwroot/codconnect` |
| `AAPANEL_USER` | Optional SSH username, defaults to `codconnect-deploy` |
| `AAPANEL_PORT` | Optional SSH port, defaults to `22` |
| `AAPANEL_PHP_BIN` | Optional PHP CLI executable, defaults to `/www/server/php/84/bin/php` |

Open **Actions → Deploy CODConnect to aaPanel → Run workflow** and select `main` to verify the first deployment. The log
shows the deployed commit. Check the site and `php artisan schedule:list` with the aaPanel PHP binary.

## Deploying manually and rolling back

To deploy from the VPS terminal, connect as the deploy user and run this in the application directory.

```bash
PHP_BIN=/www/server/php/84/bin/php bash scripts/deploy.sh main
```

The script locks the checkout during a deployment, checks tracked changes, fast-forwards from GitHub, installs PHP
dependencies, runs migrations and rebuilds the Laravel caches. Resolve any tracked server changes before retrying.
To roll back an app change, revert the release commit on `main` and let Actions deploy the revert. Plan database
rollback separately if the release changes the schema.

## Database maintenance after a deploy or a restore

The order, product and catalog indexes live in idempotent migrations (they skip
what already exists). After a restore from a dump, or on a first deploy, run:

```bash
php artisan migrate --force
```

If a dump taken before these migrations is restored, the indexes on `orders`
(`account_id, order_status_id, created_at`, `account_id, code`, `shipping_code`,
`pickup_id, order_status_id`) and `order_comment` disappear and the order list
becomes slow; running the command above recreates them. On a large table the
first run can take about 15 seconds.

Data repair commands are dry runs unless `--apply` is passed:

| Command | Purpose |
| --- | --- |
| `php artisan orders:backfill-type` | Mark old returns/exchanges with `type = 'return'`. |
| `php artisan orders:dedupe-codes --since=YYYY-MM-DD` | List duplicate order codes; `--apply` renames them (changes visible codes). |

## WooCommerce control panel

Stores are configured in the app (WooCommerce → Stores): URL, REST keys (stored encrypted), defaults and
auto-import. The keys are no longer read from `.env` by the screens. After deploying:

1. `php artisan migrate --force` creates the `woocommerce_*` tables.
2. For an installation that used the single store of the `.env` file, run once (dry run first):

   ```bash
   php artisan woocommerce:migrate-legacy --account=<account id that owns the store>
   php artisan woocommerce:migrate-legacy --account=<account id> --apply
   ```

   It creates the store from `WOOCOMMERCE_BASE_URL` / `_CONSUMER_KEY` / `_CONSUMER_SECRET`, copies the variation
   ids kept in `product_variation_attribute.meta` and the order ids kept in `orders.meta` into the link tables
   (the old columns are left untouched) and seeds the status mapping.
3. The scheduler (`php artisan schedule:run` every minute, already needed for Afra) now runs:
   - `wc:sync-stores` every 5 minutes: imports the new, fully matched orders of the stores that have auto-import on;
   - a worker for the `woocommerce` queue every minute: the automatic status pushes are queued by the order
     observer, so a slow store never slows the screen that changed a status. Failures are retried 3 times and
     listed in WooCommerce → Activity, where they can be retried by hand.
4. Statuses are pushed back only for the statuses switched on in WooCommerce → Status mapping.

The old `wc:sync-processing-orders` command and the `api/woocommerce/{model}` proxy are removed. The REST keys
that used to be written in the code are still in the git history: **rotate them in WooCommerce**. The remaining
one-off importer (`ImportController`) reads its keys from `WOOCOMMERCE_IMPORT_KEY` / `WOOCOMMERCE_IMPORT_SECRET`,
and `OldSysController` from the `WOOCOMMERCE_*` variables.
