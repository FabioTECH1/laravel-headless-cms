<?php

use App\Models\ContentType;
use App\Models\DynamicEntity;
use App\Models\User;
use App\Services\SchemaManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
    Http::preventStrayRequests();
    Http::fake();
    Storage::fake('public');
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->manager = new SchemaManager;
    $this->type = $this->manager->createType('SecurityArticle', [['name' => 'title', 'type' => 'text']], true);
    $this->item = (new DynamicEntity)->bind($this->type->slug)->create(['title' => 'Original', 'published_at' => now()->subDay()]);
    $this->url = '/api/content/'.$this->type->slug;
});

function securityToken($test, User $user): string
{
    Auth::forgetGuards();
    $test->flushHeaders();

    return $test->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('token');
}

function securityBearer($test, string $token): void
{
    Auth::forgetGuards();
    $test->flushHeaders();
    $test->withToken($token);
}

it('denies registration viewer writes and existing wildcard viewer tokens', function () {
    User::factory()->create(['is_admin' => true])->assignRole('super-admin');
    $token = $this->postJson('/api/auth/register', ['name' => 'Viewer', 'email' => 'viewer@example.test', 'password' => 'password', 'password_confirmation' => 'password'])->assertCreated()->json('token');
    $user = User::where('email', 'viewer@example.test')->first();
    expect($user->tokens()->first()->abilities)->toBe(['content:read']);
    foreach ([$token, $user->createToken('legacy')->plainTextToken] as $bearer) {
        securityBearer($this, $bearer);
        $this->postJson($this->url, ['title' => 'Attack'])->assertForbidden();
        $this->putJson($this->url.'/'.$this->item->id, ['title' => 'Attack', 'status' => 'published'])->assertForbidden();
        $this->deleteJson($this->url.'/'.$this->item->id)->assertForbidden();
    }
    $this->assertDatabaseHas('security_articles', ['id' => $this->item->id, 'title' => 'Original']);
});

it('allows editor operations but enforces token limits and live permission revocation', function () {
    $user = User::factory()->create();
    $user->assignRole('editor');
    $token = securityToken($this, $user);
    securityBearer($this, $token);
    $id = $this->postJson($this->url, ['title' => 'Created', 'status' => 'published'])->assertCreated()->json('data.id');
    $this->putJson($this->url.'/'.$id, ['title' => 'Updated'])->assertOk();
    securityBearer($this, $user->createToken('read only', ['content:read'])->plainTextToken);
    $this->putJson($this->url.'/'.$id, ['title' => 'Attack'])->assertForbidden();
    securityBearer($this, $token);
    $this->deleteJson($this->url.'/'.$id)->assertNoContent();
    $user->syncRoles(['viewer']);
    securityBearer($this, $token);
    $this->putJson($this->url.'/'.$this->item->id, ['title' => 'Attack'])->assertForbidden();
});

it('requires publishing authority for every publication representation in API and admin', function () {
    $user = User::factory()->create(['can_access_admin' => true]);
    $user->assignRole('author');
    $token = securityToken($this, $user);
    foreach ([['status' => 'published'], ['status' => 'draft'], ['published_at' => now()->toDateTimeString()], ['published_at' => null]] as $publication) {
        securityBearer($this, $token);
        $this->putJson($this->url.'/'.$this->item->id, ['title' => 'Attack'] + $publication)->assertForbidden();
        $this->postJson($this->url, ['title' => 'Attack'] + $publication)->assertForbidden();
        Auth::forgetGuards();
        $this->flushHeaders();
        $this->actingAs($user)->putJson('/admin/content/'.$this->type->slug.'/'.$this->item->id, ['title' => 'Attack'] + $publication)->assertForbidden();
    }
    Auth::forgetGuards();
    $this->flushHeaders();
    $this->actingAs($user)->putJson('/admin/content/'.$this->type->slug.'/'.$this->item->id, ['title' => 'Legitimate'])->assertRedirect();
});

it('keeps ownership restrictions for otherwise authorized tokens', function () {
    $owned = $this->manager->createType('OwnedSecurity', [['name' => 'title', 'type' => 'text']], true, true);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $other->assignRole('author');
    $other->givePermissionTo('delete-content');
    $item = (new DynamicEntity)->bind($owned->slug)->create(['title' => 'Owned', 'user_id' => $owner->id]);
    securityBearer($this, securityToken($this, $other));
    $this->putJson('/api/content/'.$owned->slug.'/'.$item->id, ['title' => 'Attack'])->assertForbidden();
    $this->deleteJson('/api/content/'.$owned->slug.'/'.$item->id)->assertForbidden();
});

it('restricts anonymous list detail and relation population to published content', function () {
    $entity = (new DynamicEntity)->bind($this->type->slug);
    $draft = $entity->create(['title' => 'Secret draft']);
    $scheduled = $entity->create(['title' => 'Secret scheduled', 'published_at' => now()->addDay()]);
    $parent = $this->manager->createType('SecurityParent', [['name' => 'article', 'type' => 'relation', 'settings' => ['related_content_type_id' => $this->type->id]]], true);
    $linked = (new DynamicEntity)->bind($parent->slug)->create(['article_id' => $draft->id, 'published_at' => now()->subDay()]);
    $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'data');
    foreach ([$draft, $scheduled] as $hidden) {
        $this->getJson($this->url.'/'.$hidden->id)->assertNotFound();
        $this->head($this->url.'/'.$hidden->id, ['Accept' => 'application/json'])->assertNotFound();
    }
    $this->getJson($this->url.'?status=draft')->assertForbidden();
    $this->getJson($this->url.'/'.$draft->id.'?status=draft')->assertForbidden();
    $this->getJson($this->url.'/'.$draft->id.'?status=unknown')->assertUnprocessable();
    $this->getJson('/api/content/'.$parent->slug.'/'.$linked->id.'?populate=article')->assertOk()->assertJsonPath('data.article', null)->assertJsonMissing(['title' => 'Secret draft']);
    $this->getJson($this->url.'/'.$this->item->id)->assertOk();
});

it('requires both real preview permission and preview capability and protects private content', function () {
    $draft = (new DynamicEntity)->bind($this->type->slug)->create(['title' => 'Secret']);
    $viewer = User::factory()->create();
    $viewer->assignRole('viewer');
    securityBearer($this, $viewer->createToken('legacy')->plainTextToken);
    $this->getJson($this->url.'?status=draft')->assertForbidden();
    $editor = User::factory()->create();
    $editor->assignRole('editor');
    securityBearer($this, $editor->createToken('limited', ['content:read'])->plainTextToken);
    $this->getJson($this->url.'?status=draft')->assertForbidden();
    securityBearer($this, securityToken($this, $editor));
    $this->getJson($this->url.'/'.$draft->id.'?status=draft')->assertOk()->assertJsonPath('data.title', 'Secret');
    $this->type->update(['is_public' => false]);
    Auth::forgetGuards();
    $this->flushHeaders();
    $this->getJson($this->url)->assertUnauthorized();
    securityBearer($this, securityToken($this, $viewer));
    $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'data');
    $viewer->syncRoles([]);
    Auth::forgetGuards();
    $this->getJson($this->url)->assertForbidden();
});

it('revokes tokens and blocks suspended login old tokens and old web sessions', function () {
    $user = User::factory()->create(['is_admin' => true]);
    $user->assignRole('super-admin');
    $token = securityToken($this, $user);
    $user->update(['suspended_at' => now()]);
    expect($user->tokens()->count())->toBe(0);
    Auth::forgetGuards();
    $this->flushHeaders();
    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertUnprocessable();
    securityBearer($this, $token);
    $this->deleteJson($this->url.'/'.$this->item->id)->assertUnauthorized();
    securityBearer($this, $user->createToken('post suspension')->plainTextToken);
    $this->getJson($this->url)->assertForbidden();
    Auth::forgetGuards();
    $this->flushHeaders();
    $this->actingAs($user)->withSession(['auth_session_version' => 0])->getJson('/admin/dashboard')->assertForbidden();
    $user->update(['suspended_at' => null]);
    Auth::forgetGuards();
    $this->actingAs($user)->withSession(['auth_session_version' => 0])->getJson('/admin/dashboard')->assertForbidden();
    Auth::forgetGuards();
    $this->post('/admin/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/admin/dashboard');
    $this->get('/admin/dashboard')->assertOk();
});

it('protects reserved and foreign tables against create delete update and cleanup paths', function () {
    foreach (['User', 'Role', 'Permission', 'Session', 'ContentType', 'MediaFile', 'PersonalAccessToken'] as $name) {
        expect(fn () => $this->manager->createType($name, [['name' => 'bad', 'type' => 'invalid']], false, false, true))->toThrow(Exception::class);
    }
    Schema::create('foreign_records', fn ($table) => $table->id());
    expect(fn () => $this->manager->createType('ForeignRecord', [], false, false, true))->toThrow(Exception::class);
    $legacy = ContentType::create(['name' => 'User', 'slug' => 'unsafe-user', 'is_component' => true]);
    $this->manager->updateType($legacy->slug, [['name' => 'metadata', 'type' => 'text']], false, false, true);
    $this->manager->deleteType($legacy->slug);
    expect(Schema::hasColumn('users', 'metadata'))->toBeFalse();
    expect(Schema::hasTable('users'))->toBeTrue();
    $foreign = ContentType::create(['name' => 'ForeignRecord', 'slug' => 'foreign-record', 'is_component' => false]);
    expect(fn () => $this->manager->deleteType($foreign->slug))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->manager->updateType($foreign->slug, [], false, false))->toThrow(InvalidArgumentException::class);
    expect(Schema::hasTable('foreign_records'))->toBeTrue();
});

it('preserves valid component and type lifecycle and rejects flag transition attacks', function () {
    $component = $this->manager->createType('SecurityBlock', [['name' => 'label', 'type' => 'text']], false, false, true);
    $this->manager->updateType($component->slug, [['name' => 'detail', 'type' => 'text']], false, false, true);
    expect(Schema::hasTable('security_blocks'))->toBeFalse();
    expect(fn () => $this->manager->updateType($component->slug, [], false, false, false))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->manager->updateType($this->type->slug, [], true, false, true))->toThrow(InvalidArgumentException::class);
    $this->manager->deleteType($component->slug);
    expect(fn () => $this->manager->createType('FailedSecurity', [['name' => 'bad', 'type' => 'unsupported']]))->toThrow(InvalidArgumentException::class);
    expect(Schema::hasTable('failed_securities'))->toBeFalse();
    $this->assertDatabaseMissing('content_types', ['slug' => 'failedsecurity']);
    $this->manager->deleteType($this->type->slug);
    expect(Schema::hasTable('security_articles'))->toBeFalse();
    expect(Schema::hasTable('users'))->toBeTrue();
});

it('enforces schema and suspension boundaries on admin routes with real roles', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $admin->assignRole('super-admin');
    $target = User::factory()->create();
    $target->assignRole('editor');
    $target->createToken('old');
    $this->actingAs($admin)->put('/admin/users/'.$target->id.'/suspend')->assertRedirect();
    expect($target->tokens()->count())->toBe(0);
    $this->post('/admin/schema', ['name' => 'User', 'is_component' => true, 'fields' => [['name' => 'label', 'type' => 'text']]])->assertSessionHasErrors('name');
    $legacy = ContentType::create(['name' => 'User', 'slug' => 'legacy-user', 'is_component' => true]);
    $this->delete('/admin/schema/'.$legacy->slug)->assertRedirect();
    expect(Schema::hasTable('users'))->toBeTrue();
    $this->post('/admin/content/'.$this->type->slug, ['title' => 'Admin published', 'status' => 'published'])->assertRedirect();
    $this->assertDatabaseHas('security_articles', ['title' => 'Admin published']);
});

it('rejects timestamp publication when an editor token lacks publishing capability', function () {
    $user = User::factory()->create();
    $user->assignRole('editor');
    securityBearer($this, $user->createToken('write only', ['content:write'])->plainTextToken);
    $this->putJson($this->url.'/'.$this->item->id, ['published_at' => now()->toDateTimeString()])->assertForbidden();
    $this->putJson($this->url.'/'.$this->item->id, ['title' => 'Allowed'])->assertOk();
});

it('filters unpublished and private targets in collection population', function () {
    $draft = (new DynamicEntity)->bind($this->type->slug)->create(['title' => 'Hidden related']);
    $parent = $this->manager->createType('ManySecurityParent', [['name' => 'articles', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $this->type->id]]], true);
    $linked = (new DynamicEntity)->bind($parent->slug)->create(['published_at' => now()->subDay()]);
    $linked->articles()->sync([$draft->id]);
    $this->getJson('/api/content/'.$parent->slug.'?populate=articles')->assertOk()->assertJsonMissing(['title' => 'Hidden related']);
    expect($linked->articles()->get())->toHaveCount(0);
    $this->type->update(['is_public' => false]);
    $this->getJson('/api/content/'.$parent->slug.'/'.$linked->id.'?populate=articles')->assertOk()->assertJsonMissing(['title' => 'Hidden related']);
});

it('cleans up only its own table after a pivot collision causes create failure', function () {
    Schema::create('cleanupparent_securityarticle', fn ($table) => $table->string('sentinel'));
    DB::table('cleanupparent_securityarticle')->insert(['sentinel' => 'Keep']);
    expect(fn () => $this->manager->createType('CleanupParent', [['name' => 'articles', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $this->type->id]]]))->toThrow(InvalidArgumentException::class);
    expect(Schema::hasTable('cleanup_parents'))->toBeFalse();
    expect(DB::table('cleanupparent_securityarticle')->value('sentinel'))->toBe('Keep');
    $this->assertDatabaseMissing('content_types', ['slug' => 'cleanupparent']);
    expect(Schema::hasTable('users'))->toBeTrue();
});
