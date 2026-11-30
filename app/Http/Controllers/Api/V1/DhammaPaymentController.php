<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DhammaPaymentController extends Controller
{
    public function wallet(Request $r)
    {
        $uid = $r->user()->id;
        return response()->json(['data' => ['balance' => (int)DB::table('dhamma_wallets')->where('user_id', $uid)->value('balance'), 'methods' => DB::table('dhamma_payment_methods')->where('enabled', true)->get(), 'payments' => DB::table('dhamma_payments')->where('user_id', $uid)->latest('id')->limit(100)->get(['id', 'method', 'amount', 'status', 'created_at']), 'ledger' => DB::table('dhamma_ledger')->where('user_id', $uid)->latest('id')->limit(100)->get()]]);
    }
    public function submit(Request $r)
    {
        $v = $r->validate(['method' => 'required|in:KBZPay,WavePay', 'amount' => 'required|integer|min:1000|max:1000000', 'reference' => 'required|string|max:100', 'receipt' => 'required|image|mimes:jpeg,png,webp|max:5120']);
        abort_unless(DB::table('dhamma_payment_methods')->where('code', $v['method'])->where('enabled', true)->exists(), 422);
        $path = $r->file('receipt')->store('dhamma-receipts', 'local');
        try {
            DB::table('dhamma_payments')->insert(['user_id' => $r->user()->id, 'method' => $v['method'], 'amount' => $v['amount'], 'reference' => trim($v['reference']), 'receipt' => $path, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
        return $this->wallet($r);
    }
    public function methods(Request $r)
    {
        $v = $r->validate(['code' => 'required|in:KBZPay,WavePay', 'account' => 'required|string|max:100', 'name' => 'required|string|max:100', 'enabled' => 'required|boolean']);
        DB::table('dhamma_payment_methods')->updateOrInsert(['code' => $v['code']], $v);
        return response()->json(['ok' => true]);
    }
    public function index()
    {
        return response()->json(DB::table('dhamma_payments')->latest('id')->paginate(50));
    }
    public function receipt(int $id)
    {
        $p = DB::table('dhamma_payments')->find($id);
        abort_unless($p, 404);
        return response()->download(Storage::disk('local')->path($p->receipt));
    }
    public function review(Request $r, int $id)
    {
        $v = $r->validate(['status' => 'required|in:approved,rejected']);
        $approved = DB::transaction(function () use ($r, $id, $v) {
            $p = DB::table('dhamma_payments')->where('id', $id)->lockForUpdate()->first();
            abort_unless($p, 404);
            abort_unless($p->status === 'pending', 409);
            if ($v['status'] === 'approved') {
                DB::table('dhamma_wallets')->insertOrIgnore(['user_id' => $p->user_id, 'balance' => 0]);
                DB::table('dhamma_wallets')->where('user_id', $p->user_id)->increment('balance', $p->amount);
                DB::table('dhamma_ledger')->insert(['user_id' => $p->user_id, 'delta' => $p->amount, 'reason' => 'topup:' . $id, 'actor_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('dhamma_payments')->where('id', $id)->update(['status' => $v['status'], 'reviewer' => $r->user()->id, 'updated_at' => now()]);
            return $v['status'] === 'approved' ? $p : null;
        }, 3);

        // The wallet transaction has committed. Push failures must not undo approval.
        if ($approved !== null) {
            try {
                $result = app(\App\Services\Firebase\FirebaseNotificationService::class)->sendToUser(
                    (int) $approved->user_id,
                    'ငွေဖြည့်သွင်းမှု အောင်မြင်ပါပြီ',
                    'သင့် Wallet ထဲသို့ ' . number_format((int) $approved->amount) . ' ကျပ် ဖြည့်သွင်းပြီးပါပြီ။',
                    ['type' => 'payment_approved', 'payment_id' => (string) $id, 'amount' => (string) $approved->amount]
                );
                if ($result['success'] === 0 || $result['failed'] > 0) {
                    \Illuminate\Support\Facades\Log::warning('Payment approval push incomplete', ['payment_id' => $id, 'result' => $result]);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
        return response()->json(['ok' => true]);
    }
}
