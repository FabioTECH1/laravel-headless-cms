<?php

use App\Models\DynamicEntity;
use App\Services\SchemaManager;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => seedCmsRoles());

it('preserves localized JSON edits and rejects invalid input and identifiers', function () {
    app(SchemaManager::class)->createType('Record', [
        ['name' => 'data', 'type' => 'json'], ['name' => 'image', 'type' => 'media'],
    ], isLocalized: true);
    $this->actingAs(cmsUser('editor', ['is_admin' => true]));
    $this->post('/admin/content/record', ['data' => ['a' => 1], 'locale' => 'fr'])->assertRedirect()->assertSessionHasNoErrors();
    $item = (new DynamicEntity)->bind('record')->firstOrFail();
    $this->put('/admin/content/record/'.$item->id, ['data' => ['a' => 2]])->assertRedirect()->assertSessionHasNoErrors();
    expect($item->fresh()->locale)->toBe('fr');
    expect($item->fresh()->data)->toBe(['a' => 2]);
    $this->putJson('/admin/content/record/'.$item->id, ['data' => '{bad'])->assertUnprocessable();
    $this->putJson('/admin/content/record/'.$item->id, ['locale' => ['fr']])->assertUnprocessable();
    $this->putJson('/admin/content/record/'.$item->id, ['image_id' => 'missing'])->assertUnprocessable();
});

it('uses parent and target pivot keys in both alphabetical directions and serializes direct population', function (string $parent, string $target) {
    $manager = app(SchemaManager::class);
    $type = $manager->createType($target, [['name' => 'title', 'type' => 'text']], isPublic: true);
    $manager->createType($parent, [
        ['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $type->id]],
    ], isPublic: true);
    $targetSlug = strtolower($target);
    $parentSlug = strtolower($parent);
    $targetEntity = (new DynamicEntity)->bind($targetSlug);
    $first = $targetEntity->create(['title' => 'first', 'published_at' => now()->subMinute()]);
    $second = $targetEntity->create(['title' => 'second', 'published_at' => now()->subMinute()]);
    $parentEntity = (new DynamicEntity)->bind($parentSlug);
    $a = $parentEntity->create(['published_at' => now()->subMinute()]);
    $b = $parentEntity->create(['published_at' => now()->subMinute()]);
    $a->targets()->sync([$first->id]);
    $b->targets()->sync([$second->id]);
    expect($a->targets()->pluck($targetEntity->getTable().'.id')->all())->toBe([$first->id]);
    $this->getJson('/api/content/'.$parentSlug.'/'.$a->id.'?populate=*')->assertOk()->assertJsonPath('data.targets.0.id', $first->id)->assertJsonCount(1, 'data.targets');
    $this->getJson('/api/content/'.$parentSlug.'?populate=targets.nested')->assertUnprocessable();
    $this->getJson('/api/content/'.$parentSlug.'?populate[targets][bad]=x')->assertUnprocessable();
})->with([['Alpha', 'Zeta'], ['Zeta', 'Alpha']]);

it('rolls content attributes back if a pivot sync fails', function () {
    $manager = app(SchemaManager::class);
    $target = $manager->createType('Target', []);
    $type = $manager->createType('Record', [
        ['name' => 'title', 'type' => 'text'],
        ['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $target->id]],
    ]);
    $related = (new DynamicEntity)->bind('target')->create([]);
    $item = (new DynamicEntity)->bind('record')->create(['title' => 'old']);
    DB::unprepared("CREATE TRIGGER reject_sync BEFORE INSERT ON record_target BEGIN SELECT RAISE(ABORT, 'sync failed'); END");
    expect(fn () => App\Services\ContentWriter::update($item, ['title' => 'new'], ['targets' => [$related->id]]))->toThrow(Illuminate\Database\QueryException::class);
    expect($item->fresh()->title)->toBe('old');
    expect(fn () => App\Services\ContentWriter::create($type, (new DynamicEntity)->bind('record'), ['title' => 'new'], ['targets' => [$related->id]]))->toThrow(Illuminate\Database\QueryException::class);
    expect(DB::table('records')->count())->toBe(1);
});

it('rejects duplicate singletons on API and admin and unsafe singleton conversion', function () {
    $manager = app(SchemaManager::class);
    $manager->createType('Record', [], isSingle: true);
    $user = cmsUser('editor', ['is_admin' => true]);
    $this->withToken(cmsToken($user))->postJson('/api/content/record', [])->assertCreated();
    $this->postJson('/api/content/record', [])->assertStatus(400);
    $this->actingAs($user)->post('/admin/content/record', [])->assertStatus(400);
    $manager->createType('Collection', []);
    (new DynamicEntity)->bind('collection')->create([]);
    (new DynamicEntity)->bind('collection')->create([]);
    expect(fn () => $manager->updateType('collection', [], false, false, isSingle: true))->toThrow(InvalidArgumentException::class);
});

it('rolls back registration when role assignment fails', function () {
    Spatie\Permission\Models\Role::where('name', 'super-admin')->delete();
    $this->post('/admin/register', ['name' => 'First', 'email' => 'first@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertServerError();
    $this->assertDatabaseMissing('users', ['email' => 'first@example.com']);
});

it('keeps settings restricted for ordinary users', function () {
    $this->actingAs(cmsUser('viewer'))->get('/admin/settings')->assertForbidden();
});

it('validates target IDs type visibility and publication without granting attachment access', function () {
    $manager = app(SchemaManager::class);
    $private = $manager->createType('PrivateTarget', [], isPublic: false);
    $public = $manager->createType('PublicTarget', [], isPublic: true);
    $manager->createType('Record', [
        ['name' => 'target', 'type' => 'relation', 'settings' => ['related_content_type_id' => $public->id]],
        ['name' => 'private', 'type' => 'relation', 'settings' => ['related_content_type_id' => $private->id]],
        ['name' => 'targets', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $public->id]],
    ]);
    $published = (new DynamicEntity)->bind('publictarget')->create(['published_at' => now()->subMinute()]);
    $draft = (new DynamicEntity)->bind('publictarget')->create([]);
    $future = (new DynamicEntity)->bind('publictarget')->create(['published_at' => now()->addDay()]);
    $deleted = (new DynamicEntity)->bind('publictarget')->create(['published_at' => now()->subMinute()]);
    $deleted->delete();
    $hidden = (new DynamicEntity)->bind('privatetarget')->create(['published_at' => now()->subMinute()]);
    $user = cmsUser('author');
    $token = $user->createToken('write-only', ['content:write'])->plainTextToken;
    $this->withToken($token);
    foreach ([$draft->id, $future->id, $deleted->id, $hidden->id, 'missing'] as $id) {
        $this->postJson('/api/content/record', ['target_id' => $id])->assertUnprocessable();
        $this->postJson('/api/content/record', ['targets' => [$id]])->assertUnprocessable();
    }
    $this->postJson('/api/content/record', ['private_id' => $hidden->id])->assertUnprocessable();
    $this->postJson('/api/content/record', ['target_id' => $published->id, 'targets' => [$published->id]])->assertCreated();
    expect(DB::table('records')->count())->toBe(1);
});

it('keeps media folder routes on their individual role gates', function (string $role, bool $create, bool $edit, bool $delete) {
    $this->actingAs(cmsUser($role, ['is_admin' => true]));
    $this->getJson('/admin/media-folders')->assertOk();
    $response = $this->postJson('/admin/media-folders', ['name' => 'Folder']);
    if (! $create) {
        $response->assertForbidden();
    } else {
        $response->assertSuccessful();
    }
    $folder = App\Models\MediaFolder::create(['name' => 'Other']);
    $rename = $this->putJson('/admin/media-folders/'.$folder->id, ['name' => 'Renamed']);
    $edit ? $rename->assertSuccessful() : $rename->assertForbidden();
    $remove = $this->deleteJson('/admin/media-folders/'.$folder->id);
    $delete ? $remove->assertSuccessful() : $remove->assertForbidden();
})->with([
    ['viewer', false, false, false], ['author', true, false, false], ['editor', true, true, true],
]);

it('rolls API registration back when the installation viewer role is missing', function () {
    App\Models\User::factory()->create(['is_admin' => true]);
    Spatie\Permission\Models\Role::where('name', 'viewer')->delete();
    $this->postJson('/api/auth/register', [
        'name' => 'Public', 'email' => 'public@example.com',
        'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertServerError();
    $this->assertDatabaseMissing('users', ['email' => 'public@example.com']);
});

it('accepts author JSON creates and edits without publication authority and ignores nonlocalized locale', function () {
    app(SchemaManager::class)->createType('Record', [['name' => 'data', 'type' => 'json']], hasOwnership: true);
    $user = cmsUser('author', ['is_admin' => true]);
    $this->actingAs($user);
    $this->post('/admin/content/record', ['data' => ['a' => 1], 'locale' => 'fr', 'user_id' => 'spoof'])->assertRedirect()->assertSessionHasNoErrors();
    $item = (new DynamicEntity)->bind('record')->firstOrFail();
    $this->put('/admin/content/record/'.$item->id, ['data' => ['a' => 2], 'locale' => 'de', 'user_id' => 'spoof'])->assertRedirect()->assertSessionHasNoErrors();
    expect($item->fresh()->data)->toBe(['a' => 2]);
    expect($item->fresh()->user_id)->toBe($user->id);
    expect($item->fresh()->published_at)->toBeNull();
});
