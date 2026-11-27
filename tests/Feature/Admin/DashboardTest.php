<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);
beforeEach(fn () => seedCmsRoles());

describe('Admin Dashboard', function () {
    it('allows admin access', function () {
        $admin = cmsUser('super-admin', ['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Dashboard')
            ->has('stats')
        );
    });

    it('shows correct stats', function () {
        $admin = cmsUser('super-admin', ['is_admin' => true]);
        User::factory()->count(4)->create(['is_admin' => false]); // Total 5 users

        $manager = app(\App\Services\SchemaManager::class);
        $blogType = $manager->createType('BlogPost', [['name' => 'title', 'type' => 'text']], true, true);
        $productType = $manager->createType('Product', [['name' => 'title', 'type' => 'text']], true, false);
        $entity = (new \App\Models\DynamicEntity)->bind($blogType->slug);
        foreach (range(1, 3) as $index) {
            $entity->create(['title' => 'Post '.$index, 'user_id' => $admin->id]);
        }

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Dashboard')
            ->where('stats.users', 5)
            ->where('stats.schemas', 2)
            ->has('stats.content_breakdown', 2)
            ->where('stats.content_breakdown.0.slug', 'blogpost')
            ->where('stats.content_breakdown.0.count', 3)
            ->where('stats.content_breakdown.1.slug', 'product')
            ->where('stats.content_breakdown.1.count', 0)
        );
    });
});
