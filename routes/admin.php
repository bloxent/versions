<?php

use Illuminate\Support\Facades\Route;
use Versions\AdminController;

// /api/admin/extensions/versions: administrators only, the panel sees to it.
Route::get('/own', [AdminController::class, 'all']);
Route::post('/own', [AdminController::class, 'save']);
Route::put('/own/{own}', [AdminController::class, 'save'])->whereNumber('own');
Route::delete('/own/{own}', [AdminController::class, 'delete'])->whereNumber('own');
