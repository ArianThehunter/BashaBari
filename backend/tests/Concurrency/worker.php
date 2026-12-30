<?php

/*
 * One client in a concurrency test: boots the application in its own process,
 * waits at the starting gate, sends a single request, and prints the result.
 *
 * Usage: php worker.php '{"gate":1,"uri":"...","body":{},"user_id":1,"organization_id":1}'
 */

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

$server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];

if (isset($job['user_id'])) {
    Auth::guard('web')->setUser(User::findOrFail($job['user_id']));
    $server['HTTP_X_ORGANIZATION_ID'] = (string) $job['organization_id'];
}

$request = Request::create($job['uri'], 'POST', server: $server, content: json_encode($job['body']));

// The test holds this lock exclusively until every worker is queued on it.
DB::selectOne('select pg_advisory_lock_shared(?)', [$job['gate']]);
DB::selectOne('select pg_advisory_unlock_shared(?)', [$job['gate']]);

$response = $app->make(HttpKernel::class)->handle($request);

echo json_encode(['status' => $response->getStatusCode(), 'body' => substr($response->getContent(), 0, 500)]);
