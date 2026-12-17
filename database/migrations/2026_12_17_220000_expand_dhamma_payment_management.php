<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('dhamma_payment_methods', function (Blueprint $table) {
            $table->string('display_name', 100)->nullable();
        });
        Schema::table('dhamma_payments', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->index();
            $table->unsignedBigInteger('archived_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dhamma_payments', function (Blueprint $table) {
            $table->dropIndex(['archived_at']);
            $table->dropColumn(['archived_at', 'archived_by']);
        });
        Schema::table('dhamma_payment_methods', function (Blueprint $table) {
            $table->dropColumn('display_name');
        });
    }
};
