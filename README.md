# Laravel Headless CMS

A powerful, dynamic, and lightweight Headless CMS built with **Laravel 12**, **Inertia.js v2**, and **Vue 3**.

This project provides a robust backend for managing dynamic content schemas and a modern, reactive admin panel for content creation. It exposes a JSON API for consuming content in your frontend applications.

## 🚀 Features

-   **Dynamic Content Modeling:** Create Custom Types and reusable **Components** (Dynamic Zones).
-   **Content Management:** Full CRUD capabilities with flexible filtering, sorting, and pagination.
-   **Headless API:** Robust REST API for consuming content from any frontend.
-   **Media Library:** integrated asset management with support for drag-and-drop uploads.
-   **Webhooks System:** Event-driven architecture with retries, logging, and HMAC security.
-   **Role-Based Access Control (RBAC):** Granular permissions for Admins, Editors, and API Users.
-   **Modern Admin Panel:** Built with **Inertia.js 2**, **Vue 3**, and **Tailwind CSS 4** (Dark Mode support included).
-   **Rich Text Editor:** Integrated **Tiptap** editor for rich storytelling.
-   **Authentication:** Secure authentication using **Laravel Sanctum**.

## 🛠 Tech Stack

### Backend
-   **Framework**: [Laravel 12](https://laravel.com)
-   **Database**: SQLite (verified default); mutating dynamic-schema operations currently require SQLite
-   **Authentication**: Laravel Sanctum
-   **Testing**: Pest v4

### Frontend
-   **Framework**: [Vue 3](https://vuejs.org/)
-   **Router/Glue**: [Inertia.js v2](https://inertiajs.com)
-   **Styling**: [Tailwind CSS v4](https://tailwindcss.com)
-   **Bundler**: Vite
-   **Editor**: Tiptap

## 🏁 Getting Started

### Prerequisites
-   PHP 8.4.1+ (PHP 8.x; required by the committed production and development dependency locks)
-   Node.js & NPM
-   Composer

The current locked dependencies do not support PHP 8.2, 8.3, or 8.4.0, including `composer install --no-dev`. Confirm your deployment runtime before upgrading. Laravel remains on version 12; this runtime requirement reflects the locked dependency set.

### Installation

1.  **Clone the repository**
    ```bash
    git clone https://github.com/fabiotech1/laravel-headless-cms.git
    cd laravel-headless-cms
    ```

2.  **Install PHP dependencies**
    ```bash
    composer install
    ```

3.  **Install Node.js dependencies**
    ```bash
    npm install
    ```

4.  **Environment Setup**
    Copy the example environment file and configure it:
    ```bash
    cp .env.example .env
    php artisan key:generate
    ```

5.  **Database Setup**
    Running migrations will set up the core tables (users, personal_access_tokens, etc.) and any existing core schemas.
    ```bash
    touch database/database.sqlite
    php artisan migrate
    ```

6.  **Seed Database (Essential)**
    Seed roles and permissions before registering the first account:
    ```bash
    php artisan db:seed
    ```
    Run this installation seed once. Existing role grants and admin migration behavior require review before reseeding an established installation.

7.  **Create Admin Account**
    Start the development server below, then visit `http://localhost:8000/admin/register` to create the first admin account.
    This route is available only while no users exist. User creation and role assignment are transactional: missing installation roles cannot leave a stranded account.

8.  **Seed Demo Content (Optional)**
    Populate the database with a full demo structure (Categories, Authors, Blog Posts, Media) to verify functionality:
    ```bash
    php artisan db:seed --class=DemoSeeder
    ```

9.  **Run Development Server**
    Start the Laravel development server and Vite build process:
    ```bash
    composer run dev
    ```
    Or manually:
    ```bash
    php artisan serve
    npm run dev
    ```

## 📖 Usage

## Admin Panel

Access the admin panel at: `http://localhost:8000/admin/login`

**Initial Setup:**
On your first visit, go to `/admin/register` to create your administrator account. Subsequent registrations are disabled.

### Features:

- **Dashboard**: Overview of system statistics and recent content.
- **Schema Builder**: Define Content Types (e.g., "Articles") and reusable **Components** (e.g., "SEO Metadata", "CTA Block").
- **Content Manager**: Manage entries with support for Dynamic Zones (flexible page building).
- **Media Library**: Manage images and files.
- **Webhooks**: Configure event triggers (e.g., `content.created`) to notify external services.
- **Roles & Permissions**: Manage user access and security.
- **Settings**: System configuration.

### API Endpoints

The CMS exposes the following API endpoints (prefixed with `/api`):

#### Public
-   `POST /api/auth/login`: Login to get an API token.
-   `GET /api/content/{slug}`: List content entries.
-   `GET /api/content/{slug}/{id}`: Get specific content entry.

#### Protected (Requires Bearer Token)
-   `POST /api/content/{slug}`: Create content.
-   `PUT /api/content/{slug}/{id}`: Update content.
-   `DELETE /api/content/{slug}/{id}`: Delete content.
-   `POST /api/media/upload`: Upload files.
-   `GET /api/webhooks`: Manage webhooks.

API writes require both current permissions and token abilities: create/edit with `content:write`, delete with `content:delete`, and publication changes (`status` or `published_at`, including clearing it) additionally with `publish-content` plus `content:publish`. Registration creates a viewer with a read token; login issues explicit abilities from current permissions. Old wildcard tokens do not bypass roles. Suspended users lose tokens and access through existing sessions; unsuspending requires signing in again.

Public list/detail/populated relations expose only currently published content. Private reads require `view-content` plus `content:read`; `status=draft` preview requires `edit-content` plus `content:preview`. Private reads remain type-wide. See [API Documentation](ApiDocumentation.md) for form-data fields, query validation and examples.

Schema maintenance records application-created tables in `content_schema_tables`; components remain metadata-only and cannot change into table-backed types or vice versa. Reserved/existing table collisions are rejected. The migration deliberately leaves existing tables unregistered: API/admin access and schema changes fail closed until explicit adoption.

### Upgrading an existing installation

Rehearse this sequence against a restored backup first. Keep the site in maintenance mode and stop queue workers, scheduled jobs and every other schema/metadata writer throughout inventory, review and adoption. Maintenance mode alone does not stop those writers. Use your deployment platform's worker/scheduler stop and resume commands. No live upgrade is performed by this repository change.

1. Back up the database and uploaded files using your existing verified backup procedure. For a SQLite deployment, with all writers stopped, these are concrete backup commands (use your actual paths):

   ```bash
   php artisan down
   sqlite3 database/database.sqlite ".backup '/secure/backups/cms-before-registry.sqlite'"
   tar -czf /secure/backups/cms-uploads-before-registry.tar.gz storage/app
   ```

   For MySQL/PostgreSQL use your database's consistent backup tooling instead of the SQLite command. Verify that the backup restores before continuing. Deploy the new code while still offline.

2. Apply the migration, then create a dry-run inventory/plan at a new, protected path:

   ```bash
   php artisan migrate --force
   php artisan content-schema:adopt --plan=/secure/backups/cms-adoption.json
   ```

   Without flags, `php artisan content-schema:adopt` prints the same JSON inventory without writing a file. Inventory never registers tables. It includes exact content and pivot table names, owner IDs, fields/flags, physical columns/indexes/foreign keys, connection identity and `approval_digest`. Components receive no mappings. Existing matching registry entries are accepted.

3. Review **every** mapping in that file against trusted deployment history, schema definitions and backups. Table shape and editable CMS metadata do not prove ownership. Confirm that each mapped table was created by this CMS and is safe to expose and later alter/drop via schema administration; never approve a foreign table merely because it matches. Keep the plan unchanged. Copy its exact `approval_digest` into the following command only after that review:

   ```bash
   php artisan content-schema:adopt --apply=/secure/backups/cms-adoption.json --approve=REVIEWED_APPROVAL_DIGEST --confirm-provenance
   ```

   This is explicit operator attestation for the complete exact plan. The command revalidates metadata, connection identity, physical shape and registry collisions, then inserts all missing registry rows in one transaction. It performs no DDL and changes no content or pivot data. Reapplying the unchanged plan is idempotent. Malformed, edited, partial, duplicate or stale plans fail without partial adoption. If metadata or schema changed, generate a **new** plan file and review it again; do not edit the digest or repair the registry with manual SQL.

4. While traffic remains blocked, check the registry/schema inventory and perform authenticated admin list/edit and API list/detail smoke checks through your deployment's maintenance bypass. Verify existing records and relation associations against the backup; also verify anonymous drafts remain hidden. For example, replacing the actual slug/ID and the host with your maintenance-bypass endpoint:

   ```bash
   php artisan content-schema:adopt
   curl --fail 'https://cms.example.com/api/content/article'
   curl --fail 'https://cms.example.com/api/content/article/EXISTING_ID'
   ```

   After successful checks, resume your workers/scheduler and traffic:

   ```bash
   php artisan up
   ```

The validator deliberately rejects reserved names, foreign shapes, component relations, colliding content identities, duplicate/system columns, missing indexes and ambiguous pivot ownership (including multiple metadata relations claiming the same pivot). It requires the legacy schema's exact columns/indexes, nullability, types and foreign-key structure. Installations with manual schema extensions, disabled ownership/localization leaving old columns, or ambiguous old metadata need a separately reviewed correction before inventory can succeed; do not bypass the registry. Operator provenance approval remains necessary even when all checks pass. Keep writers stopped because DDL locking is not portable. Runtime upgrade tests cover SQLite in memory only; MySQL/PostgreSQL and production backup/restore/maintenance behavior must be rehearsed on your deployment driver. Legacy components can still be removed without dropping tables.

## 🧪 Testing

Run the test suite using **Pest**:

```bash
php artisan test
```

## 🎨 Code Style

This project uses **Pint** for PHP formatting and **Prettier** for frontend code.

```bash
# Fix PHP code style
./vendor/bin/pint

# Fix Frontend code style
npm run format
```

## 📄 License

This project is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Stabilization checks and supported boundaries

Dynamic-schema create/update/delete operations use SQLite transactions so field metadata, columns, pivot tables and ownership records roll back together. Mutating schema operations on other engines are blocked with a diagnostic until their DDL compensation and tests exist. A verified owned type can receive an unchanged update without DDL. Existing legacy tables still require the explicit adoption process above.

New fields cannot duplicate logical or generated names (`cover` media generates `cover_id`), use reserved system columns, or reference missing/incorrect-kind targets. New self and shared-pair many-to-many declarations are rejected pending an explicit pivot migration. Referenced types cannot be deleted. Deleting a type removes its exclusively owned many-to-many pivot tables and registry entries in the same SQLite transaction, allowing the schema to be recreated; ambiguous or unverified pivot ownership blocks deletion without changes. Ownership/localization can be disabled and re-enabled without recreating retained columns.

Singletons allow one record globally across locales, including retained soft-deleted rows. API and admin reject a second create with 400; SQLite writes serialize on the type row before checking. Converting a collection with multiple retained rows to a singleton is rejected. Per-locale singleton semantics, panel access for non-admin staff, advanced pivot migrations and non-SQLite schema guarantees remain deferred. The current `is_admin` panel gate is unchanged.

Content writes validate relation/media IDs, visibility and target type. Database content and pivot saves are atomic; webhook delivery has no outbox guarantee. JSON forms use the same create/edit transform. Localized updates retain locale when omitted. API population accepts `*` or direct schema relation names; recursive/nested forms are rejected. See `ApiDocumentation.md` for requests and errors.

Run the installed checks without changing dependencies or the local database:

```bash
APP_ENV=testing APP_CONFIG_CACHE=/tmp/cms-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' CACHE_STORE=array SESSION_DRIVER=array MAIL_MAILER=array QUEUE_CONNECTION=sync LOG_CHANNEL=stderr vendor/bin/pest --no-coverage
./node_modules/.bin/vue-tsc --noEmit
./node_modules/.bin/eslint .
composer validate --no-check-publish
APP_ENV=testing APP_CONFIG_CACHE=/tmp/cms-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' CACHE_STORE=array SESSION_DRIVER=array MAIL_MAILER=array QUEUE_CONNECTION=sync LOG_CHANNEL=stderr npm run build -- --outDir /tmp/cms-green-build
```

Ensure the config-cache path does not exist. Tests fake public storage and prevent stray HTTP. The singleton contention regression uses a disposable SQLite file and two child PHP processes. Build output is disposable, though Wayfinder generates ignored frontend source. Browser/Dusk and SSR checks are separate and are not covered by these commands.

### Staff access and ownership

Admin panel admission is independent of API roles: an active account needs `is_admin`, or explicit `can_access_admin` plus a current CMS permission. Public registration always creates a nonstaff viewer and cannot request roles or administrator flags. The staff migration backfills only existing administrators and web editor/author assignments; it does not change `is_admin` or roles. Revoking panel access invalidates web sessions and remembered login, while legitimate API tokens remain usable under current permissions. Suspension still revokes tokens.

Only an active account with both `is_admin` and the `super-admin` role can grant staff access or administer roles/webhooks. Other user managers may manage public nonstaff accounts only, create viewers, and cannot grant elevated roles or mutate staff targets. Omitted role/admission fields on updates are preserved.

Content action permissions apply independently of ownership. With `has_ownership`, authors and read-only staff see only their own panel records; editors and administrators may act across owners when they hold the action permission. API writes use the same ownership rule and also require token abilities. Ownerless types continue to use action permissions. Public published API reads remain public; private/draft relation population respects visibility. Authors cannot submit publication fields (including null or draft) without publish permission. Read-only singletons render as lists instead of forcing an edit form; global singleton uniqueness remains unchanged.

Localized lists accept valid locale tags (including tags outside the built-in language suggestions), preserve locale through pagination and save/delete redirects, and default to `en`. Relation list summaries return visible text labels or visible many-relation counts. Uploads remain `file|max:2048` (2 MB), with the existing file-type behavior unchanged; this update does not introduce a type allowlist or certify asset execution safety.
