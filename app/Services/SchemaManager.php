<?php

namespace App\Services;

use App\Models\ContentType;
use Exception;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SchemaManager
{
    public function createType(string $name, array $fields, bool $isPublic = false, bool $hasOwnership = false, bool $isComponent = false, bool $isSingle = false, bool $isLocalized = false): ContentType
    {
        $this->preflight(Str::slug($name), $fields);
        $this->assertTransactionalSchemaDriver();

        return DB::transaction(fn () => $this->createTypeInternal($name, $fields, $isPublic, $hasOwnership, $isComponent, $isSingle, $isLocalized));
    }

    public function updateType(string $slug, array $newFields, bool $isPublic, bool $hasOwnership, bool $isComponent = false, bool $isSingle = false, bool $isLocalized = false): void
    {
        $type = ContentType::where('slug', $slug)->with('fields')->firstOrFail();
        if (! $type->is_component) {
            $this->assertOwnedTable($type, Str::plural(Str::snake($type->name)));
        }
        $this->preflight($slug, $newFields, $type);
        if ($isSingle && ! $type->is_component && DB::table(Str::plural(Str::snake($type->name)))->count() > 1) {
            throw new InvalidArgumentException('A singleton cannot contain multiple records.');
        }
        $changed = $newFields || $type->is_public != $isPublic || $type->has_ownership != $hasOwnership || $type->is_component != $isComponent || $type->is_single != $isSingle || $type->is_localized != $isLocalized;
        if (! $changed) {
            return;
        }
        $this->assertTransactionalSchemaDriver();
        DB::transaction(fn () => $this->updateTypeInternal($slug, $newFields, $isPublic, $hasOwnership, $isComponent, $isSingle, $isLocalized));
    }

    private function assertTransactionalSchemaDriver(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new InvalidArgumentException('Mutating schema operations require SQLite; other drivers need verified DDL compensation.');
        }
    }

    private function preflight(string $slug, array $fields, ?ContentType $existing = null): void
    {
        $names = [];
        $columns = ['id', 'user_id', 'locale', 'published_at', 'created_at', 'updated_at', 'deleted_at', 'status'];
        $pairs = [];
        foreach ($existing?->fields ?? [] as $field) {
            $names[] = $field->name;
            $columns[] = in_array($field->type, ['relation', 'media']) ? $field->name.'_id' : $field->name;
            if ($field->type === 'relation' && ($field->settings['multiple'] ?? false)) {
                $pairs[] = $field->settings['related_content_type_id'] ?? null;
            }
        }
        foreach ($fields as $field) {
            if (! is_array($field) || (isset($field['settings']) && ! is_array($field['settings']))) {
                throw new InvalidArgumentException('Field settings must be an object.');
            }
            $name = $field['name'] ?? '';
            $kind = $field['type'] ?? '';
            if (! is_string($name) || ! is_string($kind) || ! preg_match('/^[a-z][a-z0-9_]*$/D', $name) || in_array($name, $names) || in_array($name, $columns)) {
                throw new InvalidArgumentException('Duplicate, reserved or invalid field name.');
            }
            if (! in_array($kind, ['text', 'longtext', 'integer', 'boolean', 'datetime', 'relation', 'media', 'json', 'component', 'dynamic_zone', 'enum', 'email'])) {
                throw new InvalidArgumentException('Unsupported field type: '.$kind);
            }
            $settings = $field['settings'] ?? [];
            foreach (['required', 'unique', 'multiple'] as $flag) {
                if (isset($settings[$flag]) && ! in_array($settings[$flag], [true, false, 0, 1, '0', '1'], true)) {
                    throw new InvalidArgumentException('Invalid boolean field setting: '.$flag);
                }
            }
            if ($kind === 'enum' && (empty($settings['options']) || ! is_array($settings['options']) || count(array_filter($settings['options'], 'is_string')) !== count($settings['options']))) {
                throw new InvalidArgumentException('Enum options must be a nonempty array of strings.');
            }
            if ($kind === 'dynamic_zone') {
                $ids = $settings['allowed_component_ids'] ?? null;
                $componentNames = $settings['allowed_components'] ?? null;
                if ($ids !== null && (! is_array($ids) || count(array_filter($ids, 'is_string')) !== count($ids) || ContentType::where('is_component', true)->whereIn('id', $ids)->count() !== count(array_unique($ids)))) {
                    throw new InvalidArgumentException('Invalid dynamic zone component IDs.');
                }
                if ($componentNames !== null && (! is_array($componentNames) || count(array_filter($componentNames, 'is_string')) !== count($componentNames) || ContentType::where('is_component', true)->whereIn('name', $componentNames)->count() !== count(array_unique($componentNames)))) {
                    throw new InvalidArgumentException('Invalid dynamic zone components.');
                }
            }
            $column = in_array($kind, ['relation', 'media']) ? $name.'_id' : $name;
            if (in_array($column, $columns) || ($existing && ! $existing->is_component && Schema::hasColumn(Str::plural(Str::snake($existing->name)), $column))) {
                throw new InvalidArgumentException('Physical column collision: '.$column);
            }
            $names[] = $name;
            $columns[] = $column;
            if (in_array($kind, ['relation', 'component'])) {
                $targetId = $settings['related_content_type_id'] ?? null;
                if (! is_string($targetId)) {
                    throw new InvalidArgumentException('A relation/component target ID is required.');
                }
                $target = ContentType::find($targetId);
                if (! $target || (bool) $target->is_component !== ($kind === 'component')) {
                    throw new InvalidArgumentException('Invalid relation/component target.');
                }
                if ($kind === 'relation' && ($field['settings']['multiple'] ?? false)) {
                    if ($target->slug === $slug || in_array($target->id, $pairs)) {
                        throw new InvalidArgumentException('Self or shared-pair many-to-many fields require an explicit pivot migration.');
                    }
                    $pivotSlugs = [Str::singular($slug), Str::singular($target->slug)];
                    sort($pivotSlugs);
                    $pivotName = implode('_', $pivotSlugs);
                    if (self::isReservedTable($pivotName) || Schema::hasTable($pivotName)) {
                        throw new InvalidArgumentException('New relation pivot collides with an existing or reserved table; explicit migration is required.');
                    }
                    // Reject reverse declarations too: pair storage represents one field only.
                    foreach ($target->fields as $reverse) {
                        if ($reverse->type === 'relation' && ($reverse->settings['multiple'] ?? false) && ($reverse->settings['related_content_type_id'] ?? null) === $existing?->id) {
                            throw new InvalidArgumentException('Reverse shared-pair declarations are ambiguous.');
                        }
                    }
                    $pairs[] = $target->id;
                }
            }
        }
    }

    private function createTypeInternal(string $name, array $fields, bool $isPublic = false, bool $hasOwnership = false, bool $isComponent = false, bool $isSingle = false, bool $isLocalized = false): ContentType
    {
        if (! ctype_alnum(str_replace(' ', '', $name))) {
            throw new InvalidArgumentException('Content Type name must be alphanumeric.');
        }

        $slug = Str::slug($name);
        $tableName = Str::plural(Str::snake($name));

        if (self::isReservedTable($tableName) || Schema::hasTable($tableName)) {
            throw new Exception("Table {$tableName} already exists.");
        }

        foreach (ContentType::all() as $existingType) {
            if (Str::plural(Str::snake($existingType->name)) === $tableName) {
                throw new InvalidArgumentException('Content table identity already exists.');
            }
        }
        $contentType = ContentType::create([
            'name' => $name,
            'slug' => $slug,
            'has_ownership' => $hasOwnership,
            'is_public' => $isPublic,
            'is_component' => $isComponent,
            'is_single' => $isSingle,
            'is_localized' => $isLocalized,
        ]);

        foreach ($fields as $fieldData) {
            if ($fieldData['type'] === 'dynamic_zone' && isset($fieldData['settings']['allowed_components'])) {
                $componentNames = $fieldData['settings']['allowed_components'];
                $componentIds = ContentType::whereIn('name', $componentNames)->pluck('id')->toArray();
                $fieldData['settings']['allowed_component_ids'] = $componentIds;
                unset($fieldData['settings']['allowed_components']);
            }

            $contentType->fields()->create([
                'name' => $fieldData['name'],
                'type' => $fieldData['type'],
                'settings' => $fieldData['settings'] ?? [],
            ]);
        }

        if ($isComponent) {
            return $contentType;
        }

        Schema::create($tableName, function (Blueprint $table) use ($fields, $hasOwnership, $isLocalized) {
            $table->ulid('id')->primary();

            // Add user_id foreign key if ownership is enabled
            if ($hasOwnership) {
                $table->foreignUlid('user_id')->nullable()->constrained()->onDelete('cascade');
                $table->index('user_id');
            }

            // Add locale column if localized
            if ($isLocalized) {
                $table->string('locale')->index()->default('en');
            }

            foreach ($fields as $fieldData) {
                if (($fieldData['type'] === 'relation') && ($fieldData['settings']['multiple'] ?? false)) {
                    continue; // Skip adding column to main table
                }
                $this->addColumn($table, $fieldData);
            }

            $table->timestamps();
            $table->softDeletes();
            $table->timestamp('published_at')->nullable();
        });

        DB::table('content_schema_tables')->insert(['table_name' => $tableName, 'content_type_id' => $contentType->id, 'kind' => 'content']);

        // Create Pivot Tables for Many-to-Many
        foreach ($fields as $fieldData) {
            if (($fieldData['type'] === 'relation') && ($fieldData['settings']['multiple'] ?? false)) {
                $this->ensurePivotTable($slug, $fieldData);
            }
        }

        return $contentType;

    }

    private function updateTypeInternal(string $slug, array $newFields, bool $isPublic, bool $hasOwnership, bool $isComponent = false, bool $isSingle = false, bool $isLocalized = false): void
    {
        $contentType = ContentType::where('slug', $slug)->firstOrFail();
        $tableName = Str::plural(Str::snake($contentType->name));
        if ($contentType->is_component !== $isComponent) {
            throw new InvalidArgumentException('Component/type transitions are not supported.');
        }
        if (! $isComponent) {
            $this->assertOwnedTable($contentType, $tableName);
        }

        $wasOwned = $contentType->has_ownership;
        $wasLocalized = $contentType->is_localized;

        // Update content type settings
        $contentType->update([
            'is_public' => $isPublic,
            'has_ownership' => $hasOwnership,
            'is_component' => $isComponent,
            'is_single' => $isSingle,
            'is_localized' => $isLocalized,
        ]);

        // Add user_id column if ownership is being enabled
        if (! $isComponent && $hasOwnership && ! $wasOwned && ! Schema::hasColumn($tableName, 'user_id')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignUlid('user_id')->nullable()->after('id')->constrained()->onDelete('cascade');
                $table->index('user_id');
            });
        }

        // Add locale column if localization is being enabled
        if (! $isComponent && $isLocalized && ! $wasLocalized && ! Schema::hasColumn($tableName, 'locale')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('locale')->index()->default('en')->after('id');
            });
        }

        // Add new fields if provided
        foreach ($newFields as $fieldData) {
            if ($fieldData['type'] === 'dynamic_zone' && isset($fieldData['settings']['allowed_components'])) {
                $componentNames = $fieldData['settings']['allowed_components'];
                $componentIds = ContentType::whereIn('name', $componentNames)->pluck('id')->toArray();
                $fieldData['settings']['allowed_component_ids'] = $componentIds;
                unset($fieldData['settings']['allowed_components']);
            }

            $contentType->fields()->create([
                'name' => $fieldData['name'],
                'type' => $fieldData['type'],
                'settings' => $fieldData['settings'] ?? [],
            ]);
        }

        // Add columns to database table for new fields
        if (! $isComponent && count($newFields) > 0) {
            Schema::table($tableName, function (Blueprint $table) use ($newFields) {
                foreach ($newFields as $fieldData) {
                    if (($fieldData['type'] === 'relation') && ($fieldData['settings']['multiple'] ?? false)) {
                        continue;
                    }
                    $this->addColumn($table, $fieldData);
                }
            });

            // Handle M2M pivot tables for new fields
            foreach ($newFields as $fieldData) {
                if (($fieldData['type'] === 'relation') && ($fieldData['settings']['multiple'] ?? false)) {
                    $this->ensurePivotTable($contentType->slug, $fieldData);
                }
            }
        }

    }

    protected function addColumn(Blueprint $table, array $fieldData): void
    {
        $name = $fieldData['name'];
        $type = $fieldData['type'];

        $column = match ($type) {
            'text' => $table->string($name),
            'longtext' => $table->text($name),
            'integer' => $table->integer($name),
            'boolean' => $table->boolean($name),
            'datetime' => $table->dateTime($name),
            'relation' => $table->ulid($name.'_id')->nullable()->index(),
            'media' => $table->ulid($name.'_id')->nullable()->index(),
            'json', 'component', 'dynamic_zone' => $table->json($name),
            'enum' => $table->string($name),
            'email' => $table->string($name),
            default => throw new InvalidArgumentException("Unsupported field type: {$type}"),
        };

        // Relations and media are already nullable by default above, so we skip them.
        if (! in_array($type, ['relation', 'media'])) {
            $isRequired = $fieldData['settings']['required'] ?? false;

            if (! $isRequired) {
                $column->nullable();
            }
        }
    }

    public function deleteType(string $slug): void
    {
        $this->assertTransactionalSchemaDriver();
        DB::transaction(fn () => $this->deleteTypeInternal($slug));
    }

    private function deleteTypeInternal(string $slug): void
    {
        $contentType = ContentType::where('slug', $slug)->firstOrFail();
        foreach (\App\Models\ContentField::whereIn('type', ['relation', 'component', 'dynamic_zone'])->get() as $field) {
            if (($field->settings['related_content_type_id'] ?? null) === $contentType->id || in_array($contentType->id, $field->settings['allowed_component_ids'] ?? [])) {
                throw new InvalidArgumentException('Content type is referenced by another schema field.');
            }
        }
        $this->assertTransactionalSchemaDriver();
        $tableName = Str::plural(Str::snake($contentType->name));

        if (! $contentType->is_component) {
            $this->assertOwnedTable($contentType, $tableName);
            $pivots = $this->exclusiveOwnedPivots($contentType);
            foreach ($pivots as $pivot) {
                Schema::dropIfExists($pivot);
                DB::table('content_schema_tables')->where('table_name', $pivot)->delete();
            }
            Schema::dropIfExists($tableName);
            DB::table('content_schema_tables')->where('table_name', $tableName)->delete();
        }
        $contentType->delete();
    }

    private function exclusiveOwnedPivots(ContentType $type): array
    {
        $claims = [];
        $types = ContentType::all()->keyBy('id');
        foreach (\App\Models\ContentField::where('type', 'relation')->get() as $field) {
            if (! ($field->settings['multiple'] ?? false)) {
                continue;
            }
            $parent = $types->get($field->content_type_id);
            $target = $types->get($field->settings['related_content_type_id'] ?? null);
            if (! $parent || ! $target || $parent->is_component || $target->is_component) {
                if ($field->content_type_id === $type->id) {
                    throw new InvalidArgumentException('Pivot ownership is ambiguous; deletion is blocked.');
                }

                continue;
            }
            $slugs = [Str::singular($parent->slug), Str::singular($target->slug)];
            sort($slugs);
            $claims[implode('_', $slugs)][] = $parent->id;
        }
        $pivots = [];
        foreach ($claims as $table => $owners) {
            if (! in_array($type->id, $owners, true)) {
                continue;
            }
            $contentCollision = $types->contains(fn ($candidate) => Str::plural(Str::snake($candidate->name)) === $table);
            $registered = DB::table('content_schema_tables')->where('table_name', $table)->first();
            if (count($owners) !== 1 || $contentCollision || self::isReservedTable($table) || ! $registered || $registered->kind !== 'pivot' || $registered->content_type_id !== $type->id) {
                throw new InvalidArgumentException('Pivot ownership is ambiguous or unverified; deletion is blocked.');
            }
            $pivots[] = $table;
        }
        $registeredPivots = DB::table('content_schema_tables')->where('content_type_id', $type->id)->where('kind', 'pivot')->pluck('table_name')->all();
        sort($pivots);
        sort($registeredPivots);
        if ($pivots !== $registeredPivots) {
            throw new InvalidArgumentException('Pivot registry and schema disagree; deletion is blocked.');
        }

        return $pivots;
    }

    public static function isReservedTable(string $name): bool
    {
        $reserved = ['users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations', 'personal_access_tokens', 'permissions', 'roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions', 'content_types', 'content_fields', 'content_schema_tables', 'media_files', 'media_folders', 'webhooks'];
        foreach (['session.table', 'cache.stores.database.table', 'cache.stores.database.lock_table', 'queue.connections.database.table', 'queue.batching.table', 'queue.failed.table', 'database.migrations.table'] as $key) {
            if (is_string(config($key))) {
                $reserved[] = config($key);
            }
        }
        foreach (config('permission.table_names', []) as $table) {
            $reserved[] = $table;
        }

        return in_array(strtolower($name), array_map('strtolower', $reserved), true);
    }

    private function assertOwnedTable(ContentType $type, string $table): void
    {
        if (self::isReservedTable($table) || ! DB::table('content_schema_tables')->where('table_name', $table)->where('content_type_id', $type->id)->where('kind', 'content')->exists()) {
            throw new InvalidArgumentException('Table ownership is unverified; schema changes are blocked.');
        }
    }

    protected function ensurePivotTable(string $parentSlug, array $fieldData): void
    {
        $relatedTypeId = $fieldData['settings']['related_content_type_id'];
        $relatedType = ContentType::find($relatedTypeId);

        if (! $relatedType) {
            return;
        }

        // Convention: alphabetical order of singular slugs
        $slugs = [Str::singular($parentSlug), Str::singular($relatedType->slug)];
        sort($slugs);
        $pivotTableName = implode('_', $slugs);

        if (self::isReservedTable($pivotTableName)) {
            throw new InvalidArgumentException('Reserved pivot table name.');
        }
        if (Schema::hasTable($pivotTableName)) {
            if (! DB::table('content_schema_tables')->where('table_name', $pivotTableName)->where('kind', 'pivot')->exists()) {
                throw new InvalidArgumentException('Pivot table ownership is unverified.');
            }

            return;
        }

        Schema::create($pivotTableName, function (Blueprint $table) use ($slugs) {
            $table->ulid($slugs[0].'_id')->index();
            $table->ulid($slugs[1].'_id')->index();
            $table->timestamps();

            $table->unique([$slugs[0].'_id', $slugs[1].'_id']);
        });
        DB::table('content_schema_tables')->insert(['table_name' => $pivotTableName, 'content_type_id' => ContentType::where('slug', $parentSlug)->value('id'), 'kind' => 'pivot']);
    }
}
