# Accounting
Účetnictví – PHP 8.5, Nette 3.3, MariaDB.

## Lokální vývoj (Docker)

```sh
docker compose up -d --build
```

Při prvním startu se automaticky spustí `composer install` a vytvoří se `config/local.neon` z `config/local.neon.dist`.

| Služba  | URL / přístup |
|---------|---------------|
| Aplikace | http://localhost:8080 (Tracy zapnutá přes `NETTE_DEBUG=1`) |
| Adminer  | http://localhost:8081 (server `db`, user/heslo `accounting`/`accounting`) |
| MariaDB  | `localhost:3306` (root heslo `root`) |

Užitečné příkazy:

```sh
docker compose exec app composer install
docker compose exec app vendor/bin/phpstan analyse
XDEBUG_MODE=debug docker compose up -d   # zapne Xdebug (trigger mode)
docker compose down -v                   # smaže i data DB
```

SQL soubory v `database/init/` se spustí při prvním vytvoření DB (prázdný volume).

## Deployment

Push do větve `main` → GitHub Actions (`.github/workflows/deploy.yml`):

1. `.github/scripts/build-release.sh` sestaví „plochý“ release (FTP účet míří přímo do webrootu `/subdom/account/`):
   ```
   index.php, .htaccess, favicon.ico, robots.txt   ← obsah www/
   app/ config/ vendor/ temp/ log/                 ← každá s .htaccess „Require all denied“
   ```
2. vygeneruje `config/local.neon` ze secrets `DB_SERVER`, `DB_NAME`, `DB_USERNAME`, `DB_PASSWORD`
3. nahraje `build/` přes FTP (`FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`) – inkrementálně
4. smaže `temp/cache` na serveru

Volitelná repository **variable** `FTP_PROTOCOL` (`ftp` | `ftps`, výchozí `ftp`).

Release lze lokálně sestavit: `docker compose exec app .github/scripts/build-release.sh`.
