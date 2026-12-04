<?php

use Illuminate\Support\Facades\Route;

Route::get('erp/v1/estimates', \App\Http\Controllers\ErpEstimateController::class)
    ->middleware('throttle:60,1,erp-estimates');
