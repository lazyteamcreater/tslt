<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\VoiceSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DhammaController extends Controller
{
    private function session(Request $r, int $id): VoiceSession
    {
        abort_unless($r->user()->canJoinVoice(), 403);
        return VoiceSession::whereKey($id)->where('status', 'active')->firstOrFail();
    }
    public function state(Request $r, int $id)
    {
        $this->session($r, $id);
        $now = now()->getTimestampMs();
        $schedule = DB::table('dhamma_offerings')->leftJoin('users', 'users.id', '=', 'dhamma_offerings.user_id')->where('session_id', $id)->where('animation_start_ms', '>', $now - 9000)->orderBy('animation_start_ms')->get(['dhamma_offerings.*', 'users.name']);
        return response()->json(['data' => ['server_ms' => $now, 'schedule' => $schedule, 'balance' => (int)DB::table('dhamma_wallets')->where('user_id', $r->user()->id)->value('balance'), 'flowers' => DB::table('dhamma_flowers')->get(), 'offerings' => DB::table('dhamma_offerings')->leftJoin('users', 'users.id', '=', 'dhamma_offerings.user_id')->where('session_id', $id)->latest('dhamma_offerings.id')->limit(20)->get(['dhamma_offerings.*', 'users.name'])->reverse()->values(), 'total' => DB::table('dhamma_offerings')->where('session_id', $id)->sum('quantity')]]);
    }
    public function offer(Request $r, int $id)
    {
        $session = $this->session($r, $id);
        $uid = $r->user()->id;
        $v = $r->validate(['flower' => 'required|string|exists:dhamma_flowers,code', 'request_id' => 'required|uuid', 'quantity' => 'sometimes|integer|min:1|max:100']);
        DB::transaction(function () use ($uid, $id, $v) {
            DB::table('dhamma_wallets')->insertOrIgnore(['user_id' => $uid, 'balance' => 0]);
            $wallet = DB::table('dhamma_wallets')->where('user_id', $uid)->lockForUpdate()->first();
            $old = DB::table('dhamma_offerings')->where('user_id', $uid)->where('request_id', $v['request_id'])->first();
            if ($old) {
                abort_unless($old->session_id == $id && $old->flower === $v['flower'] && $old->quantity == ($v['quantity'] ?? 1), 409);
                return;
            }
            abort_unless(VoiceSession::whereKey($id)->where('status', 'active')->lockForUpdate()->first(), 409);
            $price = (int)DB::table('dhamma_flowers')->where('code', $v['flower'])->value('price');
            $price *= ($v['quantity'] ?? 1);
            abort_if($price <= 0 || $wallet->balance < $price, 422, 'Insufficient balance');
            DB::table('dhamma_wallets')->where('user_id', $uid)->decrement('balance', $price);
            $now = now()->getTimestampMs();
            $ends = array_fill(0, 4, $now + 1500);
            $ownEnd = $now + 1500;
            foreach (DB::table('dhamma_offerings')->where('session_id', $id)->where('animation_start_ms', '>', $now - 9000)->get() as $entry) {
                $end = (int)$entry->animation_start_ms + 9000;
                $slot = (int)$entry->animation_slot;
                $ends[$slot] = max($ends[$slot], $end);
                if ($entry->user_id == $uid) $ownEnd = max($ownEnd, $end);
            }
            $slot = array_search(min($ends), $ends);
            $start = max($ends[$slot], $ownEnd);
            DB::table('dhamma_offerings')->insert(['animation_slot' => $slot, 'animation_start_ms' => $start, 'session_id' => $id, 'user_id' => $uid, 'flower' => $v['flower'], 'price' => $price, 'quantity' => $v['quantity'] ?? 1, 'request_id' => $v['request_id'], 'created_at' => now(), 'updated_at' => now()]);
            DB::table('dhamma_ledger')->insert(['user_id' => $uid, 'delta' => -$price, 'reason' => 'offering', 'created_at' => now(), 'updated_at' => now()]);
        }, 3);
        return $this->state($r, $id);
    }
    public function credit(Request $r)
    {
        $v = $r->validate(['user_id' => 'required|integer|exists:users,id', 'coins' => 'required|integer|min:1|max:1000000']);
        DB::transaction(function () use ($r, $v) {
            DB::table('dhamma_wallets')->insertOrIgnore(['user_id' => $v['user_id'], 'balance' => 0]);
            DB::table('dhamma_wallets')->where('user_id', $v['user_id'])->increment('balance', $v['coins']);
            DB::table('dhamma_ledger')->insert(['user_id' => $v['user_id'], 'delta' => $v['coins'], 'reason' => 'admin_credit', 'actor_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        return response()->json(['ok' => true]);
    }
    public function price(Request $r, string $code)
    {
        $v = $r->validate(['price' => 'required|integer|min:1|max:1000000']);
        abort_unless(DB::table('dhamma_flowers')->where('code', $code)->exists(), 404);
        DB::table('dhamma_flowers')->where('code', $code)->update($v);
        return response()->json(['ok' => true]);
    }
}
