<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('code', 40)->unique();
            $table->string('title', 180);
            $table->enum('discount_type', ['percent', 'fixed'])->default('percent');
            $table->unsignedInteger('discount_value');
            $table->unsignedInteger('min_order')->default(0);
            $table->string('category', 80)->default('الكل');
            $table->string('expires_at', 20)->default('2026-12-31');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamps();
        });

        Schema::create('promotions', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('kicker', 120);
            $table->string('headline', 180);
            $table->text('description');
            $table->string('discount_label', 60);
            $table->string('coupon_code', 40)->default('');
            $table->string('target_category', 80)->default('الكل');
            $table->string('product_id', 40)->nullable();
            $table->string('image_url', 255);
            $table->string('valid_until', 20)->default('2026-12-31');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('title', 180);
            $table->text('message');
            $table->enum('category', ['order', 'promo', 'system', 'stock'])->default('promo');
            $table->enum('target_type', ['all', 'role', 'user'])->default('all');
            $table->string('target_value', 60)->default('*');
            $table->string('link', 120)->default('/notifications');
            $table->json('read_by')->nullable();
            $table->timestamps();
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('actor_name', 120);
            $table->string('actor_role', 30);
            $table->string('action', 255);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('promotions');
        Schema::dropIfExists('coupons');
    }
};
