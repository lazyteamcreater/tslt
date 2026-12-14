<?php
namespace App\Http\Controllers\Api\V1\Admin;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\Firebase\FirebaseNotificationService;
class ManualTopupController extends Controller {
 public function show(Request $r, User $user) {
  abort_unless($r->user()->role === 'admin' && $r->user()->is_active,403);
  return response()->json(['balance'=>(int)DB::table('dhamma_wallets')->where('user_id',$user->id)->value('balance')]);
 }
 public function store(Request $r, User $user) {
  abort_unless($r->user()->role === 'admin' && $r->user()->is_active,403);
  $v=$r->validate(['amount'=>'required|integer|min:1|max:1000000','reference'=>'required|string|size:32|regex:/^[a-f0-9]+$/']);
  $result=DB::transaction(function() use($r,$user,$v){
   DB::table('dhamma_wallets')->insertOrIgnore(['user_id'=>$user->id,'balance'=>0]);
   DB::table('dhamma_wallets')->where('user_id',$user->id)->lockForUpdate()->first();
   $id=DB::table('dhamma_payments')->insertOrIgnore(['user_id'=>$user->id,'method'=>'Manual','amount'=>$v['amount'],'reference'=>$v['reference'],'receipt'=>'','status'=>'approved','reviewer'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);
   $p=DB::table('dhamma_payments')->where('method','Manual')->where('reference',$v['reference'])->first();
   abort_unless($p && (int)$p->user_id===(int)$user->id && (int)$p->amount===(int)$v['amount'],409);
   if($id){
    DB::table('dhamma_wallets')->where('user_id',$user->id)->increment('balance',$v['amount']);
    DB::table('dhamma_ledger')->insert(['user_id'=>$user->id,'delta'=>$v['amount'],'reason'=>'topup:'.$p->id,'actor_id'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);
   }
   return ['new'=>(bool)$id,'payment_id'=>$p->id,'balance'=>(int)DB::table('dhamma_wallets')->where('user_id',$user->id)->value('balance')];
  },3);
  if($result['new']) try { app(FirebaseNotificationService::class)->sendToUser((int)$user->id,'ငွေဖြည့်သွင်းမှု အောင်မြင်ပါပြီ','သင့် Wallet ထဲသို့ '.number_format($v['amount']).' ကျပ် ဖြည့်သွင်းပြီးပါပြီ။',['type'=>'payment_approved','payment_id'=>(string)$result['payment_id'],'amount'=>(string)$v['amount']]); } catch(\Throwable $e){report($e);}
  return response()->json($result);
 }
}
