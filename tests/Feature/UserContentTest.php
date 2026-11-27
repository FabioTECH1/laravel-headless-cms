<?php

use App\Models\User;
use App\Services\SchemaManager;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\postJson;

beforeEach(fn () => seedCmsRoles());

describe('Public Auth API', function () {
    it('allows user registration', function () {

        cmsUser('editor', ['is_admin' => true]);

        $response = postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertCreated()
            ->assertJsonStructure([
                'token',
                'user' => ['id', 'name', 'email'],
            ]);

        assertDatabaseHas('users', [
            'email' => 'john@example.com',
            'is_admin' => false,
        ]);
    });

    it('disallow user registration without an admin', function () {
        $response = postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertForbidden();
    });

    it('validates registration data', function () {
        postJson('/api/auth/register', [
            'name' => 'John',
            'email' => 'invalid-email',
            'password' => 'short',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    });

    it('allows user login', function () {
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => bcrypt('password123'),
        ]);

        $response = postJson('/api/auth/login', [
            'email' => 'test@example.com',
            'password' => 'password123',
        ]);

        $response->assertSuccessful()
            ->assertJsonStructure([
                'token',
                'user' => ['id', 'name', 'email'],
            ]);
    });

    it('rejects invalid credentials', function () {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => bcrypt('password123'),
        ]);

        postJson('/api/auth/login', [
            'email' => 'test@example.com',
            'password' => 'wrongpassword',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    });

    it('allows logout', function () {
        $user = cmsUser();
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/auth/logout');

        $response->assertSuccessful();

        // Token should be revoked
        expect($user->tokens()->count())->toBe(0);
    });
});

describe('Content Ownership', function () {
    beforeEach(function () {
        // Drop table if exists to prevent errors from previous runs
        \Illuminate\Support\Facades\Schema::dropIfExists('diaries');

        // Create schema with ownership enabled
        $schemaManager = app(SchemaManager::class);
        $schemaManager->createType(
            'Diaries', // Name 'Diaries' -> slug 'diaries'
            [
                ['name' => 'title', 'type' => 'text', 'settings' => ['required' => true]],
                ['name' => 'content', 'type' => 'longtext', 'settings' => []],
            ],
            isPublic: false,
            hasOwnership: true
        );

        $ct = \App\Models\ContentType::where('slug', 'diaries')->first();
        if (! $ct->has_ownership) {
            dump('SchemaManager failed to save has_ownership!', $ct->toArray());
        }
    });

    it('user can create owned content', function () {
        $user = cmsUser();

        $response = $this->withToken(cmsToken($user))->postJson('/api/content/diaries', [
            'title' => 'My First Diary',
            'content' => 'Today was a great day!',
        ]);

        $response->assertCreated();

        assertDatabaseHas('diaries', [
            'title' => 'My First Diary',
            'user_id' => $user->id,
        ]);
    });

    it('requires authentication for owned content', function () {
        postJson('/api/content/diaries', [
            'title' => 'My Diary',
            'content' => 'Content',
        ])->assertUnauthorized();
    });

    it('user cannot edit others content', function () {
        $userA = cmsUser();
        $userB = cmsUser();

        // User A creates content
        $response = $this->withToken(cmsToken($userA))->postJson('/api/content/diaries', [
            'title' => 'User A Diary',
            'content' => 'Private thoughts',
        ]);

        $response->assertCreated();
        $diaryId = $response->json('data.id');

        // User B tries to edit
        $this->withToken(cmsToken($userB))->putJson("/api/content/diaries/{$diaryId}", [
            'title' => 'Hacked!',
        ])->assertForbidden();
    });

    it('user cannot delete others content', function () {
        $userA = cmsUser();
        $userB = cmsUser();

        // User A creates content
        $response = $this->withToken(cmsToken($userA))->postJson('/api/content/diaries', [
            'title' => 'User A Diary',
            'content' => 'Private thoughts',
        ]);

        $response->assertCreated();
        $diaryId = $response->json('data.id');

        $userB->givePermissionTo('delete-content');
        // User B tries to delete
        $this->withToken(cmsToken($userB))->deleteJson("/api/content/diaries/{$diaryId}")
            ->assertForbidden();
    });

    it('admin can edit any content', function () {
        $user = cmsUser();
        $admin = cmsUser('editor', ['is_admin' => true]);

        // User creates content
        $response = $this->withToken(cmsToken($user))->postJson('/api/content/diaries', [
            'title' => 'User Diary',
            'content' => 'Content',
        ]);

        $response->assertCreated();
        $diaryId = $response->json('data.id');

        // Admin edits it
        $this->withToken(cmsToken($admin))->putJson("/api/content/diaries/{$diaryId}", [
            'title' => 'Admin Updated',
        ])->assertSuccessful();

        assertDatabaseHas('diaries', [
            'id' => $diaryId,
            'title' => 'Admin Updated',
        ]);
    });

    it('admin can delete any content', function () {
        $user = cmsUser();
        $admin = cmsUser('editor', ['is_admin' => true]);

        // User creates content
        $response = $this->withToken(cmsToken($user))->postJson('/api/content/diaries', [
            'title' => 'User Diary',
            'content' => 'Content',
        ]);

        $response->assertCreated();
        $diaryId = $response->json('data.id');

        // Admin deletes it
        $this->withToken(cmsToken($admin))->deleteJson("/api/content/diaries/{$diaryId}")
            ->assertNoContent();
    });

    it('user can edit their own content', function () {
        $user = cmsUser();

        // Create
        $response = $this->withToken(cmsToken($user))->postJson('/api/content/diaries', [
            'title' => 'Original Title',
            'content' => 'Original Content',
        ]);

        $response->assertCreated();
        $diaryId = $response->json('data.id');

        // Update
        $this->withToken(cmsToken($user))->putJson("/api/content/diaries/{$diaryId}", [
            'title' => 'Updated Title',
        ])->assertSuccessful();

        assertDatabaseHas('diaries', [
            'id' => $diaryId,
            'title' => 'Updated Title',
            'user_id' => $user->id,
        ]);
    });

    it('prevents user_id tampering', function () {
        $userA = cmsUser();
        $userB = cmsUser();

        // Try to create content with different user_id
        $response = $this->withToken(cmsToken($userA))->postJson('/api/content/diaries', [
            'title' => 'My Diary',
            'content' => 'Content',
            'user_id' => $userB->id, // Attempt to spoof
        ]);

        $response->assertCreated();

        // Should be assigned to authenticated user, not spoofed user
        assertDatabaseHas('diaries', [
            'title' => 'My Diary',
            'user_id' => $userA->id,
        ]);
    });
});
