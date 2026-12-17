<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DhammaPaymentController extends Controller
{
    public function wallet(Request $r)
    {
        $uid = $r->user()->id;
        $methods = DB::table('dhamma_payment_methods')->where('enabled', true)->orderBy('code')->get();
        foreach ($methods as $method) {
            $method->display_name = $method->display_name ?: $method->code;
        }
        // Keep accounting records intact, but omit archived payment-linked topups from user-facing history.
        $reason = DB::connection()->getDriverName() === 'sqlite'
            ? "'topup:' || id"
            : "CONCAT('topup:', id)";
        $archivedReasons = DB::table('dhamma_payments')->where('user_id', $uid)
            ->whereNotNull('archived_at')->selectRaw($reason);
        return response()->json(['data' => [
            'balance' => (int) DB::table('dhamma_wallets')->where('user_id', $uid)->value('balance'),
            'methods' => $methods,
            'payments' => DB::table('dhamma_payments')->where('user_id', $uid)->whereNull('archived_at')
                ->latest('id')->limit(100)->get(['id', 'method', 'amount', 'status', 'created_at']),
            'ledger' => DB::table('dhamma_ledger')->where('user_id', $uid)->whereNotIn('reason', $archivedReasons)
                ->latest('id')->limit(100)->get(),
        ]]);
    }

    public function submit(Request $r)
    {
        $r->merge(['method' => is_string($r->input('method')) ? trim($r->input('method')) : $r->input('method'),
            'reference' => is_string($r->input('reference')) ? trim($r->input('reference')) : $r->input('reference')]);
        $v = $r->validate([
            'method' => 'required|string|max:100',
            'amount' => 'required|integer|min:1000|max:1000000',
            'reference' => 'required|string|max:100',
            'receipt' => 'required|image|mimes:jpeg,png,webp|max:5120',
        ]);
        abort_if(strcasecmp($v['method'], 'Manual') === 0, 422, 'Manual is reserved for administrator topups.');
        $path = $r->file('receipt')->store('dhamma-receipts', 'local');
        abort_unless($path, 500, 'Receipt could not be stored.');
        try {
            DB::transaction(function () use ($r, $v, $path) {
                $method = DB::table('dhamma_payment_methods')->where('code', $v['method'])
                    ->where('enabled', true)->lockForUpdate()->first();
                abort_unless($method, 422, 'Payment method is not available.');
                if (DB::table('dhamma_payments')->where('method', $method->code)->where('reference', $v['reference'])->exists()) {
                    throw ValidationException::withMessages(['reference' => 'This transaction reference has already been submitted.']);
                }
                DB::table('dhamma_payments')->insert([
                    'user_id' => $r->user()->id, 'method' => $method->code, 'amount' => $v['amount'],
                    'reference' => $v['reference'], 'receipt' => $path, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 3);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
        return $this->wallet($r);
    }

    public function methods(Request $r)
    {
        foreach (['code', 'display_name', 'account', 'name'] as $field) {
            if (is_string($r->input($field))) {
                $r->merge([$field => trim($r->input($field))]);
            }
        }
        $v = $r->validate([
            'code' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'display_name' => 'sometimes|required|string|max:100',
            'account' => 'required|string|max:100',
            'name' => 'required|string|max:100',
            'enabled' => 'required|boolean',
            'create' => 'sometimes|boolean',
        ]);
        abort_if(strcasecmp($v['code'], 'Manual') === 0 ||
            (isset($v['display_name']) && strcasecmp($v['display_name'], 'Manual') === 0), 422, 'Manual is reserved for administrator topups.');
        try {
            DB::transaction(function () use ($v) {
                $existing = DB::table('dhamma_payment_methods')
                    ->whereRaw('LOWER(code) = LOWER(?)', [$v['code']])->lockForUpdate()->first();
                if (($v['create'] ?? false) && $existing) {
                    throw ValidationException::withMessages(['code' => 'This payment method already exists. Use Edit instead.']);
                }
                $data = ['account' => $v['account'], 'name' => $v['name'], 'enabled' => $v['enabled']];
                if (isset($v['display_name'])) {
                    $data['display_name'] = $v['display_name'];
                }
                if ($existing) {
                    DB::table('dhamma_payment_methods')->where('code', $existing->code)->update($data);
                } else {
                    DB::table('dhamma_payment_methods')->insert(array_merge($data, ['code' => $v['code']]));
                }
            }, 3);
        } catch (QueryException $e) {
            if (DB::table('dhamma_payment_methods')->whereRaw('LOWER(code) = LOWER(?)', [$v['code']])->exists() && ($v['create'] ?? false)) {
                throw ValidationException::withMessages(['code' => 'This payment method already exists.']);
            }
            throw $e;
        }
        return response()->json(['ok' => true]);
    }

    public function index()
    {
        return response()->json(DB::table('dhamma_payments')->whereNull('archived_at')->latest('id')->paginate(50));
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
         abort_unless($p->status === 'pending' && $p->archived_at === null, 409, 'Payment is no longer pending or has been archived.');
         if ($v['status'] === 'approved') {
             DB::table('dhamma_wallets')->insertOrIgnore(['user_id' => $p->user_id, 'balance' => 0]);
             DB::table('dhamma_wallets')->where('user_id', $p->user_id)->increment('balance', $p->amount);
             DB::table('dhamma_ledger')->insert(['user_id' => $p->user_id, 'delta' => $p->amount, 'reason' => 'topup:'.$id, 'actor_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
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
                 'သင့် Wallet ထဲသို့ '.number_format((int) $approved->amount).' ကျပ် ဖြည့်သွင်းပြီးပါပြီ။',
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
