<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('restaurant_order_feedback', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained('restaurant_orders')->restrictOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->timestamp('submitted_at');
            $table->timestamps();
            $table->unique(['restaurant_id', 'order_id'], 'restaurant_order_feedback_unique');
            $table->index(['restaurant_id', 'submitted_at'], 'restaurant_feedback_date_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Dine-in customer feedback is forward-only; preserve anonymous ratings and reports.'
        );
    }
};
