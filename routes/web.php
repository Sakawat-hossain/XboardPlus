<?php
use Illuminate\Support\Facades\Route;
Route::get('/', fn() => view('plus', ['admin'=>false,'path'=>'']));
Route::get('/'.admin_setting('secure_path', 'admin'), fn() => view('plus', ['admin'=>true,'path'=>admin_setting('secure_path','admin')]));
Route::get('/s/{token}', [\App\Http\Controllers\V1\Client\ClientController::class,'subscribe'])->middleware('client')->name('client.subscribe');
