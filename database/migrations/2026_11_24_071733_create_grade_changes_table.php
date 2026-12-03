<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Append-only history of every grade entry or correction: who changed what, from what, when.
        Schema::create('grade_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('changed_by')->constrained('users');
            $table->decimal('old_score', 5, 2)->nullable();
            $table->string('old_letter', 2)->nullable();
            $table->decimal('new_score', 5, 2);
            $table->string('new_letter', 2);
            $table->timestamp('changed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('grade_changes');
    }
};
