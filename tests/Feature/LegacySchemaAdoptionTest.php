<?php

use App\Models\ContentType;
use App\Models\DynamicEntity;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\PreRegistrySchemaManager;

require_once __DIR__.'/../Fixtures/PreRegistrySchemaManager.php';

beforeEach(function () {
    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
    Http::preventStrayRequests();
    Http::fake();
    Storage::fake('public');
    // Restore exactly the old migration schema, then build legacy data without SchemaManager/registry.
    $migration = require database_path('migrations/2026_11_27_000001_track_schema_ownership_and_session_version.php');
    $migration->down();
    $this->article = ContentType::create(['name' => 'LegacyArticle', 'slug' => 'legacyarticle', 'is_public' => true]);
    $this->tag = ContentType::create(['name' => 'LegacyTag', 'slug' => 'legacytag', 'is_public' => true]);
    foreach ([$this->article, $this->tag] as $type) {
        $type->fields()->create(['name' => 'title', 'type' => 'text', 'settings' => []]);
        Schema::create(Str::plural(Str::snake($type->name)), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('title')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->timestamp('published_at')->nullable();
        });
    }
    $this->article->fields()->create(['name' => 'tags', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $this->tag->id]]);
    Schema::create('legacyarticle_legacytag', function (Blueprint $table) {
        $table->ulid('legacyarticle_id')->index();
        $table->ulid('legacytag_id')->index();
        $table->timestamps();
        $table->unique(['legacyarticle_id', 'legacytag_id']);
    });
    $this->articleId = (string) Str::ulid();
    $this->tagId = (string) Str::ulid();
    DB::table('legacy_articles')->insert(['id' => $this->articleId, 'title' => 'Preserved article', 'published_at' => now()->subDay()]);
    DB::table('legacy_tags')->insert(['id' => $this->tagId, 'title' => 'Preserved tag', 'published_at' => now()->subDay()]);
    DB::table('legacyarticle_legacytag')->insert(['legacyarticle_id' => $this->articleId, 'legacytag_id' => $this->tagId]);
    expect(Schema::hasTable('content_schema_tables'))->toBeFalse();
    $migration->up();
    expect(DB::table('content_schema_tables')->count())->toBe(0);
    $this->planPath = sys_get_temp_dir().'/cms-adoption-'.Str::uuid().'.json';
});

afterEach(function () {
    @unlink($this->planPath);
});

function legacyPlan($test): array
{
    $test->artisan('content-schema:adopt', ['--plan' => $test->planPath])->assertSuccessful();
    expect(DB::table('content_schema_tables')->count())->toBe(0);

    return json_decode(file_get_contents($test->planPath), true, 512, JSON_THROW_ON_ERROR);
}

function legacyApply($test, array $plan, array $options = []): \Illuminate\Testing\PendingCommand
{
    file_put_contents($test->planPath, json_encode($plan));

    return $test->artisan('content-schema:adopt', $options + ['--apply' => $test->planPath, '--approve' => $plan['approval_digest'], '--confirm-provenance' => true]);
}

it('restores pre-remediation content API admin and pivot access through approved CLI adoption', function () {
    $this->getJson('/api/content/legacyarticle')->assertNotFound();
    $this->getJson('/api/content/legacyarticle/'.$this->articleId)->assertNotFound();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = User::factory()->create(['is_admin' => true]);
    $admin->assignRole('super-admin');
    $this->post('/admin/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/admin/dashboard');
    $this->get('/admin/content/legacyarticle')->assertNotFound();
    $plan = legacyPlan($this);
    expect(array_column($plan['mappings'], 'table_name'))->toBe(['legacy_articles', 'legacy_tags', 'legacyarticle_legacytag']);
    legacyApply($this, $plan)->expectsOutputToContain('Adopted 3 tables')->assertSuccessful();
    $this->getJson('/api/content/legacyarticle')->assertOk()->assertJsonPath('data.0.title', 'Preserved article');
    $this->getJson('/api/content/legacyarticle/'.$this->articleId)->assertOk()->assertJsonPath('data.title', 'Preserved article');
    $this->get('/admin/content/legacyarticle')->assertOk();
    $entity = (new DynamicEntity)->bind('legacyarticle')->findOrFail($this->articleId);
    expect($entity->tags()->first()->id)->toBe($this->tagId);
    expect(DB::table('legacyarticle_legacytag')->count())->toBe(1);
    legacyApply($this, $plan)->expectsOutputToContain('Adopted 0 tables')->assertSuccessful();
    expect(DB::table('content_schema_tables')->count())->toBe(3);
});

it('requires exact explicit provenance approval', function () {
    $plan = legacyPlan($this);
    $this->artisan('content-schema:adopt', ['--apply' => $this->planPath, '--approve' => $plan['approval_digest']])->assertFailed();
    legacyApply($this, $plan, ['--approve' => str_repeat('0', 64)])->assertFailed();
    expect(DB::table('content_schema_tables')->count())->toBe(0);
});

it('rejects edited malformed duplicate or partial plans atomically', function ($change) {
    $plan = legacyPlan($this);
    match ($change) {
        'foreign mapping' => $plan['mappings'][0]['table_name'] = 'users',
        'duplicate' => $plan['mappings'][] = $plan['mappings'][0],
        'partial' => array_pop($plan['mappings']),
        'unknown format' => $plan['version'] = 2,
    };
    legacyApply($this, $plan)->assertFailed();
    expect(DB::table('content_schema_tables')->count())->toBe(0);
})->with(['foreign mapping', 'duplicate', 'partial', 'unknown format']);

it('rejects invalid JSON without writes', function () {
    file_put_contents($this->planPath, '{');
    $this->artisan('content-schema:adopt', ['--apply' => $this->planPath, '--approve' => 'bad', '--confirm-provenance' => true])->assertFailed();
    expect(DB::table('content_schema_tables')->count())->toBe(0);
});

it('rejects stale metadata schema indexes registry conflicts and ambiguous identities', function ($change) {
    $plan = legacyPlan($this);
    match ($change) {
        'metadata' => $this->article->update(['is_public' => false]),
        'columns' => Schema::table('legacy_tags', fn ($t) => $t->string('foreign_column')->nullable()),
        'indexes' => Schema::table('legacy_tags', fn ($t) => $t->index('title')),
        'registry' => DB::table('content_schema_tables')->insert(['table_name' => 'legacy_tags', 'content_type_id' => 'foreign', 'kind' => 'content']),
        'name collision' => ContentType::create(['name' => 'LegacyArticles', 'slug' => 'collision']),
        'reserved' => ContentType::create(['name' => 'User', 'slug' => 'reserved']),
        'component target' => $this->tag->update(['is_component' => true]),
        'component source' => $this->article->update(['is_component' => true]),
        'duplicate column' => $this->article->fields()->create(['name' => 'title', 'type' => 'text']),
        'missing unique' => Schema::table('legacyarticle_legacytag', fn ($t) => $t->dropUnique(['legacyarticle_id', 'legacytag_id'])),
        'duplicate pivot' => $this->article->fields()->create(['name' => 'other_tags', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $this->tag->id]]),
    };
    $count = DB::table('content_schema_tables')->count();
    legacyApply($this, $plan)->assertFailed();
    expect(DB::table('content_schema_tables')->count())->toBe($count);
})->with(['metadata', 'columns', 'indexes', 'registry', 'name collision', 'reserved', 'component target', 'component source', 'duplicate column', 'missing unique', 'duplicate pivot']);

it('refuses a foreign physical shape even with matching legacy metadata', function () {
    Schema::drop('legacy_tags');
    Schema::create('legacy_tags', fn ($t) => $t->id());
    $this->artisan('content-schema:adopt', ['--plan' => $this->planPath])->assertFailed();
    expect(DB::table('content_schema_tables')->count())->toBe(0);
});

it('retains ordinary owned localized schema lifecycle after adoption', function () {
    $plan = legacyPlan($this);
    legacyApply($this, $plan)->assertSuccessful();
    $manager = app(\App\Services\SchemaManager::class);
    $type = $manager->createType('OrdinaryEntry', [['name' => 'title', 'type' => 'text']], false, true, false, false, true);
    // New legitimate tables also have a compatible inventory; ownership/localization are supported.
    expect(app(\App\Services\LegacySchemaAdoption::class)->plan()['mappings'])->toHaveCount(4);
    $manager->updateType($type->slug, [['name' => 'summary', 'type' => 'longtext']], false, true, false, false, true);
    expect(Schema::hasColumn('ordinary_entries', 'summary'))->toBeTrue();
    $manager->deleteType($type->slug);
    expect(Schema::hasTable('ordinary_entries'))->toBeFalse();
});

it('rolls back every registry insert if a later write fails', function () {
    $plan = legacyPlan($this);
    DB::statement("CREATE TRIGGER fail_adoption BEFORE INSERT ON content_schema_tables WHEN NEW.table_name = 'legacy_tags' BEGIN SELECT RAISE(ABORT, 'injected failure'); END");
    legacyApply($this, $plan)->assertFailed();
    expect(DB::table('content_schema_tables')->count())->toBe(0);
    expect(DB::table('legacy_articles')->value('title'))->toBe('Preserved article');
    expect(DB::table('legacyarticle_legacytag')->count())->toBe(1);
});

it('adopts digit-leading types and multiword pivots created by the archived service', function () {
    $migration = require database_path('migrations/2026_11_27_000001_track_schema_ownership_and_session_version.php');
    $migration->down();
    $creator = new PreRegistrySchemaManager;
    $tag = $creator->createType('Topic Tag', [['name' => 'title', 'type' => 'text']], true);
    $post = $creator->createType('Blog Post', [
        ['name' => 'title', 'type' => 'text'],
        ['name' => 'tags', 'type' => 'relation', 'settings' => ['multiple' => true, 'related_content_type_id' => $tag->id]],
    ], true);
    $reports = $creator->createType('2026 Reports', [['name' => 'Title-2026', 'type' => 'text']], true);
    $postId = (string) Str::ulid();
    $tagId = (string) Str::ulid();
    $reportId = (string) Str::ulid();
    DB::table('blog_posts')->insert(['id' => $postId, 'title' => 'Old post', 'published_at' => now()->subDay()]);
    DB::table('topic_tags')->insert(['id' => $tagId, 'title' => 'Old tag', 'published_at' => now()->subDay()]);
    DB::table('blog-post_topic-tag')->insert(['blog-post_id' => $postId, 'topic-tag_id' => $tagId]);
    DB::table('2026_reports')->insert(['id' => $reportId, 'Title-2026' => 'Old report', 'published_at' => now()->subDay()]);
    $migration->up();

    $plan = legacyPlan($this);
    expect(array_column($plan['mappings'], 'table_name'))->toContain('blog-post_topic-tag', '2026_reports');
    legacyApply($this, $plan)->assertSuccessful();
    $this->getJson('/api/content/'.$post->slug.'/'.$postId)->assertOk()->assertJsonPath('data.title', 'Old post');
    $this->getJson('/api/content/'.$reports->slug.'/'.$reportId)->assertOk()->assertJsonPath('data.Title-2026', 'Old report');
    expect((new DynamicEntity)->bind($post->slug)->findOrFail($postId)->tags()->first()->id)->toBe($tagId);
    expect(DB::table('blog-post_topic-tag')->count())->toBe(1);
    legacyApply($this, $plan)->expectsOutputToContain('Adopted 0 tables')->assertSuccessful();
});

it('validates PostgreSQL literal default representations without accepting other expressions', function ($default, $valid) {
    $this->article->update(['is_localized' => true]);
    Schema::table('legacy_articles', fn ($table) => $table->string('locale')->default('en')->index());
    $columns = Schema::getColumns('legacy_articles');
    foreach ($columns as &$column) {
        if ($column['name'] === 'locale') {
            $column['default'] = $default;
        }
    }
    unset($column);
    // Simulate pg_get_expr output; this does not claim a PostgreSQL runtime test.
    $original = Schema::getFacadeRoot();
    $schema = \Mockery::mock($original);
    $schema->shouldReceive('getColumns')->andReturnUsing(fn ($table) => $table === 'legacy_articles' ? $columns : $original->getColumns($table));
    Schema::swap($schema);
    $exit = \Illuminate\Support\Facades\Artisan::call('content-schema:adopt', ['--plan' => $this->planPath]);
    $this->assertSame($valid ? 0 : 1, $exit, \Illuminate\Support\Facades\Artisan::output());
    expect(DB::table('content_schema_tables')->count())->toBe(0);
})->with([
    ["'en'::character varying", true],
    ["'en'::varchar(255)", true],
    ["'en'::text", true],
    ["'fr'::character varying", false],
    ["'en'::text || 'extra'", false],
    ['current_user', false],
]);
