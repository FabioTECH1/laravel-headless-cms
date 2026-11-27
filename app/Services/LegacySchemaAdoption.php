<?php

namespace App\Services;

use App\Models\ContentType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Explicit operator attestation is required: schema compatibility is not provenance. */
class LegacySchemaAdoption
{
    public function plan(): array
    {
        $types = ContentType::with('fields')->orderBy('id')->get();
        $mappings = [];
        $identities = [];
        $metadata = [];
        foreach ($types as $type) {
            $table = Str::plural(Str::snake($type->name));
            $this->identifier($table);
            if (isset($identities[$table])) {
                throw new InvalidArgumentException("Ambiguous content identity: {$table}");
            }
            $identities[$table] = $type->id;
            $metadata[] = [$type->getAttributes(), $type->fields->sortBy('id')->map->getAttributes()->values()->all()];
        }
        foreach ($types as $type) {
            if ($type->is_component) {
                continue;
            }
            $table = Str::plural(Str::snake($type->name));
            $columns = ['id' => ['ulid', false], 'created_at' => ['datetime', true], 'updated_at' => ['datetime', true], 'deleted_at' => ['datetime', true], 'published_at' => ['datetime', true]];
            $indexes = [['id', 'primary']];
            if ($type->has_ownership) {
                $columns['user_id'] = ['ulid', true];
                $indexes[] = ['user_id', 'index'];
            }
            if ($type->is_localized) {
                $columns['locale'] = ['string', false, 'en'];
                $indexes[] = ['locale', 'index'];
            }
            $fieldNames = [];
            foreach ($type->fields as $field) {
                if (isset($fieldNames[$field->name])) {
                    throw new InvalidArgumentException('Duplicate field metadata.');
                }
                $fieldNames[$field->name] = true;
                $this->identifier($field->name, false);
                if ($field->type === 'relation') {
                    $target = $types->firstWhere('id', $field->settings['related_content_type_id'] ?? null);
                    if (! $target || $target->is_component) {
                        throw new InvalidArgumentException('Missing or component relation target.');
                    }
                    if ($field->settings['multiple'] ?? false) {
                        $slugs = [Str::singular($type->slug), Str::singular($target->slug)];
                        sort($slugs);
                        $pivot = implode('_', $slugs);
                        $this->identifier($pivot);
                        if ($slugs[0] === $slugs[1] || isset($identities[$pivot]) || isset($mappings[$pivot])) {
                            throw new InvalidArgumentException("Ambiguous pivot identity: {$pivot}");
                        }
                        $pivotColumns = [$slugs[0].'_id' => ['ulid', false], $slugs[1].'_id' => ['ulid', false], 'created_at' => ['datetime', true], 'updated_at' => ['datetime', true]];
                        $pivotIndexes = [[$slugs[0].'_id', 'index'], [$slugs[1].'_id', 'index'], [implode(',', [$slugs[0].'_id', $slugs[1].'_id']), 'unique']];
                        $mappings[$pivot] = $this->mapping($pivot, $type->id, 'pivot', $pivotColumns, $pivotIndexes);

                        continue;
                    }
                }
                $kind = match ($field->type) {
                    'text', 'enum', 'email', 'relation', 'media' => 'string',
                    'longtext' => 'text', 'integer' => 'integer', 'boolean' => 'boolean',
                    'datetime' => 'datetime', 'json', 'component', 'dynamic_zone' => 'json',
                    default => throw new InvalidArgumentException('Unsupported legacy field type.'),
                };
                $relation = in_array($field->type, ['relation', 'media'], true);
                $name = $field->name.($relation ? '_id' : '');
                if (isset($columns[$name])) {
                    throw new InvalidArgumentException("Duplicate/system column: {$name}");
                }
                $columns[$name] = [$relation ? 'ulid' : $kind, $relation || ! ($field->settings['required'] ?? false)];
                if ($relation) {
                    $indexes[] = [$name, 'index'];
                }
            }
            if (isset($mappings[$table])) {
                throw new InvalidArgumentException("Content/pivot collision: {$table}");
            }
            $mappings[$table] = $this->mapping($table, $type->id, 'content', $columns, $indexes);
        }
        ksort($mappings);
        $plan = ['version' => 1, 'connection' => [DB::connection()->getDriverName(), DB::connection()->getDatabaseName(), config('database.connections.'.config('database.default').'.host')], 'metadata' => $metadata, 'mappings' => array_values($mappings)];
        $plan['approval_digest'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));

        return $plan;
    }

    public function adopt(array $plan, string $approval): int
    {
        return DB::transaction(function () use ($plan, $approval) {
            // Operators must quiesce metadata/DDL writers; schema inspection cannot lock DDL portably.
            DB::table('content_types')->orderBy('id')->lockForUpdate()->get();
            DB::table('content_fields')->orderBy('id')->lockForUpdate()->get();
            $current = $this->plan();
            if ($plan !== $current || ! hash_equals($current['approval_digest'], $approval)) {
                throw new InvalidArgumentException('Malformed, edited or stale plan/approval; generate and review a new plan.');
            }
            $inserted = 0;
            foreach ($current['mappings'] as $mapping) {
                $row = array_intersect_key($mapping, array_flip(['table_name', 'content_type_id', 'kind']));
                if (! DB::table('content_schema_tables')->where('table_name', $row['table_name'])->exists()) {
                    DB::table('content_schema_tables')->insert($row);
                    $inserted++;
                }
            }

            return $inserted;
        });
    }

    private function identifier(string $name, bool $table = true): void
    {
        // Legacy table names can start with digits; slug-derived pivots contain hyphens.
        // Field names follow the original alpha_dash validation, including Unicode.
        $pattern = $table ? '/\A[a-z0-9][a-z0-9_-]*\z/D' : '/\A[\pL\pM\pN_-]+\z/uD';
        if (! preg_match($pattern, $name) || ($table && SchemaManager::isReservedTable($name))) {
            throw new InvalidArgumentException("Unsafe/reserved identity: {$name}");
        }
    }

    private function mapping(string $table, string $owner, string $kind, array $expected, array $indexes): array
    {
        $this->identifier($table);
        if (! Schema::hasTable($table)) {
            throw new InvalidArgumentException("Missing legacy table: {$table}");
        }
        $columns = Schema::getColumns($table);
        $actualNames = array_column($columns, 'name');
        $expectedNames = array_keys($expected);
        sort($actualNames);
        sort($expectedNames);
        if ($actualNames !== $expectedNames) {
            throw new InvalidArgumentException("Unexpected columns on {$table}; foreign or drifted table.");
        }
        foreach ($columns as $column) {
            [$family, $nullable] = $expected[$column['name']];
            $allowed = match ($family) {
                'string', 'ulid' => ['varchar', 'char', 'character varying', 'bpchar'],
                'text' => ['text'], 'integer' => ['integer', 'int', 'int4'],
                'boolean' => ['tinyint', 'boolean', 'bool'],
                'datetime' => ['datetime', 'timestamp', 'timestamp without time zone'],
                'json' => ['text', 'json', 'jsonb'],
            };
            if (! in_array(strtolower($column['type_name']), $allowed, true) || (bool) $column['nullable'] !== $nullable || ($column['auto_increment'] ?? false) || ! empty($column['generation'])) {
                throw new InvalidArgumentException("Incompatible column: {$table}.{$column['name']}");
            }
            $default = $column['default'];
            $expectedDefault = $expected[$column['name']][2] ?? null;
            // PostgreSQL introspection retains the cast on a literal string default.
            $literalDefaults = [$expectedDefault, "'".$expectedDefault."'", '"'.$expectedDefault.'"'];
            $castLiteral = $expectedDefault !== null && preg_match('/\A\x27'.preg_quote($expectedDefault, '/').'\x27::(?:character varying|varchar|character|bpchar|text)(?:\([0-9]+\))?\z/D', (string) $default);
            if (($expectedDefault !== null && ! in_array($default, $literalDefaults, true) && ! $castLiteral) || ($expectedDefault === null && $default !== null)) {
                throw new InvalidArgumentException("Incompatible default: {$table}.{$column['name']}");
            }
            if ($family === 'ulid' && DB::connection()->getDriverName() !== 'sqlite' && ! preg_match('/(?:char|varchar|character)\(26\)/i', $column['type'])) {
                throw new InvalidArgumentException("Expected ULID column: {$table}.{$column['name']}");
            }
        }
        $physicalIndexes = Schema::getIndexes($table);
        $signatures = array_map(fn ($index) => [implode(',', $index['columns']), $index['primary'] ? 'primary' : ($index['unique'] ? 'unique' : 'index')], $physicalIndexes);
        sort($signatures);
        sort($indexes);
        if ($signatures !== $indexes) {
            throw new InvalidArgumentException("Incompatible indexes: {$table}");
        }
        $foreignKeys = Schema::getForeignKeys($table);
        $expectedForeignKeys = isset($expected['user_id']) ? [[['user_id'], 'users', ['id'], 'cascade']] : [];
        $actualForeignKeys = array_map(fn ($key) => [$key['columns'], $key['foreign_table'], $key['foreign_columns'], strtolower($key['on_delete'])], $foreignKeys);
        if ($actualForeignKeys !== $expectedForeignKeys) {
            throw new InvalidArgumentException("Incompatible foreign keys: {$table}");
        }
        $registered = DB::table('content_schema_tables')->where('table_name', $table)->first();
        if ($registered && ($registered->content_type_id !== $owner || $registered->kind !== $kind)) {
            throw new InvalidArgumentException("Registry collision: {$table}");
        }

        return ['table_name' => $table, 'content_type_id' => $owner, 'kind' => $kind, 'columns' => $columns, 'indexes' => $physicalIndexes, 'foreign_keys' => Schema::getForeignKeys($table)];
    }
}
