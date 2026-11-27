<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(fn () => seedCmsRoles());

describe('Admin Schema Management', function () {
    it('shows schema builder', function () {
        $admin = cmsUser('super-admin', ['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('admin.schema.create'));

        $response->assertStatus(200);
    });

    it('submits schema definition', function () {
        $admin = cmsUser('super-admin', ['is_admin' => true]);

        $response = $this->actingAs($admin)->post(route('admin.schema.store'), [
            'name' => 'BlogPost',
            'fields' => [
                ['name' => 'title', 'type' => 'text'],
                ['name' => 'content', 'type' => 'longtext'],
            ],
        ]);

        $response->assertRedirect(route('admin.dashboard'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('content_types', ['name' => 'BlogPost']);
        expect(Schema::hasTable('blog_posts'))->toBeTrue();
    });

    it('validates schema input', function () {
        $admin = cmsUser('super-admin', ['is_admin' => true]);

        $response = $this->actingAs($admin)->post(route('admin.schema.store'), [
            'name' => '',
            'fields' => [],
        ]);

        $response->assertSessionHasErrors(['name', 'fields']);
    });
});
