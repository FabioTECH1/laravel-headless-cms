<?php

use App\Models\ContentType;
use App\Services\SchemaManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('rejects duplicate reserved generated and invalid target fields before mutation', function (array $fields) {
    expect(fn () => app(SchemaManager::class)->createType('Invalid', $fields))->toThrow(InvalidArgumentException::class);
    expect(ContentType::where('slug', 'invalid')->exists())->toBeFalse();
    expect(Schema::hasTable('invalids'))->toBeFalse();
})->with([
    [[['name' => 'id', 'type' => 'text']]],
    [[['name' => 'title', 'type' => 'text'], ['name' => 'title', 'type' => 'integer']]],
    [[['name' => 'cover', 'type' => 'media'], ['name' => 'cover_id', 'type' => 'text']]],
    [[['name' => 'target', 'type' => 'relation', 'settings' => ['related_content_type_id' => 'missing']]]],
]);

it('rolls metadata flags columns and data back after a real update DDL failure', function () {
    $manager = app(SchemaManager::class);
    $type = $manager->createType('Record', [['name' => 'title', 'type' => 'text']]);
    DB::table('records')->insert(['id' => 'record', 'title' => 'preserved']);
    $failing = new class extends SchemaManager
    {
        protected function ensurePivotTable(string $parentSlug, array $fieldData): void
        {
            parent::ensurePivotTable($parentSlug, $fieldData);
            throw new RuntimeException('Injected after pivot creation');
        }
    };
    $target = $manager->createType('Target', []);
    expect(fn () => $failing->updateType('record', [
        ['name' => 'added', 'type' => 'text'],
        ['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $target->id]],
    ], true, true, isLocalized: true))->toThrow(RuntimeException::class);
    expect($type->fresh()->is_public)->toBeFalse();
    expect($type->fresh()->has_ownership)->toBeFalse();
    expect(Schema::hasColumn('records', 'added'))->toBeFalse();
    expect(Schema::hasColumn('records', 'locale'))->toBeFalse();
    expect(Schema::hasTable('record_target'))->toBeFalse();
    $this->assertDatabaseMissing('content_fields', ['name' => 'added']);
    $this->assertDatabaseMissing('content_schema_tables', ['table_name' => 'record_target']);
    $this->assertDatabaseHas('records', ['id' => 'record', 'title' => 'preserved']);
});

it('rolls newly created content and pivot tables back together', function () {
    $target = app(SchemaManager::class)->createType('Target', []);
    $failing = new class extends SchemaManager
    {
        protected function ensurePivotTable(string $parentSlug, array $fieldData): void
        {
            parent::ensurePivotTable($parentSlug, $fieldData);
            throw new RuntimeException('Injected after pivot');
        }
    };
    expect(fn () => $failing->createType('Record', [
        ['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $target->id]],
    ]))->toThrow(RuntimeException::class);
    expect(Schema::hasTable('records'))->toBeFalse();
    expect(Schema::hasTable('record_target'))->toBeFalse();
    $this->assertDatabaseMissing('content_types', ['slug' => 'record']);
    $this->assertDatabaseMissing('content_schema_tables', ['table_name' => 'record_target']);
});

it('retains data through ownership and localization disable and reenable', function () {
    $manager = app(SchemaManager::class);
    $manager->createType('Record', [], hasOwnership: true, isLocalized: true);
    DB::table('records')->insert(['id' => 'record', 'locale' => 'fr']);
    $manager->updateType('record', [], false, false);
    $manager->updateType('record', [], false, true, isLocalized: true);
    $this->assertDatabaseHas('records', ['id' => 'record', 'locale' => 'fr']);
});

it('rejects referenced type deletion and ambiguous pivot declarations', function () {
    $manager = app(SchemaManager::class);
    $target = $manager->createType('Target', []);
    $field = ['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $target->id]];
    $type = $manager->createType('Record', [$field]);
    expect(fn () => $manager->deleteType('target'))->toThrow(InvalidArgumentException::class);
    $field['name'] = 'other';
    expect(fn () => $manager->updateType('record', [$field], false, false))->toThrow(InvalidArgumentException::class);
    $field['settings']['related_content_type_id'] = $type->id;
    expect(fn () => $manager->updateType('record', [$field], false, false))->toThrow(InvalidArgumentException::class);
});

it('deletes exclusive owned pivots and allows the same schema to be recreated', function () {
    $manager = app(SchemaManager::class);
    $target = $manager->createType('Target', []);
    $fields = [['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $target->id]]];
    $manager->createType('Record', $fields);
    DB::table('targets')->insert(['id' => 'preserved-target']);
    DB::table('record_target')->insert(['record_id' => 'old-record', 'target_id' => 'preserved-target']);

    $manager->deleteType('record');
    expect(Schema::hasTable('record_target'))->toBeFalse();
    $this->assertDatabaseMissing('content_schema_tables', ['table_name' => 'record_target']);
    $this->assertDatabaseHas('targets', ['id' => 'preserved-target']);
    $recreated = $manager->createType('Record', $fields);
    expect(Schema::hasTable('record_target'))->toBeTrue();
    $this->assertDatabaseHas('content_schema_tables', ['table_name' => 'record_target', 'content_type_id' => $recreated->id, 'kind' => 'pivot']);
    expect(DB::table('record_target')->count())->toBe(0);
});

it('preserves unverified or ambiguous pivots and parent metadata on deletion', function ($conflict) {
    $manager = app(SchemaManager::class);
    $target = $manager->createType('Target', []);
    $fields = [['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $target->id]]];
    $parent = $manager->createType('Record', $fields);
    DB::table('records')->insert(['id' => 'parent']);
    DB::table('record_target')->insert(['record_id' => 'parent', 'target_id' => 'target']);
    match ($conflict) {
        'foreign owner' => DB::table('content_schema_tables')->where('table_name', 'record_target')->update(['content_type_id' => $target->id]),
        'missing registry' => DB::table('content_schema_tables')->where('table_name', 'record_target')->delete(),
        'wrong kind' => DB::table('content_schema_tables')->where('table_name', 'record_target')->update(['kind' => 'content']),
        'shared claim' => $parent->fields()->create(array_replace($fields[0], ['name' => 'other_targets'])),
    };
    expect(fn () => $manager->deleteType('record'))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseHas('content_types', ['id' => $parent->id]);
    $this->assertDatabaseHas('records', ['id' => 'parent']);
    $this->assertDatabaseHas('record_target', ['record_id' => 'parent', 'target_id' => 'target']);
})->with(['foreign owner', 'missing registry', 'wrong kind', 'shared claim']);

it('rolls back pivot drops registry changes and parent deletion after a later failure', function () {
    $manager = app(SchemaManager::class);
    $target = $manager->createType('Target', []);
    $parent = $manager->createType('Record', [['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $target->id]]]);
    DB::table('records')->insert(['id' => 'parent']);
    DB::table('record_target')->insert(['record_id' => 'parent', 'target_id' => 'target']);
    DB::statement("CREATE TRIGGER fail_parent_delete BEFORE DELETE ON content_types WHEN OLD.slug = 'record' BEGIN SELECT RAISE(ABORT, 'injected failure'); END");

    expect(fn () => $manager->deleteType('record'))->toThrow(\Illuminate\Database\QueryException::class);
    $this->assertDatabaseHas('content_types', ['id' => $parent->id]);
    $this->assertDatabaseHas('records', ['id' => 'parent']);
    $this->assertDatabaseHas('record_target', ['record_id' => 'parent', 'target_id' => 'target']);
    $this->assertDatabaseHas('content_schema_tables', ['table_name' => 'record_target', 'content_type_id' => $parent->id]);
    $this->assertDatabaseHas('content_schema_tables', ['table_name' => 'records', 'content_type_id' => $parent->id]);
});
