<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\NotificationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| JSON API のルート定義。
|
*/

// ============================================================
// 通知のポップオーバー　一覧の表示・未読通知の表示・未読通知の一括既読化
// ============================================================
Route::middleware('auth:sanctum')
    ->prefix('v1/notifications')
    ->name('api.v1.notifications.')
    ->group(function () {
        Route::get('/', [NotificationController::class, 'index'])
            ->name('index');
        Route::post('/{notification}/read', [NotificationController::class, 'markAsRead'])
            ->name('markAsRead');
        Route::post('/read-all', [NotificationController::class, 'readAll'])
            ->name('readAll');
    });
