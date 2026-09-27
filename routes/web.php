<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    $locale = $request->query('lang') === 'en' ? 'en' : 'ar';

    return view('welcome', [
        'locale' => $locale,
        'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
    ]);
})->name('home');
