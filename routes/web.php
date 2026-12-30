<?php

use Illuminate\Support\Facades\Route;

// The Sabihub page itself. All data comes from /api/*.
Route::get('/', fn () => response()->file(resource_path('sabihub/index.html'), [
    'Content-Type' => 'text/html; charset=utf-8',
    'Cache-Control' => 'no-cache',
]));

// Staff photos: signed-in, active staff only (directory, Users & access, account menu).
Route::get('/staff-photos/{user}', function (App\Models\User $user) {
    $disk = Illuminate\Support\Facades\Storage::disk(config('sabihub.files_disk'));
    abort_unless($user->photo_path && $disk->exists($user->photo_path), 404);
    return $disk->response($user->photo_path, null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
})->middleware(['auth', 'active']);

// Receipts and payment documents: only for people who can open the request (Workflow::claimCanSee).
Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/claim-files/receipts/{line}', [App\Http\Controllers\Api\ExpenseController::class, 'receipt'])->whereNumber('line');
    Route::get('/claim-files/documents/{document}', [App\Http\Controllers\Api\ExpenseController::class, 'document'])->whereNumber('document');
});
