<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->boolean('pack05_financial_active')->default(false);
        });

        Schema::create('manager_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'created_at']);
            $table->index(['restaurant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        throw new \LogicException(
            'Manager onboarding and financial activation are forward-only. Use a reviewed follow-up migration.'
        );
    }
};
