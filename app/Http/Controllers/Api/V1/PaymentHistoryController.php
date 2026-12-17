<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentHistoryController extends Controller
{
    public function preview()
    {
        $stats = DB::table('dhamma_payments')->whereNull('archived_at')
            ->selectRaw("COALESCE(MAX(id), 0) AS through_id, COUNT(*) AS total, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END) AS approved_amount")
            ->first();
        return response()->json([
            'through_id' => (int) $stats->through_id,
            'total' => (int) $stats->total,
            'pending' => (int) $stats->pending,
            'approved_amount' => (int) $stats->approved_amount,
        ]);
    }

    public function archiveAll(Request $r)
    {
        $v = $r->validate([
            'through_id' => 'required|integer|min:1',
            'confirmation' => 'required|in:ARCHIVE',
        ]);
        // The preview's upper bound protects payments inserted after confirmation.
        $count = DB::table('dhamma_payments')->whereNull('archived_at')
            ->where('id', '<=', $v['through_id'])
            ->update(['archived_at' => now(), 'archived_by' => $r->user()->id]);
        Log::notice('Payment history archived', [
            'actor_id' => $r->user()->id, 'through_id' => $v['through_id'], 'count' => $count,
        ]);
        return response()->json(['ok' => true, 'count' => $count]);
    }

    public function archive(Request $r, int $id)
    {
        $count = DB::table('dhamma_payments')->where('id', $id)->whereNull('archived_at')
            ->update(['archived_at' => now(), 'archived_by' => $r->user()->id]);
        abort_unless($count, 409, 'Payment does not exist or is already archived.');
        Log::notice('Payment archived', ['actor_id' => $r->user()->id, 'payment_id' => $id]);
        return response()->json(['ok' => true]);
    }

    public function restore(Request $r, int $id)
    {
        $count = DB::table('dhamma_payments')->where('id', $id)->whereNotNull('archived_at')
            ->update(['archived_at' => null, 'archived_by' => null]);
        abort_unless($count, 409, 'Payment does not exist or is already active.');
        Log::notice('Payment restored', ['actor_id' => $r->user()->id, 'payment_id' => $id]);
        return response()->json(['ok' => true]);
    }
}
