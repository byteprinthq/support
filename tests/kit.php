<?php

// What panel.php and desk.php share: the panel, a way to send requests to it, and $is to compare.
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Models\User;

// As the panel's own user. Files root makes here would be closed to the panel afterwards.
if (posix_geteuid() === 0) {
    $of = stat('/app/storage/app');
    posix_setgid($of['gid']);
    posix_setuid($of['uid']);
}
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$through = fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
};
// No browser, so no key against forged forms; and the limits of requests a minute would only be in the way.
foreach ([Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, Illuminate\Routing\Middleware\ThrottleRequests::class, Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class] as $one) {
    $app->bind($one, $through);
}

$begun = time();
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$last = null;
$send = function (?User $user, string $method, string $path, array $body = [], array $files = []) use ($app, $kernel, &$last): int {
    $app->forgetScopedInstances();
    $form = $method === 'GET' || $files !== [];
    $request = Request::create($path, $method, $form ? $body : [], files: $files, server: ['HTTP_ACCEPT' => 'application/json'] + ($form ? [] : ['CONTENT_TYPE' => 'application/json']), content: $form ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $last = $kernel->handle($request);
    if ($last->getStatusCode() === 500) {
        echo "500 $method $path: ", substr((string) $last->getContent(), 0, 700), "\n";
    }

    return $last->getStatusCode();
};
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode((string) $last->getContent(), true), $key);
};
/** Status and reason in one word. */
$no = function (?User $user, string $method, string $path, array $body = [], array $files = []) use ($send, $json): string {
    $status = $send($user, $method, $path, $body, $files);

    return trim($status.' '.(is_string($json('reason')) ? $json('reason') : ''));
};
