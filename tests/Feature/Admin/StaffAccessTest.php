<?php

use App\Models\DynamicEntity;
use App\Models\User;
use App\Services\SchemaManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => seedCmsRoles());

it('requires explicit admission independently of roles and permissions on every panel route', function ($role) {
    $user = cmsUser($role);
    $this->post('/admin/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors();
    foreach (['dashboard', 'media', 'media-folders', 'schema', 'settings', 'users', 'roles', 'webhooks'] as $path) {
        $this->actingAs($user)->get('/admin/'.$path)->assertForbidden();
    }
    $this->actingAs($user)->post('/admin/logout')->assertRedirect();
})->with(['viewer', 'author', 'editor', 'super-admin']);

it('admits staff only with current effective CMS permissions and respects action boundaries', function () {
    $user = User::factory()->create(['can_access_admin' => true]);
    $this->actingAs($user)->get('/admin/dashboard')->assertForbidden();
    $user->assignRole('author');
    $this->actingAs($user)->get('/admin/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->missing('stats.users')->missing('stats.schemas')->missing('stats.php_version'));
    foreach (['schema', 'settings', 'users', 'roles', 'webhooks'] as $path) {
        $this->get('/admin/'.$path)->assertForbidden();
    }
    $user->syncRoles([]);
    $this->get('/admin/dashboard')->assertForbidden();
});

it('requires both the privileged flag and role for role and webhook management', function () {
    $user = cmsUser('super-admin', ['can_access_admin' => true]);
    $this->actingAs($user)->get('/admin/roles')->assertForbidden();
    $this->get('/admin/webhooks')->assertForbidden();
    $this->post('/admin/webhooks', [])->assertForbidden();
    $user->update(['is_admin' => true]);
    $this->get('/admin/roles')->assertOk();
});

it('revokes old web sessions and remember tokens without revoking legitimate API tokens', function () {
    $user = cmsUser('author', ['can_access_admin' => true, 'remember_token' => 'old-remember']);
    $token = $user->createToken('public-client', ['content:read']);
    $this->post('/admin/login', ['email' => $user->email, 'password' => 'password', 'remember' => true])->assertRedirect();
    $version = $user->fresh()->session_version;
    $user->refresh()->update(['can_access_admin' => false]);
    expect($user->fresh()->session_version)->toBe($version + 1);
    expect($user->fresh()->remember_token)->toBeNull();
    expect($user->tokens()->whereKey($token->accessToken->id)->exists())->toBeTrue();
    $this->get('/admin/dashboard')->assertForbidden();
    $user->update(['can_access_admin' => true]);
    $this->get('/admin/dashboard')->assertRedirect('/admin/login');
});

it('limits delegated managers to public viewer accounts and rejects every privilege grant or staff target mutation', function () {
    $manager = User::factory()->create(['can_access_admin' => true]);
    $manager->givePermissionTo(['view-users', 'create-users', 'edit-users', 'delete-users']);
    $staff = cmsUser('author', ['can_access_admin' => true]);
    $public = cmsUser('viewer');
    $data = ['name' => 'Public', 'email' => 'public@test.example', 'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'viewer'];
    $this->actingAs($manager)->post('/admin/users', $data)->assertRedirect();
    expect(User::where('email', $data['email'])->first()->can_access_admin)->toBeFalse();
    foreach (['can_access_admin' => true, 'is_admin' => true, 'role' => 'editor'] as $field => $value) {
        $this->post('/admin/users', array_replace($data, ['email' => 'forged@test.example', $field => $value]))->assertForbidden();
        $this->put('/admin/users/'.$public->id, ['name' => $public->name, 'email' => $public->email, $field => $value])->assertForbidden();
    }
    $this->put('/admin/users/'.$staff->id, ['name' => 'Attack', 'email' => $staff->email, 'password' => 'password123', 'password_confirmation' => 'password123'])->assertForbidden();
    $this->delete('/admin/users/'.$staff->id)->assertForbidden();
    $this->put('/admin/users/'.$staff->id.'/suspend')->assertForbidden();
    $this->put('/admin/users/'.$staff->id.'/unsuspend')->assertForbidden();
    $this->get('/admin/users')->assertInertia(fn (Assert $page) => $page->has('users.data', 2)->has('roles', 1)->where('roles.0.name', 'viewer'));
});

it('preserves omitted roles and privileged status and never seeds staff into super admin', function () {
    $admin = cmsUser('super-admin', ['is_admin' => true]);
    $this->actingAs($admin)->put('/admin/users/'.$admin->id, ['name' => 'Renamed', 'email' => $admin->email])->assertRedirect();
    expect($admin->fresh()->is_admin)->toBeTrue();
    $staff = cmsUser('editor', ['can_access_admin' => true]);
    app(\Database\Seeders\RoleSeeder::class)->run();
    expect($staff->fresh()->is_admin)->toBeFalse();
    expect($staff->fresh()->hasRole('super-admin'))->toBeFalse();
    $role = \Spatie\Permission\Models\Role::findByName('super-admin');
    $this->put('/admin/roles/'.$role->id, ['name' => 'renamed', 'permissions' => $role->permissions->pluck('name')->all()])->assertForbidden();
});

it('scopes owned rows and relation options and exposes server action capabilities', function () {
    $author = cmsUser('author', ['can_access_admin' => true]);
    $other = cmsUser('author', ['can_access_admin' => true]);
    $type = app(SchemaManager::class)->createType('StaffArticle', [['name' => 'title', 'type' => 'text']], true, true);
    $entity = (new DynamicEntity)->bind($type->slug);
    $mine = $entity->create(['title' => 'Mine', 'user_id' => $author->id]);
    $theirs = $entity->create(['title' => 'Hidden', 'user_id' => $other->id]);
    $this->actingAs($author)->get('/admin/content/'.$type->slug)->assertInertia(fn (Assert $page) => $page
        ->has('items.data', 1)->where('items.data.0.id', $mine->id)->where('items.data.0.capabilities.edit', true)->where('items.data.0.capabilities.delete', false));
    $this->get('/admin/content/'.$type->slug.'/'.$theirs->id.'/edit')->assertForbidden();
    $this->put('/admin/content/'.$type->slug.'/'.$theirs->id, ['title' => 'Attack'])->assertForbidden();
    $this->delete('/admin/content/'.$type->slug.'/'.$mine->id)->assertForbidden();
    $editor = cmsUser('editor', ['can_access_admin' => true]);
    $this->actingAs($editor)->put('/admin/content/'.$type->slug.'/'.$theirs->id, ['title' => 'Edited'])->assertRedirect();
    Auth::forgetGuards();
    $this->flushHeaders();
    $token = $editor->createToken('editor', ['content:write'])->plainTextToken;
    $this->withToken($token)->putJson('/api/content/'.$type->slug.'/'.$theirs->id, ['title' => 'API edited'])->assertOk();
    $editor->syncRoles([]);
    Auth::forgetGuards();
    $this->withToken($token)->putJson('/api/content/'.$type->slug.'/'.$theirs->id, ['title' => 'Revoked'])->assertForbidden();
});

it('keeps readonly singletons available and singleton ownership globally unique', function () {
    $author = cmsUser('author', ['can_access_admin' => true]);
    $viewer = cmsUser('viewer', ['can_access_admin' => true]);
    $type = app(SchemaManager::class)->createType('StaffSingleton', [['name' => 'title', 'type' => 'text']], true, true, false, true);
    $item = (new DynamicEntity)->bind($type->slug)->create(['title' => 'Owned', 'user_id' => $author->id]);
    $this->actingAs($viewer)->get('/admin/content/'.$type->slug)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canCreate', false)->has('items.data', 0));
    $this->get('/admin/content/'.$type->slug.'/'.$item->id.'/edit')->assertForbidden();
    $other = cmsUser('author', ['can_access_admin' => true]);
    $this->actingAs($other)->get('/admin/content/'.$type->slug)->assertOk();
    $this->post('/admin/content/'.$type->slug, ['title' => 'Duplicate'])->assertStatus(400);
});

it('preserves arbitrary valid locales through save navigation pagination and deletion', function () {
    $author = cmsUser('author', ['can_access_admin' => true]);
    $type = app(SchemaManager::class)->createType('StaffLocalized', [['name' => 'title', 'type' => 'text']], true, true, false, false, true);
    $this->actingAs($author)->get('/admin/content/'.$type->slug.'/create?locale=pt-BR')->assertInertia(fn (Assert $page) => $page->where('currentLocale', 'pt-BR'));
    $this->post('/admin/content/'.$type->slug, ['title' => 'Portuguese', 'locale' => 'pt-BR'])->assertRedirect('/admin/content/'.$type->slug.'?locale=pt-BR');
    $entity = (new DynamicEntity)->bind($type->slug);
    $item = $entity->first();
    $this->put('/admin/content/'.$type->slug.'/'.$item->id, ['title' => 'French', 'locale' => 'fr'])->assertRedirect('/admin/content/'.$type->slug.'?locale=fr');
    foreach (range(1, 10) as $number) {
        $entity->create(['title' => 'French '.$number, 'locale' => 'fr', 'user_id' => $author->id]);
    }
    $this->get('/admin/content/'.$type->slug.'?locale=fr')->assertInertia(fn (Assert $page) => $page->where('currentLocale', 'fr')->where('items.total', 11)->where('items.next_page_url', fn ($url) => str_contains($url, 'locale=fr')));
    $this->get('/admin/content/'.$type->slug.'?locale=bad!')->assertSessionHasErrors('locale');
    $editor = cmsUser('editor', ['can_access_admin' => true]);
    $this->actingAs($editor)->delete('/admin/content/'.$type->slug.'/'.$item->id)->assertRedirect('/admin/content/'.$type->slug.'?locale=fr');
});

it('batches scoped single relation labels and many relation counts without exposing other owners', function () {
    $author = cmsUser('author', ['can_access_admin' => true]);
    $other = cmsUser('author', ['can_access_admin' => true]);
    $manager = app(SchemaManager::class);
    $target = $manager->createType('StaffTarget', [['name' => 'title', 'type' => 'text']], false, true);
    $targetEntity = (new DynamicEntity)->bind($target->slug);
    $visible = $targetEntity->create(['title' => 'Visible label', 'user_id' => $author->id]);
    $hidden = $targetEntity->create(['title' => 'Secret label', 'user_id' => $other->id]);
    $type = $manager->createType('StaffSource', [
        ['name' => 'title', 'type' => 'text'],
        ['name' => 'link', 'type' => 'relation', 'settings' => ['related_content_type_id' => $target->id]],
        ['name' => 'links', 'type' => 'relation', 'settings' => ['related_content_type_id' => $target->id, 'multiple' => true]],
    ], true, true);
    $entity = (new DynamicEntity)->bind($type->slug);
    $row = $entity->create(['title' => 'Source', 'link_id' => $visible->id, 'user_id' => $author->id]);
    $row->links()->sync([$visible->id, $hidden->id]);
    $this->actingAs($author);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->get('/admin/content/'.$type->slug)->assertInertia(fn (Assert $page) => $page->where('items.data.0.link_summary', 'Visible label')->where('items.data.0.links_summary', 1));
    $one = count(DB::getQueryLog());
    foreach (range(1, 9) as $number) {
        $new = $entity->create(['title' => 'Row '.$number, 'link_id' => $visible->id, 'user_id' => $author->id]);
        $new->links()->sync([$visible->id, $hidden->id]);
    }
    DB::flushQueryLog();
    $this->get('/admin/content/'.$type->slug)->assertOk();
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual($one + 2);
    DB::disableQueryLog();
    $this->get('/admin/content/'.$type->slug.'/'.$row->id.'/edit')->assertInertia(fn (Assert $page) => $page->has('options.link', 1)->has('options.links', 1)->has('item.links', 1));
    $this->put('/admin/content/'.$type->slug.'/'.$row->id, ['title' => 'Forge', 'link_id' => $hidden->id])->assertSessionHasErrors('link_id');
});

it('ignores forged panel flags and roles at public registration and preserves published public reads', function () {
    cmsUser('super-admin', ['is_admin' => true]);
    $this->postJson('/api/auth/register', ['name' => 'Reader', 'email' => 'reader@example.test', 'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'super-admin', 'is_admin' => true, 'can_access_admin' => true])->assertCreated();
    $reader = User::where('email', 'reader@example.test')->first();
    expect($reader->is_admin)->toBeFalse();
    expect($reader->can_access_admin)->toBeFalse();
    expect($reader->hasRole('viewer'))->toBeTrue();
    $type = app(SchemaManager::class)->createType('StaffPublic', [['name' => 'title', 'type' => 'text']], true, true);
    (new DynamicEntity)->bind($type->slug)->create(['title' => 'Public publication', 'published_at' => now()->subMinute(), 'user_id' => $reader->id]);
    Auth::forgetGuards();
    $this->getJson('/api/content/'.$type->slug)->assertOk()->assertJsonPath('data.0.title', 'Public publication');
});
