<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Référence unique de chaque demande envoyée par le site (relances et
 * rattrapage depuis Flamingo sans doublon).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_form_submissions', function (Blueprint $table) {
            $table->string('reference', 64)->nullable()->unique()->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('contact_form_submissions', function (Blueprint $table) {
            $table->dropUnique(['reference']);
            $table->dropColumn('reference');
        });
    }
};
