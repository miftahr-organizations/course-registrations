<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\GradeController;
use App\Http\Controllers\SectionController;
use App\Http\Controllers\TeachingController;
use Illuminate\Support\Facades\Route;

// IDs are digits only. Without this, MySQL turns "5 OR 1=1" or "5abc" into 5 and finds row 5 (TC02-15, TC02-56).
Route::pattern('section', '[0-9]+');
Route::pattern('enrollment', '[0-9]+');

// "/" is the login page. Naming it "login" makes the auth middleware send guests here.
Route::middleware('guest')->group(function () {
    Route::get('/', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

// Rate limits are defined in AppServiceProvider (TC03-09, TC03-10, TC03-15).
Route::middleware(['auth', 'throttle:per-user'])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // Student: browse open sections, then enroll in or drop them.
    Route::get('/sections', [SectionController::class, 'index'])->name('sections.index');
    Route::get('/enrollments', [EnrollmentController::class, 'index'])->name('enrollments.index');
    Route::post('/sections/{section}/enrollments', [EnrollmentController::class, 'store'])->middleware('throttle:enrollment-writes')->name('enrollments.store');
    Route::get('/enrollments/{enrollment}', [EnrollmentController::class, 'show'])->name('enrollments.show');
    Route::delete('/enrollments/{enrollment}', [EnrollmentController::class, 'destroy'])->middleware('throttle:enrollment-writes')->name('enrollments.destroy');

    Route::get('/grades', [GradeController::class, 'index'])->name('grades.index');
    Route::put('/enrollments/{enrollment}/grade', [GradeController::class, 'update'])->name('grades.update');

    // Lecturer: the sections they teach and each section's students.
    Route::get('/teaching', [TeachingController::class, 'index'])->name('teaching.index');
    Route::get('/teaching/sections/{section}', [TeachingController::class, 'show'])->name('teaching.show');
});
