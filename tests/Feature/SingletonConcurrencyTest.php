<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

it('serializes competing SQLite singleton writers in separate processes', function () {
    $dir = sys_get_temp_dir().'/cms-singleton-'.bin2hex(random_bytes(8));
    mkdir($dir);
    $db = $dir.'/test.sqlite';
    touch($db);
    $environment = array_merge(getenv(), [
        'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $dir.'/absent-config.php',
        'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '',
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
        'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'stderr', 'NIGHTWATCH_ENABLED' => 'false',
    ]);
    $processes = [];
    try {
        // Copy only the disposable test schema/data into the file, never the local database.
        $destination = new PDO('sqlite:'.$db);
        $source = DB::connection()->getPdo();
        foreach ($source->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $sql) {
            $destination->exec($sql);
        }
        $destination = null;
        config(['database.connections.contention' => array_merge(config('database.connections.sqlite'), ['database' => $db, 'url' => null])]);
        DB::connection('contention')->table('content_types')->insert([
            'id' => '01AAAAAAAAAAAAAAAAAAAAAAAA', 'name' => 'Homepage', 'slug' => 'homepage',
            'is_single' => true, 'is_public' => true, 'has_ownership' => false, 'is_component' => false,
        ]);
        DB::connection('contention')->statement('CREATE TABLE homepages (id VARCHAR PRIMARY KEY, published_at DATETIME, created_at DATETIME, updated_at DATETIME, deleted_at DATETIME)');
        DB::connection('contention')->table('content_schema_tables')->insert(['table_name' => 'homepages', 'content_type_id' => '01AAAAAAAAAAAAAAAAAAAAAAAA', 'kind' => 'content']);
        for ($i = 0; $i < 2; $i++) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, base_path('tests/Support/singleton-worker.php'), $dir.'/'.$i], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
            expect(is_resource($process))->toBeTrue();
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }
        $deadline = microtime(true) + 10;
        while (! file_exists($dir.'/0.ready') || ! file_exists($dir.'/1.ready')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Worker bootstrap timed out');
            }
            usleep(1000);
        }
        touch($dir.'/0.go');
        touch($dir.'/1.go');
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $results[] = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            expect(proc_close($process), $error)->toBe(0);
        }
        $processes = [];
        sort($results);
        expect($results)->toBe(['created', 'rejected:400']);
        expect(DB::connection('contention')->table('homepages')->count())->toBe(1);
    } finally {
        foreach ($processes as [$process]) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        DB::purge('contention');
        File::deleteDirectory($dir);
    }
});
