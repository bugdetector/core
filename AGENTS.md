# CoreDB Framework — Agent Instructions

CoreDB is a PHP MVC framework with its own ORM, convention-based routing, YAML-defined database schema,
auto-generated admin CRUD and Twig theming. This repository is the framework core plus an almost empty
`App/` layer: projects are started from it and put their own code under `App/`.

## Ground rules

- PHP **8.4** exactly: `Pdo\Mysql` needs ≥ 8.4 and `kreait/firebase-php` supports ≤ 8.4.
  `composer.json` pins `config.platform.php` to 8.4 so the lock file always matches the Docker image.
- Run PHP and console commands **inside the container**: `docker compose exec php <command>`.
- Code style is PSR-12. `vendor/bin/phpcs` checks `App/` by default (see `phpcs.xml`).
- Never commit secrets. Only `.env` is tracked, and it holds public development defaults.
- After changing tables or data in the admin UI, run `config:export` so the YAML in `config/` stays the source of truth.

## Configuration (environment variables)

There is no `config/config.php` anymore. Configuration comes from environment variables and `.env` files,
loaded by `Kernel/Environment.php` (Symfony Dotenv) at the start of `bootstrap.php`.

| File | Tracked | Purpose |
|---|---|---|
| `.env` | yes | Blueprint with working defaults for local Docker. No real secrets. |
| `.env.local` | no | Overrides for one machine, all environments. |
| `.env.{APP_ENV}.local` | no | Overrides for one environment, e.g. `.env.prod.local`. |

Load order, later wins: `.env` → `.env.local` → `.env.{APP_ENV}` → `.env.{APP_ENV}.local` → real environment variables.
Real variables (from docker compose or CI) override every file. `$_ENV += getenv()` in `Environment::load()`
exists because PHP does not fill `$_ENV` by default (`variables_order`), so Dotenv would not see them.
php-fpm also needs `clear_env = no` (`docker/php/fpm-pool.conf`), otherwise workers get no variables at all.

`Environment::load()` turns the variables into the global constants the framework uses
(`DB_SERVER`, `HASH_SALT`, `APP_URL`, `APP_LANGUAGE`, `THEME`, `PWA_MANIFEST`, …). Rules:

- `APP_ENV` is `dev`, `staging` or `prod`; anything else stops the application. Use `Environment::isDev()` /
  `Environment::isProd()` instead of comparing strings.
  - `dev`: Twig debug, no Twig/view cache, mails go to the test address.
  - `staging`: caches on, mails go to the test address.
  - `prod`: caches on, mails go to real recipients.
- `DB_SERVER`, `DB_NAME`, `DB_USER` and `HASH_SALT` are required.
- `HASH_SALT` encrypts `EncryptedModel` fields and JWT tokens. Changing it makes existing encrypted data unreadable.
  With `APP_ENV=prod` the app refuses to start if it still equals the public value in `.env`.
- Booleans accept `true/false/1/0`. Lists are comma separated (`LOGIN_POLICY_ROLES=Admin,User`).
  Relative paths (`FIREBASE_CREDENTIALS_PATH`) resolve from the project root.
- Quote values containing spaces, `#` or `$` (`PWA_THEME_COLOR="#fff"`).

To add a setting: add it with a comment to `.env`, define the constant in `Environment::load()`
(with the right type helper), then use the constant in code.

## Docker

Two containers: `web` (nginx) terminates HTTPS, serves static files from `public_html/` and passes every
other request to `php` (php-fpm on port 9000) through `index.php`. Both use the same path, `/var/www/app`,
because nginx sends `SCRIPT_FILENAME` to php-fpm.

| File | Purpose |
|---|---|
| `Dockerfile` | Targets `app-dev` (php-fpm + Xdebug, code bind-mounted), `app-prod` (code and vendor baked in), `web` (nginx + `public_html`) |
| `compose.yml` | Shared `php` and `web` services; `web` publishes 80 and 443 and mounts `docker/nginx/certs` |
| `compose.override.example.yml` | Local only: bind mounts, self-signed certificate, MySQL 8.4, phpMyAdmin, first admin user. Copy to `compose.override.yml`. |
| `compose.prod.yml` | Production: `APP_ENV=prod`, MySQL on the host via `host.docker.internal`, mounts `.env.prod.local`, certificates read-only |
| `docker/entrypoint.sh` | `php`: installs vendor if missing, waits for the database, installs it when empty, starts php-fpm |
| `docker/nginx/default.conf` | nginx version of `.htaccess_example`: 80 → 443 redirect, TLS & fallback security headers, front controller, `/files` through `index.php`, hidden files denied |
| `docker/nginx/ssl.conf` | HTTPS server block (`443 ssl`, mounts `/etc/nginx/certs`) including `app.conf.inc` |
| `docker/nginx/app.conf.inc` | Shared nginx location/fastcgi rules (`root /var/www/app/public_html`, `/files`, `php:9000`) |
| `docker/nginx/10-ssl-certificate.sh` | Uses `certs/cert.pem` + `key.pem`; generates a self-signed pair only when `SSL_SELF_SIGNED=true` (local) |
| `docker/php/app.ini` | PHP limits (memory, upload size, …); keep `post_max_size` in sync with nginx `client_max_body_size` |
| `docker/php/xdebug.ini` | Xdebug 3 config for `app-dev` (`XDEBUG_MODE` overridable in `compose.override.yml`/`.env`) |
| `docker/php/fpm-pool.conf` | `clear_env = no` |

Local: `cp compose.override.example.yml compose.override.yml && docker compose up`.
App on https://localhost (`admin` / `admin`; http redirects to https), phpMyAdmin on http://localhost:8090,
MySQL on host port 3307. `.htaccess` files are not used in Docker; change routing rules in `docker/nginx/default.conf`.

Docker compose fills `${...}` in compose files from `.env` only, not from `.env.local`.
MySQL credentials for the local container therefore come from `.env`.

## Installation and database

There is no web installer. The entrypoint runs `config:import` only when the database has no `users` table,
then `user:add-admin` if `ADMIN_USERNAME` and `ADMIN_PASSWORD` are set (only in the local override).
`config:import` is not run on every start because it rewrites table structure from YAML and would drop
admin UI changes that were not exported yet. If the tables are missing, web requests return 503.

## Architecture

- **Namespaces**: `Src\` (core, in `Kernel/Src/`) and `App\` (project code, in `App/`).
  An `App\` class with the same relative name overrides the `Src\` one.
- **Routing by convention**: `/profile` → `App\Controller\ProfileController`, falling back to `Src\Controller\ProfileController`;
  `/admin/users` → `...\Controller\Admin\UsersController`; `/api/data` → `...\Controller\Api\DataController`.
- **ORM**: tables defined in `config/table_structure/*.yml`, models extend `Model`.
- **Admin UI**: auto-generated CRUD for every entity.
- **Viewable queries**: custom SQL exposed as searchable models.

### Directory layout

| Path | Contents |
|---|---|
| `public_html/` | Web root (`index.php`, assets, `files/` uploads) |
| `Kernel/` | Framework core (`CoreDB\Kernel\`) |
| `Kernel/Src/` | Default implementations (`Src\`): controllers, entities, forms, views, theme, commands |
| `App/` | Project-specific code and overrides (`App\`) |
| `config/` | YAML configuration, schema, dump data, translations |
| `bin/console.php` | Console entry point |
| `docker/` | Container configuration |

## Controllers

Extend `BaseController` for pages or `ServiceController` for APIs.

```php
public function checkAccess(): bool        // Authorization
public function preprocessPage()           // Set up data, forms, title
public function echoContent()              // Main content
public function getTemplateFile(): string  // Twig template
```

Access control examples: `\CoreDB::currentUser()->isLoggedIn()`, `\CoreDB::currentUser()->isAdmin()`.

## Entities and database

### Creating a table

1. Admin → "Tablolar" → "Yeni tablo". Use `snake_case` for table and column names.
2. Pick data types (see below).
3. "Tabloyu sınıf olarak dışa aktar" exports a PHP model; put it in `App/Entity/`.
4. Add relationships to `config/entity_config.yml` if needed.
5. Run `config:export`.
6. If the table includes `File` fields or `LongText` (`html-editor`) images meant for guests or non-admin users, create/update `App\Controller\FilesController` (extending `Src\Controller\FilesController`) to allow `checkAccess()` and whitelist the `"{$tableName}/"` `file_path` prefix for `File::STATUS_PERMANENT` records in `canAccessFile()`; otherwise requests return `403`.

### Table structure YAML (`config/table_structure/{table}.yml`)

```yaml
table_name: users
table_comment: 'Contains site Users fundemantal data. Connected with User class.'
fields:
  username:
    type: short_text
    column_name: username
    primary_key: false
    autoIncrement: false
    isNull: false
    isUnique: true
    default: null
    comment: Username
    length: '20'
  status:
    type: enumarated_list
    column_name: status
    values:
      active: active
      blocked: blocked
      banned: banned
```

Field properties: `type`, `isNull`, `isUnique`, `primary_key`, `autoIncrement`, `default`, `comment`,
`length` (text), `values` (enumerated lists), `reference_table` (foreign keys).
The English `table_comment` is also a translation key in `config/translations/*.yml`; change them together.

### Data types (`Kernel/Database/DataType/`)

- Basic: `UnsignedBigInteger` (auto-increment keys), `Integer`, `FloatNumber`, `ShortText` (needs `length`), `Text`, `LongText`, `Checkbox`
- Date/time: `Date` (Y-m-d), `DateTime` (Y-m-d H:i:s), `Time` (H:i:s)
- Special: `EnumaratedList` (generates constants), `TableReference` (foreign key), `File` (reference to `files`)

Each type provides a form widget (`getWidget()`), a search widget (`getSearchWidget()`), validation and translated labels.

### Entity configuration (`config/entity_config.yml`)

```yaml
users:
  class: Src\Entity\User
  manyToMany:
    roles:
      mergeTable: "users_roles"
      selfKey: "user_id"
      foreignKey: "role_id"
```

Relationships: `oneToOne` / `oneToMany` with `foreignKey`; `manyToMany` with `mergeTable`, `selfKey`, `foreignKey`, `createIfNotExist`.
N-1 is not supported; model it as 1-N to avoid circular dependencies.

### Models

Models extend `Model`: `save()`, `delete()`, `get()`, `getAll()`, `getForm()`, search through `SearchableInterface`.

```php
$users = User::getAll(["status" => User::STATUS_ACTIVE]);
$user = User::get(["email" => $email]);
```

Admin list/edit screens are under "Varlıklar" → `<entity_name>`. Give entities readable names with translation keys matching the entity name.
Note that `User::insert()` and `User::update()` enforce `User::MAX_USERNAME_LENGTH` (20 chars) and `User::validateEmail()` (any seed or test fixture must respect the 20-char limit).

### Viewable queries

1. "Varlıklar" → "Görüntülenebilir sorgular": define SQL, filters, result columns, page size and template.
2. Wrap it in a class:

```php
class BlogQuery extends ViewableQueries
{
    public static function getInstance()
    {
        return parent::getByKey("blog_records");
    }
}
```

## Forms

Extend `\Src\Form\Form` and implement `getFormId()` (also used for CSRF), `validate()` and `submit()`;
`getTemplateFile()` is optional. In the controller:

```php
$this->form = new SomeForm();
$this->form->processForm(); // submit, validation, redirect
```

- CSRF is handled automatically. Errors: `setError($field, $message)`. Input: `$this->request[$field]`.
- Scalar/HPP protection: override `getSingleValueFields()` to reject array-form or duplicate URL-encoded parameters with HTTP 400 (already enforced on auth forms).
- Password reset flow: `ForgetPasswordForm` requires a `CaptchaWidget` (`{{ form.fields.captcha }}` must be rendered in any custom `forget-password-form.twig` override) and redirects to `/reset_password/` (`VerifyResetOtpForm` / `verify-reset-otp-form.twig`) before `ResetPasswordForm`.
- Widgets: `InputWidget::create("email")->setType("email")->setLabel(...)->addClass(...)->addAttribute(...)`.
- `addClass("html-editor")` turns a textarea into a TinyMCE editor.

## Views and themes

- Theme lookup: `App\Theme\AppTheme` → `Src\BaseTheme\BaseTheme`; the active theme is the `THEME` variable.
- Templates: `page.twig`, `page-login.twig`, `forms/`, `widgets/`, `views/`.
- Views extend `\Src\Theme\View` and return a template from `getTemplateFile()`.
  Compose them with `ViewGroup::create("div", "wrapper-class")->addField($view)`.

## Translations

### Static UI translations (`Src\Entity\Translation`)

- Default language comes from `APP_LANGUAGE` (`Translation::getDefaultLanguage()`); active language is `Translation::getLanguage()`.
  Direction helpers: `Translation::isRtl(?string $locale)` and `Translation::getDirection(?string $locale)`.
- PHP: `Translation::getTranslation("key")`
- Twig: `{{ t("key") }}`, `{{ language() }}`, `{{ defaultLanguage() }}`, `{{ direction() }}`, `{{ getAvailableLanguageList() }}`, `{{ getTranslationIcons() }}`
- JavaScript: `_t("key")` after `$this->addFrontendTranslation("key")` in the controller
- Stored in the `translations` table, exported to `config/translations/{lang}.yml`.
  Without database tables, translations are read from the YAML files.

### Entity translations (`TranslatableInterface` & `EntityTranslation`)

Default-locale values are stored directly in the main entity table; non-default locale values are stored in a dedicated `{table}_translations` table (Personal Translation pattern).

1. **Create the translation table** (`config/table_structure/{table}_translations.yml`) with columns:
   - `object_id`: `table_reference` pointing to `{table}` (`isNull: false`)
   - `locale`: `short_text` (`length: '10'`, `isNull: false`)
   - `field`: `short_text` (`length: '100'`, `isNull: false`)
   - `content`: `long_text` (`isNull: true`, `default: null`)
2. **Create the translation entity** extending `Src\Entity\EntityTranslation` and register it in `config/entity_config.yml`:

```php
namespace App\Entity\Product;

use Src\Entity\EntityTranslation;

class ProductTranslation extends EntityTranslation
{
    public static function getTableName(): string
    {
        return "product_translations";
    }
}
```

3. **Implement `TranslatableInterface` and use `TranslatableTrait`** on the main entity:

```php
use CoreDB\Kernel\TranslatableInterface;
use Src\Traits\TranslatableTrait;

class Product extends Model implements TranslatableInterface
{
    use TranslatableTrait;

    public static function getTranslatableFields(): array
    {
        return ["title", "description"];
    }

    public static function getTranslationClass(): string
    {
        return ProductTranslation::class;
    }
}
```

4. **Reading & writing translations**:
   - **Read**: `$entity->getTranslatedField("title", $locale = null, $fallback = true)` (in Twig: `{{ item.getTranslatedField("title") }}`).
     When `$fallback` is `true` (default), missing or empty translations fall back to the main table's default-locale value; pass `$fallback = false` to get `''` when untranslated (used by `InsertForm`).
   - **Write**: `$entity->setTranslatedField("title", $content, $locale)` upserts the row in `{table}_translations` (empty/`null` updates `content` rather than deleting the row).
   - **Forms & lifecycle**: Admin editing uses one locale at a time. The default locale uses the normal form; other locales use `EntityTranslationForm` for saved parent/child text fields only. `setTranslatableLocale()` selects the instance locale for translation methods without changing ordinary field values. Translation forms save translations directly; programmatic `Model::save()` / `delete()` lifecycle hooks remain available. Ordinary ORM mapping and relation arrays are unchanged.
   - **Caching**: `EntityTranslation` preloads all translatable fields for an `(identifier, locale)` pair in a single `PDO::FETCH_KEY_PAIR` query (`loadLocaleCache()`) and caches them statically in memory per request.

## Console commands

Run with `docker compose exec php php bin/console.php <command>`.

| Command | Purpose |
|---|---|
| `config:import` | Create/update tables from `config/table_structure`, import `config/table_dump_data` and translations |
| `config:export` | Export database structure, dump tables and translations back to `config/` |
| `user:add-admin <username> <email> <name> <password>` | Create an admin user |
| `clear:cache` | Clear the cache table and the Twig cache directory |
| `clear:temporary-files` | Delete temporary uploads older than one hour |
| `image:compress` | Compress uploaded images |
| `notifications:send` / `notifications:test` | Send pending / test push notifications |
| `schedule:run` | Run jobs in `config/scheduled_jobs.yml`; must be triggered every minute (cron) |
| `cdb:serve` | PHP built-in server on localhost:8000 (not needed with Docker) |

## Workflows

**New feature**: create the table in the admin UI → export the model to `App/Entity/` → update `config/entity_config.yml`
→ add a controller in `App/Controller/` → add templates in `App/Theme/templates/` → test.

**Before committing**: `config:export`, then `vendor/bin/phpcbf` and `vendor/bin/phpcs` (PSR-12).

**Deploying** (production server):

```bash
git pull
docker compose -f compose.yml -f compose.prod.yml up -d --build
docker compose -f compose.yml -f compose.prod.yml exec php php bin/console.php config:import
docker compose -f compose.yml -f compose.prod.yml exec php php bin/console.php clear:cache
```

The Twig cache lives inside the container and starts empty with every new image.

## Security notes

- XSS: `CoreDB::cleanXSS()`. CSRF tokens are added to forms automatically, and `ServiceController` validates `Origin`/`Referer` (`validateOrigin()`). Queries go through the ORM's prepared statements.
- Non-dev error disclosure: when `!Environment::isDev()` (`staging`/`prod`), uncaught exceptions and SQLSTATE details are logged (`error_log`) instead of shown in HTTP responses.
- Sessions & tokens: sessions support "remember me" tokens (`SameSite=Lax`, `HttpOnly`) and login policies (`LOGIN_POLICY`). `Src\JWT` uses HMAC-SHA (`HS256` with `HASH_SALT`) and `verifyActionToken()` for short-lived action tokens.
- **CSP & security headers (`BaseController` / `ServiceController`)**: `sendSecurityHeaders()` sets `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy`, COOP/CORP, `X-Frame-Options: SAMEORIGIN`, HSTS on HTTPS, and a strict `Content-Security-Policy` (`default-src 'self'`, per-request `'nonce-...'` for `script-src`/`style-src`/`style-src-elem`, `img-src 'self' data: blob:`, `connect-src 'self'`, `object-src 'none'`).
  - Custom Twig inline `<script>` / `<style>` tags must include `nonce="{{ controller.cspNonce }}"` (see `Kernel/Src/BaseTheme/templates/header.twig` and `scripts.twig`). If using Turbo, add `<meta name="csp-nonce" content="{{ controller.cspNonce }}"/>` for its injected styles.
  - Inline JS event handlers (`onclick=`, `onchange=`, etc.) are blocked by CSP (`script-src-attr`); bind events in external JS / Stimulus controllers.
  - External scripts, styles, APIs, iframes (`frame-src`), or external POST endpoints (`form-action`) require overriding `getContentSecurityPolicy()` on the controller.
- **Uploaded files (`Src\Controller\FilesController`)**: uploads live in `public_html/files/` (`{table}/{field}/{hash}`) and are served through `index.php` (`/files/uploaded/...`).
  - By default `checkAccess()` requires login, `canAccessFile()` allows only admins, the user's own `profile_photo`, and session-scoped temporary uploads (`$_SESSION["uploaded_file_ids"]`), and `uploaded()` sends `Cache-Control: private, no-store`.
  - To serve public entity files (`File` columns or `LongText`/`html-editor` inline uploads), override `App\Controller\FilesController`: return `true` in `checkAccess()`, whitelist public table prefixes (`str_starts_with($filePath, "table/")` combined with `$file->status->getValue() === File::STATUS_PERMANENT`) in `canAccessFile()`, and leave non-whitelisted/temporary files restricted to admins/staff.
  - **Caching public files**: since `parent::uploaded()` sets `Cache-Control: private, no-store` right before `readfile()`, override it for whitelisted public assets (for example via `header_register_callback()` checking `http_response_code() === 200` to emit `Cache-Control: public, max-age=604800`) while keeping private files and `403`/`404` responses uncached (`no-store`).
  - Active/unsafe MIME types (`text/html`, `image/svg+xml`, JavaScript, XML) are forced to `Content-Disposition: attachment` (`INLINE_UNSAFE_MIME_TYPES`).
- **Client IP & `TRUSTED_PROXIES` (`Src\Entity\User::getUserIp()`)**: `X-Forwarded-For` is ignored unless `REMOTE_ADDR` matches a CIDR/IP in `TRUSTED_PROXIES` (empty by default in `.env`). Behind a reverse proxy / Docker bridge / Cloudflare, configure `TRUSTED_PROXIES` in `.env.prod.local` (and forward `X-Forwarded-For` from any host proxy), otherwise all requests appear from the proxy/gateway IP and IP abuse-blocking locks out every user. Generate the line with Docker private subnets + Cloudflare's official ranges:
  ```bash
  echo "TRUSTED_PROXIES=127.0.0.1,::1,172.16.0.0/12,10.0.0.0/8,192.168.0.0/16,$({ curl -s https://www.cloudflare.com/ips-v4; echo; curl -s https://www.cloudflare.com/ips-v6; } | awk 'NF' | paste -sd, -)"
  ```
- `HTTP_AUTH_ENABLED` protects the whole site with basic auth (useful for staging).

See `docs/entity-translations.md` for usage examples, single-locale editing and nested translation forms.
