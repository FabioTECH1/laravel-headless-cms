<?php

namespace Tests\Feature\Admin;

use App\Services\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => seedCmsRoles());

describe('Admin Schema List', function () {
    it('lists schemas', function () {
        $admin = cmsUser('super-admin', ['is_admin' => true]);

        $manager = new SchemaManager;
        $manager->createType('BlogPost', [['name' => 'title', 'type' => 'text']]);

        $response = $this->actingAs($admin)->get(route('admin.schema.index'));

        $response->assertStatus(200)
            ->assertInertia(fn ($page) => $page
                ->component('Schema/Index')
                ->has('types', 1)
                ->where('types.0.name', 'BlogPost')
            );
    });
});
