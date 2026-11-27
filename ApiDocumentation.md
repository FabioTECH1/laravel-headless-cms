# Headless CMS API Documentation

This API allows you to manage content, authentication, and retrieve dynamic content types from your headless CMS.

## Base URL

All API requests should be prefixed with `/api`.
Example: `https://your-cms-url.com/api`

## Authentication

The API uses **Laravel Sanctum** for authentication. You obtain a token by logging in and must provide it in the Authorization header for protected endpoints.

**Header Format:**
```
Authorization: Bearer <your-token>
```

### 1. Register
Create a new user account. Warning: Registration is disabled if no admin user exists.

- **Endpoint:** `POST /auth/register`
- **Body:** Send multipart/form-data fields (the following object illustrates field names and values); also accepts JSON.
  ```json
  {
    "name": "John Doe",
    "email": "john@example.com",
    "password": "password",
    "password_confirmation": "password"
  }
  ```
- **Response (201 Created):**
  ```json
  {
    "token": "1|laravel_sanctum_token...",
    "user": { "id": "01KEXAMPLE123456789ABCDEFGH", "name": "John Doe", "email": "john@example.com" }
  }
  ```

### 2. Login
Authenticate and receive an access token. Suspended accounts receive the same 422 credential error as invalid passwords. Registration tokens have `content:read` only. Login issues explicit abilities derived from current permissions, never `*`.

- **Endpoint:** `POST /auth/login`
- **Body:** Send multipart/form-data fields (the following object illustrates field names and values); also accepts JSON.
  ```json
  {
    "email": "john@example.com",
    "password": "password"
  }
  ```
- **Response (200 OK):**
  ```json
  {
    "token": "2|laravel_sanctum_token...",
    "user": { ... }
  }
  ```

### 3. Logout
Invalidate the current token.

- **Endpoint:** `POST /auth/logout`
- **Headers:** `Authorization: Bearer <token>`
- **Response (200 OK):** `{"message": "Logged out successfully."}`

---

## Content API

The content API is dynamic. You interact with content types by their **slug** (e.g., `blog-posts`, `products`, `categories`).

### Authorization and visibility

Send `Accept: application/json` on API requests and `Authorization: Bearer <token>` where required. A valid token **and current user permissions** must authorize the operation, including old wildcard tokens. Permission removal takes effect on subsequent requests. Suspended accounts cannot use old tokens or sessions; suspension revokes all tokens. A suspended token holder reaching a public endpoint receives 403; revoked tokens on protected endpoints receive 401.

| Operation | Current permission | Token ability |
| --- | --- | --- |
| Private content read | `view-content` | `content:read` |
| Draft/scheduled preview (`status=draft`) | `edit-content` | `content:preview` |
| Create | `create-content` | `content:write` |
| Update | `edit-content` | `content:write` |
| Delete | `delete-content` | `content:delete` |
| Set `status` or `published_at` on create/update | additionally `publish-content` | additionally `content:publish` |

Without explicit authorized preview, list, detail and populated content relations return only entries with non-null `published_at <= now()`. Preview includes all publication states, including scheduled entries. Private content requires read authorization and remains type-wide: ownership limits writes, not reads. On owned types, update/delete require the owner or an admin in addition to the permissions above. Components are metadata, not content endpoints.

`slug` is the exact stored content-type slug (for example `SecurityArticle` becomes `securityarticle`); `id` is an entry ULID. List and detail accept the same query parameters: `status` (`draft` or `published`, invalid values return 422), `filters` (array), `sort` (field or comma-separated `field:asc/desc`), `fields[]` (array), `populate` (relation name, comma-separated names or array), and `locale` for localized types (default list locale `en`; detail filters locale only when supplied). Pagination applies to lists: integer `page`, integer `per_page` (default 10, maximum 100). Singleton lists return a single `data` object or null.

### 1. List Content
Retrieve a paginated list of content items.

- **Endpoint:** `GET /content/{slug}`
- **Parameters:**
  - `page` (optional): Page number for pagination.
  - `per_page` (optional): Items per page (default: 10, max: 100).
  - `status` (optional): Set to `draft` to view drafts (requires `edit-content` and `content:preview`). Public endpoint defaults to published only.
- **Response (200 OK):**
  ```json
  {
    "data": [
      {
        "id": "01kem...",
        "title": "My Blog Post",
        "published_at": "2026-01-10T...",
        ... // dynamic fields
      }
    ],
    "pagination": {
      "current_page": 1,
      "total_pages": 5,
      "total_items": 50,
      "per_page": 10
    }
  }
  ```


### 1.1 Advanced Querying

The API supports powerful querying capabilities compatible with Strapi syntax.

#### Filtering
Filter by fields using operators: `$eq`, `$ne`, `$lt`, `$lte`, `$gt`, `$gte`, `$contains`, `$notContains`, `$in`, `$notIn`, `$null`, `$notNull`.

- Syntax: `filters[field][operator]=value`
- Example: `GET /api/content/posts?filters[category][$eq]=tech`
- Example (Complex): `GET /api/content/posts?filters[views][$gt]=100&filters[title][$contains]=Vue`

#### Sorting
Sort results by one or multiple fields.

- Syntax: `sort=field:direction` or `sort[0]=field:desc`
- Example: `GET /api/content/posts?sort=published_at:desc`
- Example (Multiple): `GET /api/content/posts?sort[0]=views:desc&sort[1]=title:asc`

#### Field Selection (Sparse Fieldsets)
Retrieve only specific fields to optimize payload size.

- Syntax: `fields[0]=field_name`
- Example: `GET /api/content/posts?fields[0]=title&fields[1]=slug`

### 1.2 Population & Components
Retrieve related content and component data.

- **Populate All:** `populate=*` (Retrieves all direct relations and media).
- **Specific Relation:** `populate[0]=author&populate[1]=category`.
- **Nested population is unsupported:** dotted paths or object-shaped nested parameters return 422. Components/dynamic zones are embedded field data, not recursive population paths.

#### Dynamic Zone Response Structure
Dynamic zones return an array of mixed components, identified by the `__component` key.

```json
"sections": [
  {
    "__component": "rich-text-block",
    "content": "<h1>Hello World</h1>",
    "alignment": "center"
  },
  {
    "__component": "cta-block",
    "headline": "Sign Up",
    "url": "/register"
  }
]
```

### 2. Get Single Content
Retrieve a specific content item by its ID.

- **Endpoint:** `GET /content/{slug}/{id}`
- **Response (200 OK):**
  ```json
  {
    "data": {
      "id": "01kem...",
      "title": "My Blog Post",
      "seo": {
          "__component": "seo-metadata",
          "meta_title": "SEO Title",
          "meta_description": "..."
      },
      ...
    }
  }
  ```

### 3. Create Content
Create a new content item. Requires create authorization from the table above.

- **Endpoint:** `POST /content/{slug}`
- **Headers:** `Authorization: Bearer <token>`
- **Body:** multipart/form-data (JSON also accepted). For updates via multipart, use POST with `_method=PUT`.
  - Dynamic fields defined in your Content Type schema.
  - `status` (optional): `"published"` to publish immediately, or `"draft"` to save as draft. Omit both publication fields to create a draft without publishing authority.
  - `published_at` (optional): Nullable date to schedule, publish, or unpublish. Both representations require publish authorization, including null or `status=draft`.
- **Example Body:**
  ```json
  {
    "title": "Start of a Journey",
    "excerpt": "A short summary.",
    "content": "<p>HTML content...</p>",
    "category_id": "01kem...",
    "status": "published"
  }
  ```
- **Response (201 Created):** Returns the created item.

### 4. Update Content
Update an existing content item. Requires authentication. Ownership or Admin policies may apply.

- **Endpoint:** `PUT /content/{slug}/{id}`
- **Headers:** `Authorization: Bearer <token>`
- **Body:** The same validated dynamic fields and publication fields as create. Required schema fields remain required on update. Omitted publication fields preserve publication state.
- **Response (200 OK):** Returns the updated item.

### 5. Delete Content
Delete a content item. Requires delete authorization.

- **Endpoint:** `DELETE /content/{slug}/{id}`
- **Headers:** `Accept: application/json`, `Authorization: Bearer <token>`
- **Body:** None.
- **Response:** 204 No Content.

### Request validation and errors

Register fields: `name` (required string, max 255), `email` (required unique valid email, max 255), `password` (required string, min 8) and matching `password_confirmation`. No admin exists: 403 `{"message":"User Creation is disabled"}`. Login requires `email` (valid email) and `password`. Invalid/suspended login: 422 `{"message":"The provided credentials are incorrect.","errors":{"email":["The provided credentials are incorrect."]}}`.

Dynamic fields use schema validation: required/nullable; strings for text/longtext, integers, booleans, valid dates/emails, arrays for JSON/components/dynamic zones, enum option strings, ULID strings for media/single relation (`<name>_id`) and arrays for multiple relations (`<name>[]`). Unique fields must be unique; component data is validated against its definition. Structured arrays may be sent with form-data bracket keys or as JSON. `locale` applies only to localized types; owners are assigned by the server and cannot be changed.

Example draft create (form-data): `title=Editorial draft`. With create authorization, 201: `{"data":{"id":"01KEXAMPLE123456789ABCDEFGH","user_id":null,"published_at":null,"title":"Editorial draft","created_at":"2026-11-27T10:00:00.000000Z","updated_at":"2026-11-27T10:00:00.000000Z","deleted_at":null}}`. An authorized update returns the same shape with 200; publication status is represented by `published_at`, not a synthesized `status` field.

Example authorized publishing update (form-data): `title=Released article`, `status=published`, or `published_at=2026-12-01 12:00:00` to schedule. `status=draft` clears the timestamp; if both fields are supplied, draft wins and published supplies the current time when no timestamp is set.

Common errors: missing/invalid token on a protected route: 401 `{"message":"Unauthenticated."}`; insufficient permission/capability: 403 `{"message":"This action is unauthorized."}` (middleware messages may differ); unknown entry/type, component, unverified table or unpublished detail without preview: 404 `{"message":"No query results for model [App\\Models\\DynamicEntity]."}` (message may include the requested ID). Invalid status: 422 `{"message":"The selected status is invalid.","errors":{"status":["The selected status is invalid."]}}`. Missing required title: 422 with `errors.title: ["The title field is required."]`. Clients should branch on HTTP status and validation keys rather than exact error text.

### 5. Webhooks (Event Notifications)
The system sends POST requests to registered URLs when specific events occur.

### Events
- `content.created`
- `content.updated`
- `content.deleted`

### Security (HMAC Signature)
Each request includes an `X-Hub-Signature-256` header. You must verify this signature using your secret key.

**Verification Example (PHP):**
```php
$signature = $request->header('X-Hub-Signature-256');
$hash = hash_hmac('sha256', $request->getContent(), $yourSecret);

if (!hash_equals($signature, $hash)) {
    abort(401, 'Invalid Signature');
}
```

### 6. Media API
Manage file uploads.

- **Endpoint:** `POST /media/upload`
- **Headers:** `Authorization: Bearer <token>`, `Content-Type: multipart/form-data`
- **Body:** `file` (Binary)
- **Response:**
  ```json
  {
    "id": "01kem...",
    "url": "/storage/uploads/..."
  }
  ```

---

## Dynamic Schema

When interacting with endpoints, the `{slug}` corresponds to the `slug` of your **Content Type**.
Example:
- Content Type: "Blog Post" -> Slug: `blog-post` (or plural `blog-posts` depending on your naming convention, usually singular slug in CMS definition, plural used optionally or singular). *Note: System usually expects the slug defined in ContentType.*

Common Fields:
- `id`: ULID (Unique Identifier)
- `created_at`: Date
- `updated_at`: Date
- `published_at`: Date (Nullable)
- `user_id`: ULID (Owner, if ownership enabled)

## Stabilized content and admin contracts

All content endpoints above accept `Accept: application/json`; protected API requests require the Bearer permissions and abilities listed above. Prefer multipart/form-data for writes; bracket keys such as `metadata[theme]=dark` encode structured arrays. For multipart updates use POST plus `_method=PUT`. Schema-required fields remain required on edit.

On localized types, `locale` is an optional nonempty string (maximum 20 characters), with a 2–3 letter language followed by optional hyphen/underscore-separated 2–8 alphanumeric subtags, for example `en`, `fr` or `en-US`. Create defaults to `en`; update preserves the existing locale if omitted. Nonlocalized types ignore locale input. Invalid localized values produce 422 with `errors.locale`. Owners/system columns are server controlled; `user_id` cannot be reassigned. JSON fields must be decoded arrays/objects, including on edits: form-data `metadata[theme]=dark` succeeds; raw `metadata={bad` produces 422 with `errors.metadata`.

Media fields use `<field>_id`; the media file must exist and the actor needs `view-media`. Singular relations use `<field>_id`; multiple relations use `<field>[]` with distinct existing string identifiers. IDs must belong to the declared noncomponent target. Content deletion physically removes the row, making its ID unavailable. A retained row with a non-null `deleted_at` marker is currently still readable and attachable subject to publication and access checks; the marker alone does not implement soft deletion. For API attachments to private targets, `view-content` plus `content:read` is required; attaching unpublished/future records requires `edit-content` plus `content:preview`. These checks do not grant read access. Example form-data `tags[]=01KEXAMPLE123456789ABCDEFGH` succeeds only for an accessible entry of the configured tag type; missing/wrong-type/inaccessible IDs return 422, for example `{"message":"The selected relation does not exist or is unavailable.","errors":{"tags.0":["The selected relation does not exist or is unavailable."]}}`. Saves and pivot synchronization commit together for database state.

`GET /api/content/{slug}` and `GET /api/content/{slug}/{id}` accept `populate=*`, a comma-separated direct relation list, or a numeric array (`populate[0]=tags`). Wildcard expands direct schema relation/media fields. Unknown names, nested/dotted forms and object-shaped values return 422 with `errors.populate`; at most 50 direct relations may be requested. Sparse `fields[]` retains the ID and any foreign keys necessary to load requested relations. Populated M2M fields serialize as arrays, e.g. `{"data":{"id":"01KEXAMPLE123456789ABCDEFGH","tags":[{"id":"01KEXAMPLE223456789ABCDEFGH","title":"News"}]}}` (other standard fields omitted here). Publication/private visibility filters apply to every related content record; inaccessible relations serialize as null or empty arrays.

A singleton has one retained row globally, across all locales. List returns `{"data":null}` before creation or a single object afterward. First authorized API create returns 201; a second create through either API or admin returns 400 `{"message":"Single type already exists."}` with JSON Accept. Retained soft-deleted rows also occupy the singleton slot. SQLite contention is serialized before the row check; no per-locale behavior is implied.

### Admin schema operations (session authentication)

These are `/admin` web routes, not Bearer API routes. They require an active admin session, CSRF token (`X-XSRF-TOKEN`/form `_token`) and the relevant schema permission. Submit form-data. `POST /admin/schema` needs `create-schema`; `PUT /admin/schema/{slug}` needs `edit-schema`; `DELETE /admin/schema/{slug}` needs `delete-schema`. Path `slug` is the stored schema slug. Delete has no body.

Create body: `name` required alphanumeric string, max 255; `fields` required array with at least one item. Update body: optional `fields` array of new fields only. Flags `is_public`, `has_ownership`, `is_component`, `is_single`, `is_localized` are optional booleans (omitted flags default false). Each field has required distinct `name` matching `[a-z][a-z0-9_]*`, required `type` from `text,longtext,integer,boolean,datetime,media,relation,json,enum,email,component,dynamic_zone`, optional array `settings`; relation/component settings require `related_content_type_id` of the correct kind; dynamic zones require an `allowed_component_ids` array; enum requires an `options` array. Common settings include `required`, `unique`, and relation `multiple`. Example: `name=Article`, `fields[0][name]=title`, `fields[0][type]=text`, `fields[0][settings][required]=1`.

Reserved system names (`id,user_id,locale,published_at,created_at,updated_at,deleted_at,status`), duplicate/generated physical columns, invalid targets, new self/shared-pair M2M fields, component/type transitions, unverified table ownership, and collection-to-singleton conversions with multiple retained rows are rejected. Referenced types cannot be deleted. SQLite is required for mutating schema operations; other engines receive a clear diagnostic rather than partially applied DDL. Unchanged updates on verified owned types perform no DDL.

Success: create redirects to `/admin/dashboard` with success flash; update/delete redirect to `/admin/schema`. Deleting a type also removes exclusively owned M2M pivot tables and their registry entries; ambiguous or unverified ownership blocks deletion before changes. Request-validation failures redirect back with field errors (422 JSON when requested). Service/preflight failures redirect back with session errors (`name` for create, `error` for update/delete); for example `error: "Content type is referenced by another schema field."` or `error: "Pivot ownership is ambiguous or unverified; deletion is blocked."`. Unauthorized requests return 403; expired sessions redirect to login. No schema definition is partially saved after a SQLite failure.

### Admin media folders

Active admin session and CSRF requirements are the same. `GET /admin/media-folders` requires `view-media`; `POST /admin/media-folders` requires `upload-media`; `PUT /admin/media-folders/{id}` requires `edit-media`; `DELETE /admin/media-folders/{id}` requires `delete-media`. The earlier duplicate route declarations are removed: viewer can list; author can list/create; editor can list/create/rename/delete. These roles do not independently grant panel access.

Folder requests have no query parameters. Create/update body: required string `name` (max 255) and optional nullable `parent_id` referencing an existing media-folder ULID. List returns 200 with a JSON folder array (including `parent` and `files_count`); create returns 201 with the folder, e.g. `{"id":"01KEXAMPLE123456789ABCDEFGH","name":"Editorial","parent_id":null}` plus timestamps; rename returns 200 with the updated object; delete returns 204 and moves child folders to root. Invalid name/parent produces 422 with validation keys. Self-parent update returns 422 `{"message":"A folder cannot be its own parent."}`. Deleting a folder containing files returns 422 `{"message":"Cannot delete folder with files. Please move or delete files first."}`. Unknown folder returns 404; insufficient permission returns 403. Example create form-data: `name=Editorial`, optional `parent_id=01KEXAMPLE223456789ABCDEFGH`.

### Panel staff policy and current content authority

Public `POST /api/auth/register` accepts only `name`, `email`, `password`, and `password_confirmation`; use multipart form-data and `Accept: application/json`. Password confirmation and existing uniqueness/password validation remain required. Extra `role`, `is_admin`, `can_access_admin` or `super-admin` fields cannot grant privilege: registration explicitly creates a nonstaff viewer. Example form fields: `name=Alex Reader`, `email=alex@example.test`, `password=ExamplePassword123!`, `password_confirmation=ExamplePassword123!`. Success remains HTTP 201 with the existing user/token response; invalid or duplicate email returns HTTP 422, for example `{"message":"The email has already been taken.","errors":{"email":["The email has already been taken."]}}`. Existing first-administrator setup prerequisites remain in effect.

Panel sessions use CSRF/session authentication; API clients use `Authorization: Bearer <token>` and `Accept: application/json`. Panel designation is not an API ability. Revoking `can_access_admin` invalidates web sessions/remembered login but preserves legitimate API tokens; suspension revokes tokens. Every API content action continues to require current permissions and token abilities, so stale roles cannot authorize a previously issued token.

For authenticated content update/delete (`PUT /api/content/{slug}/{id}`, `DELETE /api/content/{slug}/{id}`), owned types allow the owner, an editor, or an administrator, always with the corresponding current action permission and `content:write`/`content:delete` token ability. A role named super-admin alone is not an ownership bypass. Submitted `user_id` never transfers ownership. Ownerless schemas remain governed by action permissions. Publication keys `status` (`draft` or `published`) and `published_at` (nullable valid date) require both `publish-content` and `content:publish`, including explicit null/draft values; authors should omit both. JSON content requests keep their existing JSON body contract. An authorized owner can send `{"title":"Updated title"}` and receives HTTP 200 with the existing content resource; insufficient permission, ownership or ability returns HTTP 403. Anonymous published reads retain their existing contract, while private/draft reads and populated relations apply current visibility and ownership scopes.

Admin user creation (`POST /admin/users`, form-data, authenticated privileged session and CSRF header `X-CSRF-TOKEN`) adds optional boolean `can_access_admin`. Existing required fields are `name` (string, max 255), `email` (unique valid email, max 255), `password`/`password_confirmation` (matching current password policy), and `role` (existing web role). For example `name=Alex Editor`, `email=editor@example.test`, matching password fields, `role=editor`, `can_access_admin=1` creates staff without setting `is_admin`; successful requests redirect to `/admin/users`. Viewer/custom roles default to nonstaff. Updates (`PUT /admin/users/{user}`) require name/email and preserve omitted role/admission fields; nullable password changes require confirmation. `is_admin` is prohibited input; privileged designation follows the authorized super-admin role assignment. Only current privileged super-admins may change admission or assign elevated roles. Delegated managers can create viewers and edit public nonstaff accounts while preserving roles, but cannot submit admission/admin flags, elevated role assignments, or mutate staff/privileged targets, including suspension/deletion. Forbidden requests return HTTP 403; invalid fields return the normal session validation errors (or HTTP 422 for JSON clients). Reserved super-admin role name and grants cannot be changed.

Panel content list/create routes accept optional query `locale`, default `en`: a 2–3 letter initial tag followed by optional hyphen/underscore alphanumeric subtags, max 20 characters (for example `pt-BR`). Valid arbitrary locales are retained in navigation and pagination. Save redirects follow the saved locale; delete redirects preserve the deleted record's locale. Invalid locale yields validation errors. Locale does not redefine singleton uniqueness.

Media upload remains multipart form-data `file` (required file, maximum 2048 KB), optional existing folder metadata, authenticated permission/ability checks unchanged. Oversized files return HTTP 422 validation errors such as `{"message":"The file field must not be greater than 2048 kilobytes.","errors":{"file":["The file field must not be greater than 2048 kilobytes."]}}`; the interface announces the persistent error beside “Files up to 2 MB.” Existing type acceptance is unchanged.
