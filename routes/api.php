<?php

use App\Http\Controllers\Api\AiBeautyController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\NotificationAdminController;
use App\Http\Controllers\Api\OfferController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
use Illuminate\Support\Facades\Route;

// Public routes (Guest & Storefront)
Route::get('/auth/setup-status', [AuthController::class, 'setupStatus']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/register', [AuthController::class, 'register']);
Route::post('/auth/bootstrap-admin', [AuthController::class, 'bootstrapAdmin']);
Route::post('/auth/admin-passcode', [AuthController::class, 'adminPasscode']);

Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{id}', [ProductController::class, 'show']);
Route::get('/products/{id}/reviews', [ProductController::class, 'reviews']);

Route::get('/offers', [OfferController::class, 'publicOffers']);
Route::post('/coupons/validate', [OfferController::class, 'validateCoupon']);

// Smart Beauty AI Suite (Server-side Gemini Interactions API)
Route::post('/ai/skin-analyzer', [AiBeautyController::class, 'skinAnalyzer']);
Route::post('/ai/beauty-advisor', [AiBeautyController::class, 'beautyAdvisor']);
Route::post('/ai/recommendations', [AiBeautyController::class, 'recommendations']);
Route::post('/ai/beauty-assistant', [AiBeautyController::class, 'beautyAssistant']);

// Direct Guest Checkout + Authenticated Checkout (Sanctum optional inside controller)
Route::post('/orders', [OrderController::class, 'store']);

// Authenticated User Routes
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);
    Route::put('/profile/password', [AuthController::class, 'updatePassword']);
    Route::put('/profile/wishlist', [AuthController::class, 'toggleWishlist']);

    Route::post('/products/{id}/reviews', [ProductController::class, 'storeReview']);
    Route::get('/orders/mine', [OrderController::class, 'myOrders']);

    Route::get('/notifications', [NotificationAdminController::class, 'myNotifications']);
    Route::patch('/notifications/{id}/read', [NotificationAdminController::class, 'markRead']);
    Route::post('/notifications/read-all', [NotificationAdminController::class, 'markAllRead']);

    // Manager & Admin Routes
    Route::middleware('role:manager,admin')->group(function () {
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::put('/categories/{id}', [CategoryController::class, 'update']);
        Route::delete('/categories/{id}', [CategoryController::class, 'destroy']);

        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{id}', [ProductController::class, 'update']);
        Route::delete('/products/{id}', [ProductController::class, 'destroy']);

        Route::get('/orders', [OrderController::class, 'index']);
        Route::patch('/orders/{id}/status', [OrderController::class, 'updateStatus']);

        Route::get('/manage/offers', [OfferController::class, 'manageOffers']);
        Route::post('/coupons', [OfferController::class, 'storeCoupon']);
        Route::patch('/coupons/{id}', [OfferController::class, 'toggleCoupon']);
        Route::delete('/coupons/{id}', [OfferController::class, 'destroyCoupon']);
        Route::post('/offers', [OfferController::class, 'storePromotion']);
        Route::delete('/offers/{id}', [OfferController::class, 'destroyPromotion']);
    });

    // Admin-Only Routes
    Route::middleware('role:admin')->group(function () {
        Route::post('/notifications/broadcast', [NotificationAdminController::class, 'broadcast']);
        Route::get('/admin/users', [NotificationAdminController::class, 'users']);
        Route::post('/admin/users', [NotificationAdminController::class, 'createUser']);
        Route::patch('/admin/users/{id}', [NotificationAdminController::class, 'updateUser']);
        Route::get('/admin/activity', [NotificationAdminController::class, 'activity']);
    });
});
