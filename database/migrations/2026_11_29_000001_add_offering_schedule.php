<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::table('dhamma_offerings',function(Blueprint $t){$t->unsignedTinyInteger('animation_slot')->nullable();$t->unsignedBigInteger('animation_start_ms')->nullable();$t->index(['session_id','animation_start_ms'],'dhamma_schedule_idx');}); }
 public function down(): void { Schema::table('dhamma_offerings',function(Blueprint $t){$t->dropIndex('dhamma_schedule_idx');$t->dropColumn(['animation_slot','animation_start_ms']);}); }
};
