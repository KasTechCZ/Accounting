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
NETTE_DEBUG=0 docker compose up -d app   # vyzkoušet produkční režim (chybové stránky)
docker compose down -v                   # smaže i data DB
```


## Architektura

- **Uživatel ↔ Společnost je N:N** (`company_users`, role `owner` / `member`). Kdo společnost vytvoří, je `owner`; upravovat ji mohou všichni její členové.
- **Aktuální společnost** drží služba `App\Model\Company\CurrentCompany` (session, při každém čtení ověřuje členství, výchozí = první společnost uživatele). Přepíná se v hlavičce.
- **Presentery přihlášené části** dědí `App\Presentation\Accessory\SecuredPresenter`.
- **Moduly navázané na společnost** (faktury, doklady, …) dědí `App\Presentation\Accessory\CompanyScopedPresenter`:
  - zaručí existenci aktuální společnosti (jinak přesměruje na její vytvoření),
  - v `$this->company` / `getCompanyId()` je aktuální společnost – **všechny dotazy filtrujte podle `company_id`**,
  - po přepnutí společnosti se přesměruje na `default` akci modulu.
- Tabulky modulů mají sloupec `company_id` s FK na `companies(id)` `ON DELETE CASCADE`; facade modulu bere `companyId` v každé metodě (vzor: `CustomerFacade`).
- **Objednávky ↔ faktury** jsou N:N (`invoice_orders`): jedna faktura může pokrýt více objednávek jednoho zákazníka, objednávka může být fakturována po částech (ve formuláři faktury se objednávky připojují ručně). Číslo objednávky `OBJRRRRNNNN`.
- **Náklad ↔ objednávka** je N:1 (`expenses.order_id`): náklad patří nejvýš k jedné objednávce; detail objednávky ukazuje její náklady a zisk (vyfakturováno bez DPH − náklady bez DPH).
- **Náklady – vyčtení dokladu**: po výběru souboru se údaje vyplní samy: ISDOC (samostatný i vložený v PDF) → textová vrstva PDF (heuristiky, vlastní IČO/DIČ se přeskočí) → název dodavatele z ARES podle IČO. Obrázky se jen uloží jako příloha.
- **Náklady**: interní číslo `NRRRRNNNN`; přílohy se ukládají do `storage/expenses/<company>/` mimo veřejný web (`.htaccess` deny, deploy je nepřepisuje) a stahují se přes presenter s kontrolou společnosti.
- **MCP server** (`POST /mcp`, Streamable HTTP, jen JSON odpovědi, bez SSE): token v profilu (`Authorization: Bearer acc_…`, v DB jen SHA-256), oprávnění „jen čtení“ / „čtení i zápis“. Nástroje: společnosti, přehled, zákazníci (+ ARES), faktury, objednávky, náklady, DPH za období, daň z příjmů; zápis: zákazník, faktura, objednávka, vyfakturování objednávek, náklad, úhrady. Vše omezeno na společnosti uživatele tokenu. Připojení (Claude Code): `claude mcp add --transport http ucetnictvi https://<host>/mcp --header "Authorization: Bearer <token>"`. `.htaccess` předává hlavičku `Authorization` i pod FastCGI.
- **Daně**: období podle DUZP (bez něj data vystavení), stornované faktury se nepočítají. KH: doklady nad 10 000 Kč s českým DIČ jednotlivě (A.4/B.2), jinak souhrnně; PO podává KH měsíčně i při čtvrtletním DPH. XML (`App\Model\Tax\EpoXml`, verze formulářů v konstantách) je potřeba ověřit importem v EPO. Daň z příjmů je odhad (bez odpisů, slev, pojištění).
- **PDF faktur** generuje server (dompdf, `Invoice/pdf.latte` – tabulkový layout, font DejaVu Sans); ZIP exportu se streamuje (`zipstream-php`, nepotřebuje `ext-zip`).
- **Faktury**: číslo `RRRRNNNN` v rámci společnosti a roku (= variabilní symbol); údaje dodavatele a odběratele se při uložení kopírují do faktury (JSON), pozdější změny zákazníka fakturu nezmění. Částky se počítají v haléřích (`InvoiceCalculator`), DPH ze součtu základů po sazbách (21 / 12 / 0 %). Neplátce DPH vystavuje fakturu bez DPH.
- Sdílené části „subjektů“ (společnost, zákazník, …): formulářová pole `SubjectFormFields`, normalizace dat `SubjectNormalizer`, validace `CzechIdentifiers`.

### Moduly

| Modul | URL | Poznámka |
|-------|-----|----------|
| Přehled | `/` | aktuální společnost, neuhrazené / po splatnosti, poslední faktury |
| Objednávky | `/objednavky` | přijaté objednávky zákazníků, stavy nová / potvrzená / vyfakturovaná / zrušená, tisk; vyfakturování jedné i více objednávek jednou fakturou |
| Náklady | `/naklady` | přijaté faktury a účtenky: dodavatel, kategorie, částky po sazbách DPH (u neplátce jen celkem), splatnost, úhrada, příloha (PDF / obrázek) |
| Faktury | `/faktury` | vystavení, úprava (jen neuhrazené), kopie, úhrada, storno, tisk / PDF, QR platba |
| Můj profil | `/profil` (odkaz = jméno v hlavičce) | jméno, e-mail (změna vyžaduje současné heslo), změna hesla – odhlásí ostatní zařízení; přehled mých společností a rolí |
| Export | odkazy pod seznamem faktur a nákladů | za „vše“ nebo rok (jen roky s doklady, podle DUZP / data vystavení): CSV, nebo ZIP s CSV a doklady (faktury v PDF, přílohy nákladů) |
| Daně | `/dane` | DPH po obdobích (měsíc / čtvrtletí dle nastavení společnosti): přehled řádků přiznání, XML přiznání k DPH (DPHDP3) a kontrolního hlášení (DPHKH1) pro EPO; roční podklad k dani z příjmů (PO podle DUZP, OSVČ podle úhrad, paušální výdaje) |
| Zákazníci | `/zakaznici` | fakturační údaje, dodací adresa, výchozí splatnost; hledání, archivace (nemazat – budou na ně odkazovat faktury); „Načíst z ARES“ podle IČO (název, DIČ, plátce DPH, sídlo) – i u společností |
| Společnosti | `/spolecnosti` | správa společností uživatele (napříč všemi) |

## Databázové migrace

SQL soubory v `database/migrations/*.sql` se spouštějí v pořadí podle názvu, každý jen jednou. Provedené se evidují v tabulce `migrations` (včetně kontrolního součtu).

- Nová změna schématu = **nový soubor** s dalším číslem, např. `003-invoices.sql`. Už spuštěnou migraci nikdy neupravujte (`status` ji pak hlásí jako `CHANGED`).
- Soubor může obsahovat více SQL příkazů. DDL v MariaDB nejde vrátit transakcí – při chybě migrace zůstane neoznačená, opravte ji a spusťte znovu (proto `CREATE TABLE IF NOT EXISTS` apod.).

```sh
docker compose exec app php bin/migrate.php          # spustí čekající migrace
docker compose exec app php bin/migrate.php status   # přehled EXECUTED / PENDING / CHANGED
```

- **Lokálně** se migrace spouští automaticky při startu kontejneru `app`.
- **Produkce** (jen FTP): po nahrání souborů zavolá GitHub Actions `POST {APP_URL}/migrate` s hlavičkou `X-Migration-Token`. Endpoint je bez nastaveného tokenu vypnutý (404).

## Testy a kontroly

```sh
docker compose exec app vendor/bin/tester tests -s
docker compose exec app vendor/bin/phpstan analyse
docker compose exec app php latte-lint app
```

## Konfigurace

Registrace se zapíná/vypíná parametrem v `config/common.neon` (nebo přepisem v `config/local.neon`):

```neon
parameters:
	registration:
		enabled: true   # false = registrace vypnutá, zůstane jen přihlášení
```

## Deployment

Push do větve `main` → GitHub Actions (`.github/workflows/deploy.yml`):

1. `.github/scripts/build-release.sh` sestaví „plochý“ release (FTP účet míří přímo do webrootu `/subdom/account/`):
   ```
   index.php, .htaccess, favicon.ico, robots.txt   ← obsah www/
   app/ config/ database/ vendor/ temp/ log/       ← každá s .htaccess „Require all denied“
   ```
2. vygeneruje `config/local.neon` ze secrets `DB_SERVER`, `DB_NAME`, `DB_USERNAME`, `DB_PASSWORD`
3. nahraje `build/` přes FTP (`FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`) – inkrementálně
4. smaže `temp/cache` na serveru
5. spustí DB migrace přes `POST {APP_URL}/migrate`

Repository **secrets**: `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, `DB_SERVER`, `DB_NAME`, `DB_USERNAME`, `DB_PASSWORD`, `MIGRATION_TOKEN` (náhodný řetězec, min. 32 znaků, např. `openssl rand -hex 32`).

Povinná je i `APP_URL` (veřejná URL aplikace, jako variable nebo secret). Volitelná variable: `FTP_PROTOCOL` (`ftp` | `ftps`, výchozí `ftp`).

Release lze lokálně sestavit: `docker compose exec app .github/scripts/build-release.sh`.

## Licence

Kód je pod licencí [MIT](LICENSE) – můžete ho volně používat, upravovat, forkovat i nasadit komerčně, jen zachovejte text licence a copyright.
Použité knihovny mají vlastní licence (Nette BSD-3-Clause, dompdf a smalot/pdfparser LGPL, ostatní MIT / Apache-2.0); přehled vypíše `composer licenses`.

Aplikace počítá daně a generuje podání pro finanční správu jen pomocně – výsledky vždy zkontrolujte, za správnost podání odpovídá uživatel (viz „AS IS“ v licenci).
