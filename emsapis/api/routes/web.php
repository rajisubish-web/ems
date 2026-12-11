<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\EmployeeDepartmentAuthController;

Route::get('/', function () {
    return view('welcome');
});

Route::post('/login', [EmployeeDepartmentAuthController::class, 'login'])->name('login.web');
Route::post('/logout', [EmployeeDepartmentAuthController::class, 'logout'])->name('logout.web');