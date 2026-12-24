<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('order_number', 40)->unique();
            $table->string('user_id', 40)->default('guest')->index();
            $table->string('customer_name', 120);
            $table->string('customer_email', 160)->default('');
            $table->string('phone', 40);
            $table->string('city', 80);
            $table->string('address', 255);
            $table->enum('payment_method', ['cod', 'card', 'jawali_pay', 'paypal', 'bank_transfer'])->default('cod');
            $table->string('payment_details', 255)->default('');
            $table->unsignedInteger('subtotal');
            $table->unsignedInteger('discount_amount')->default(0);
            $table->string('coupon_code', 40)->nullable();
            $table->unsignedInteger('shipping_fee')->default(0);
            $table->unsignedInteger('total');
            $table->enum('status', ['pending', 'processing', 'shipped', 'delivered', 'cancelled'])->default('pending');
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->string('order_id', 40)->index();
            $table->string('product_id', 40);
            $table->string('name', 180);
            $table->unsignedInteger('price');
            $table->unsignedInteger('quantity');
            $table->string('volume', 60)->default('');

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
