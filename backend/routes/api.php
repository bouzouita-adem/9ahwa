<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\RestoFlowController as RF;
use App\Http\Controllers\RestoFlowOperationsController as Ops;
use App\Http\Controllers\RestoFlowCashController as Cash;
use App\Http\Controllers\RestoFlowClosingController as Closing;
Route::get('/health',fn()=>['status'=>'ok','service'=>'restoflow-v3']);
Route::post('/login/{space}',[RF::class,'login'])->whereIn('space',['business','admin'])->middleware('throttle:8,1');
Route::get('/menu/{token}',[RF::class,'menu'])->middleware('throttle:120,1');
Route::post('/menu/{token}/orders',[RF::class,'placeOrder'])->middleware('throttle:12,1');
Route::post('/tracking',[RF::class,'tracking'])->middleware('throttle:60,1');
Route::post('/menu/{token}/service',[Ops::class,'requestService'])->middleware('throttle:8,1');
Route::middleware(['auth:sanctum','throttle:120,1'])->group(function(){
    Route::post('/logout',[RF::class,'logout']);
    Route::get('/user',[RF::class,'user']);
    Route::prefix('admin')->group(function(){Route::get('/restaurants',[RF::class,'restaurants']);Route::post('/restaurants',[RF::class,'createRestaurant']);Route::patch('/restaurants/{id}',[RF::class,'updateRestaurant'])->whereNumber('id');});
    Route::prefix('business')->group(function(){
        Route::get('/closing/preview',[Closing::class,'preview']);
        Route::get('/closing/history',[Closing::class,'history']);
        Route::get('/closing/history/{id}',[Closing::class,'show'])->whereNumber('id');
        Route::patch('/closing/settings',[Closing::class,'updateCutoff']);
        Route::post('/closing',[Closing::class,'close'])->middleware('throttle:12,1');
        Route::get('/cash/overview',[Cash::class,'overview']);
        Route::post('/cash/drawers',[Cash::class,'createDrawer']);
        Route::post('/cash/movements',[Cash::class,'createMovement']);
        Route::get('/operations',[Ops::class,'operations']);
        Route::get('/employees',[Ops::class,'employees']);
        Route::post('/employees',[Ops::class,'createEmployee']);
        Route::patch('/employees/{id}',[Ops::class,'updateEmployee'])->whereNumber('id');
        Route::patch('/operations/orders/{id}',[Ops::class,'transition'])->whereNumber('id');
        Route::post('/operations/items/{id}/ready',[Ops::class,'markItemReady'])->whereNumber('id');
        Route::post('/operations/requests/{id}/resolve',[Ops::class,'updateServiceRequest'])->whereNumber('id');
        Route::post('/operations/tables/{id}/payments',[Ops::class,'pay'])->whereNumber('id');
        Route::get('/dashboard',[RF::class,'dashboard']);Route::patch('/settings',[RF::class,'settings']);
        Route::post('/categories',[RF::class,'createCategory']);Route::post('/products',[RF::class,'createProduct']);Route::patch('/products/{id}',[RF::class,'updateProduct'])->whereNumber('id');
        Route::post('/tables',[RF::class,'createTable']);Route::post('/tables/{id}/open',[RF::class,'openTable'])->whereNumber('id');Route::post('/tables/{id}/close',[RF::class,'closeTable'])->whereNumber('id');
        Route::patch('/orders/{id}',[RF::class,'updateOrder'])->whereNumber('id');
    });
});
