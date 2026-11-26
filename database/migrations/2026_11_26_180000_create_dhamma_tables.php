<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('dhamma_wallets', function(Blueprint $t){$t->unsignedBigInteger('user_id')->primary();$t->unsignedBigInteger('balance')->default(0);});
  Schema::create('dhamma_flowers', function(Blueprint $t){$t->string('code')->primary();$t->unsignedInteger('price');});
  Schema::create('dhamma_ledger', function(Blueprint $t){$t->id();$t->unsignedBigInteger('user_id');$t->bigInteger('delta');$t->string('reason');$t->unsignedBigInteger('actor_id')->nullable();$t->timestamps();});
  Schema::create('dhamma_offerings', function(Blueprint $t){$t->id();$t->unsignedBigInteger('session_id')->index();$t->unsignedBigInteger('user_id');$t->string('flower');$t->unsignedInteger('price');$t->uuid('request_id');$t->unique(['user_id','request_id']);$t->timestamps();});
  foreach(['lotus'=>100,'jasmine'=>50,'chrysanthemum'=>150,'rose'=>200,'lily'=>300] as $code=>$price) \Illuminate\Support\Facades\DB::table('dhamma_flowers')->insert(compact('code','price'));
 }
 public function down(): void {foreach(['dhamma_offerings','dhamma_ledger','dhamma_flowers','dhamma_wallets'] as $table) Schema::dropIfExists($table);}
};
