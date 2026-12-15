<?php

use App\Http\Controllers\DashboardController;
use Eyegil\Base\Commons\Rest\RESTor;
use Illuminate\Support\Facades\Route;


RESTor::createRest(DashboardController::class)
	->build();

Route::get('/_runtime-check', function () {
    abort_unless(app()->environment('local'), 404);

    return response()->json([
        'php_version' => PHP_VERSION,
        'php_ini' => php_ini_loaded_file(),
        'sapi' => PHP_SAPI,
        'laravel' => app()->version(),
    ]);
});