<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per (location, provider, UTC day): the forecast "vintage".
     * Keeping every vintage, instead of overwriting the previous forecast,
     * is what lets us compare providers and see how a forecast changes as
     * the target day gets closer.
     */
    public function up(): void
    {
        Schema::create('forecast_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->date('issued_on');
            $table->string('status', 16);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('fetched_at')->nullable();
            $table->text('error')->nullable();
            // The untouched provider payload, so data can be re-parsed later.
            $table->json('raw_response')->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'provider', 'issued_on']);
            $table->index(['status', 'issued_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_runs');
    }
};
