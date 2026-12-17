<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminFinanceController extends Controller
{
    public function index(Request $r)
    {
        $v = $r->validate([
            'section' => 'required|in:payments,methods,flowers,wallets,offerings',
            'status' => 'sometimes|in:all,pending,approved,rejected',
            'history' => 'sometimes|in:active,archived',
            'page' => 'sometimes|integer|min:1',
        ]);
        $active = DB::table('dhamma_payments')->whereNull('archived_at');
        $summary = [
            'approved' => (clone $active)->where('status', 'approved')->sum('amount'),
            'pending' => (clone $active)->where('status', 'pending')->count(),
            'archived' => DB::table('dhamma_payments')->whereNotNull('archived_at')->count(),
            'offerings' => DB::table('dhamma_offerings')->sum('price'),
        ];
        switch ($v['section']) {
            case 'methods':
                $rows = DB::table('dhamma_payment_methods')->orderBy('code')->get()->keyBy('code');
                foreach (['KBZPay', 'WavePay'] as $code) {
                    if (!$rows->has($code) && !$rows->keys()->contains(fn ($key) => strcasecmp($key, $code) === 0)) {
                        $rows->put($code, ['code' => $code, 'display_name' => $code, 'name' => '', 'account' => '', 'enabled' => false]);
                    }
                }
                return response()->json(['data' => $rows->values(), 'summary' => $summary, 'last_page' => 1]);
            case 'flowers':
                return response()->json(['data' => DB::table('dhamma_flowers')->orderBy('price')->get(), 'summary' => $summary, 'last_page' => 1]);
            case 'payments':
                $q = DB::table('dhamma_payments as p')
                    ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
                    ->select('p.id', 'p.user_id', 'p.method', 'p.amount', 'p.reference', 'p.status', 'p.created_at', 'p.archived_at', 'p.archived_by', 'u.name as user_name')
                    ->orderByDesc('p.id');
                if (($v['history'] ?? 'active') === 'archived') {
                    $q->whereNotNull('p.archived_at');
                } else {
                    $q->whereNull('p.archived_at');
                }
                if (($v['status'] ?? 'all') !== 'all') {
                    $q->where('p.status', $v['status']);
                }
                break;
            case 'wallets':
                $q = DB::table('dhamma_wallets as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
                    ->select('p.user_id', 'p.balance', 'u.name as user_name')->orderBy('p.user_id');
                break;
            default:
                $q = DB::table('dhamma_offerings as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
                    ->select('p.id', 'p.user_id', 'p.flower', 'p.quantity', 'p.price', 'p.created_at', 'u.name as user_name')->orderByDesc('p.id');
        }
        return response()->json(array_merge($q->paginate(30)->toArray(), ['summary' => $summary]));
    }
}
