<?php

// Used only by SingletonConcurrencyTest with a disposable SQLite database.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout = 5000');
file_put_contents($argv[1].'.ready', 'ready');
$deadline = microtime(true) + 10;
while (! file_exists($argv[1].'.go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Barrier timeout');
    }
    usleep(1000);
}
try {
    $type = App\Models\ContentType::where('slug', 'homepage')->firstOrFail();
    App\Services\ContentWriter::create($type, (new App\Models\DynamicEntity)->bind('homepage'), [], []);
    echo 'created';
} catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
    echo 'rejected:'.$exception->getStatusCode();
}
