<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
|
| Every route declares exactly one access rule (Phase 2 deliverable 10, task
| T7): ots.public, ots.central or ots.can:<permission>. A route that declares
| none is refused before its handler is entered, and
| tests/Architecture/RouteTableDeclarationTest.php fails the check command if one
| is registered.
|
| The alias is written as a string, not through the middleware class constant:
| this file is scanned by tests/Architecture/RoutesConfigCoreInternalTest.php,
| which refuses a reference to a core internal class from routes/ and config/,
| and the middleware classes are internal. Nothing is lost by it — a renamed
| alias does not fail quietly, it fails closed, because an alias that no longer
| matches a declaration leaves the route declaring nothing, which the listener
| refuses and the check command names.
|
| The welcome page is declared ots.public, not left undeclared: "open to
| everyone" is something somebody wrote and a reviewer can see, and a forgotten
| declaration is not.
|
*/

Route::get('/', function () {
    return view('welcome');
})->middleware('ots.public');
