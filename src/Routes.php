<?php

use Illuminate\Support\Facades\Route;
use ClarionApp\ListsBackend\Controllers\ListController;

Route::group(['middleware'=>['auth:api'], 'prefix'=>$this->routePrefix], function () {
    Route::resource('lists', ListController::class);
    Route::post('lists/{id}/clone', [ListController::class, 'clone']);
    Route::post('lists/{list_id}/items', [ListController::class, 'storeItem'])->name('lists.items.store');
    Route::patch('lists/{list_id}/items/{item_id}', [ListController::class, 'updateItem'])->name('lists.items.update');
    Route::delete('lists/{list_id}/items/{item_id}', [ListController::class, 'destroyItem']);
    Route::post('lists/{list_id}/items/{item_id}/move', [ListController::class, 'moveItem'])->name('lists.items.move');
    Route::post('lists/{list_id}/items/{item_id}/check', [ListController::class, 'checkItem'])->name('lists.items.check');
    Route::post('lists/{list_id}/items/{item_id}/uncheck', [ListController::class, 'uncheckItem'])->name('lists.items.uncheck');
    Route::post('lists/{list_id}/uncheck-all', [ListController::class, 'uncheckAll'])->name('lists.uncheckAll');
});
