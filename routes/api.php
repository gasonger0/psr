<?php

use App\Http\Controllers\CompaniesController;
use App\Http\Controllers\LinesController;
use App\Http\Controllers\LogsController;
use App\Http\Controllers\ProductionController;
use App\Http\Controllers\ProductsCategoriesController;
use App\Http\Controllers\ProductsDictionaryController;
use App\Http\Controllers\ProductsPlanController;
use App\Http\Controllers\ProductsSlotsController;
use App\Http\Controllers\ResponsibleController;
use App\Http\Controllers\SlotsController;
use App\Http\Controllers\TableController;
use App\Http\Controllers\WorkersController;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\ParseSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::group(['middleware' => ['web', ParseSession::class]], function () {
    /*******
     * LINES
     ******/
    Route::controller(LinesController::class)
        ->prefix('/lines')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            // crud
            Route::get('/get', 'get');
            Route::put('/update', 'update');
            Route::post('/create', 'create');
            Route::delete('/delete', 'delete');
            // actions
            Route::put('/down', 'down');
            Route::get('/registry', 'registry');
            Route::post('/bulk-update', 'bulkUpdate');
        });

    /************
     * PRODUCTION
     ***********/
    Route::controller(ProductionController::class)
        ->prefix('/production')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            Route::get('/hardwares/get', 'getHardwares');
            Route::post('/hardwares/create', 'createHardware');
            Route::put('/hardwares/update', 'updateHardware');
            Route::delete('/hardwares/delete', 'deleteHardware');

            Route::get('/return_types/get', 'getReturnTypes');
            Route::post('/return_types/create', 'createReturnType');
            Route::put('/return_types/update', 'updateReturnType');
            Route::delete('/return_types/delete', 'deleteReturnType');

            Route::get('/zephyr_types/get', 'getZephyrTypes');
            Route::post('/zephyr_types/create', 'createZephyrType');
            Route::put('/zephyr_types/update', 'updateZephyrType');
            Route::delete('/zephyr_types/delete', 'deleteZephyrType');

            Route::get('/settings/get', 'getSettings');
            Route::put('/settings/update', 'updateSettings');
        });

    /*********
     * WORKERS
     ********/
    Route::controller(WorkersController::class)
        ->prefix('/workers')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            // crud
            Route::get('/get', 'get');
            Route::put('/update', 'update');
            Route::post('/create', 'create');
            Route::delete('/delete', 'delete');
        });

    /*******
     * SLOTS
     ******/
    Route::controller(SlotsController::class)
        ->prefix('/workers_slots')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            // crud
            Route::get('/get', 'get');
            Route::put('/update', 'update');
            Route::post('/create', 'create');
            Route::delete('/delete', 'delete');
            // actions
            Route::put('/change', 'change');
            Route::put('/replace', 'replace');
            Route::put('/no_show', 'noShow');
        });
    Route::get('/workers_slots/print', [SlotsController::class, 'print']);

    /***********
     * COMPANIES
     **********/
    Route::controller(CompaniesController::class)
        ->prefix('/companies')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            Route::get('/get', 'get');
            Route::put('/update', 'update');
            Route::post('/create', 'create');
            Route::delete('/delete', 'delete');
        });

    /*********************
     * PRODUCTS_DICTIONARY
     ********************/
    Route::controller(ProductsDictionaryController::class)
        ->prefix('/products')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            Route::post('/get', 'get');
            Route::post('/create', 'create');
            Route::put('/update', 'update');
            Route::delete('/delete', 'delete');
        });
    Route::post('/get_products', [ProductsDictionaryController::class, 'getList']);

    /*********************
     * ProductsCategories
     ********************/

    // TODO CRUD
    Route::controller(ProductsCategoriesController::class)
        ->prefix('/categories')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            Route::get('/get', 'get');
            Route::post('/create', 'create');
            Route::put('/update', 'update');
            Route::delete('/delete', 'delete');
        });

    /****************
     * PRODUCTS_PLANS
     ***************/
    Route::controller(ProductsPlanController::class)
        ->prefix('/plans')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            // crud
            Route::get('/get', 'get');
            Route::put('/update', 'update');
            Route::post('/create', 'create');
            Route::delete('/delete', 'delete');
            // actions
            Route::delete('/clear', 'clear');
            Route::put('/change', 'change');
        });

    /****************
     * PRODUCTS_SLOTS
     ***************/
    Route::controller(ProductsSlotsController::class)
        ->prefix('/products_slots')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            Route::post('/get', 'get');
            Route::post('/create', 'create');
            Route::put('/update', 'update');
            Route::delete('/delete', 'delete');
        });

    /*************
     * RESPONSIBLE
     ************/
    Route::controller(ResponsibleController::class)
        ->prefix('/responsibles')
        ->middleware(ForceJsonResponse::class)
        ->group(function () {
            Route::get('/get', 'get');
            Route::post('/create', 'create');
            Route::put('/update', 'update');
            Route::delete('/delete', 'delete');
        });

    /******
     * XLSX
     *****/
    Route::controller(TableController::class)
        ->prefix('/tables')
        ->group(function () {
            Route::middleware(ForceJsonResponse::class)->post('/load_order', 'loadOrder');
            Route::get('/get_plans', 'getPlans');
        });

    Route::post('/load_xlsx', [TableController::class, 'loadFile']);
    // Route::post('/load_order', [TableController::class, 'loadOrder']);
    Route::post('/load_defaults', [TableController::class, 'loadDefaults']);
    Route::post('/get_xlsx', [TableController::class, 'getFile']);
    Route::post('/load_plan_json', [TableController::class, 'loadPlan']);
    Route::get('/download_plan', [TableController::class, 'dowloadForPrint']);
    Route::post('/load_formulas', [TableController::class, 'loadFormulas']);
    Route::get('/download_json_plan', [TableController::class, 'downloadPlanJson']);
    Route::get('/get_plans', [TableController::class, 'getPlans']);

    /******
     * LOGS
     *****/
    Route::controller(LogsController::class)
        ->prefix('/logs')
        ->group(function () {
            Route::get('/get', 'get')->middleware(ForceJsonResponse::class);
            Route::get('/load', 'print');
        });

    /********
     * SESSION
     *******/
    Route::match(['get', 'post'], '/update_session', function (Request $request) {
        $dateValue = $request->post('date', $request->cookie('date'));
        $timeValue = $request->post('isDay', $request->cookie('isDay'));
        if (is_string($timeValue)) {
            $timeValue = filter_var($timeValue, FILTER_VALIDATE_BOOLEAN);
        }
        $response = response('Set Cookie');
        $response->cookie('date', $dateValue, 60000);
        $response->cookie('isDay', $timeValue, 60000);

        return $response;
    });
});
