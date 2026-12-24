<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('sku', 40)->unique();
            $table->string('name', 180);
            $table->string('subtitle', 180)->default('');
            $table->string('category_id', 40)->nullable()->index();
            $table->string('category', 80)->index();
            $table->unsignedInteger('price');
            $table->string('volume', 60)->default('30 مل');
            $table->unsignedInteger('stock')->default(0);
            $table->boolean('featured')->default(false);
            $table->string('badge', 40)->default('جديد');
            $table->text('description');
            $table->json('ingredients')->nullable();
            $table->text('how_to_use')->nullable();
            $table->string('image_url', 255)->default('');
            $table->timestamps();

            $table->foreign('category_id')->references('id')->on('categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
