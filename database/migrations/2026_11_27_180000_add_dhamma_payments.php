<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
 Schema::table('dhamma_offerings',fn(Blueprint $t)=>$t->unsignedInteger('quantity')->default(1));
 Schema::create('dhamma_payment_methods',function(Blueprint $t){$t->string('code')->primary();$t->string('account');$t->string('name');$t->boolean('enabled')->default(true);});
 Schema::create('dhamma_payments',function(Blueprint $t){$t->id();$t->unsignedBigInteger('user_id')->index();$t->string('method');$t->unsignedInteger('amount');$t->string('reference');$t->unique(['method','reference']);$t->string('receipt');$t->string('status')->default('pending');$t->unsignedBigInteger('reviewer')->nullable();$t->timestamps();});
 }
 public function down():void {Schema::dropIfExists('dhamma_payments');Schema::dropIfExists('dhamma_payment_methods');Schema::table('dhamma_offerings',fn(Blueprint $t)=>$t->dropColumn('quantity'));}
};
