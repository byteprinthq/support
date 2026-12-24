<?php

// With Plans and without: docker cp . <panel>:/tmp/wire-support && docker exec <panel> php /tmp/wire-support/tests/plans.php
// On the first server of the panel, as its owner. Changes nothing. The extension has to be installed (its tables).
declare(strict_types=1);

use Plans\Plans;
use Pterodactyl\Models\Server;
use Support\Person;

require __DIR__.'/stand.php';

$server = Server::query()->orderBy('id')->firstOrFail();
$user = $server->user;
$page = fn () => ask($user, 'GET', "/api/client/servers/$server->uuid/extensions/support");
$account = fn () => ask($user, 'GET', '/api/client/extensions/support');
$offered = fn () => Person::servers($user)->contains('id', $server->id);

// Where Plans is on the panel its door stays in front of the route, so the route is only asked while open.
Plans::$open = false;
installed(false);
is('without Plans: can be asked about', true, $offered());
Plans::$open = true;
[$status, $said] = $page();
is('without Plans: the page is there', [200, true], [$status, $said['on'] ?? null]);

installed(true);
Plans::$open = true;
is('open: as before', true, $offered());
Plans::$open = false;
is('closed: cannot be asked about', false, $offered());
[$status, $said] = $page();
is('closed: no page', true, $status === 403 || ($said['on'] ?? null) === false);
is('closed: help in the account stays', 200, $account()[0]);
done();
