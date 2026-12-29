<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WalletTopupRequest;
use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WalletController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user()->fresh();
        $owner = User::where('role', 'owner')->orderBy('id')->first();

        $topupRequests = WalletTopupRequest::with('user')
            ->where('user_id', $user->id)
            ->latest()
            ->get()
            ->map(fn (WalletTopupRequest $req) => $this->formatTopupRequest($req))
            ->values()
            ->all();

        $transactions = WalletTransaction::where('user_id', $user->id)
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (WalletTransaction $tx) => $this->formatTransaction($tx))
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'balance'                   => number_format((float) ($user->wallet_balance ?? 0), 2, '.', ''),
                'owner_name'                => $owner?->name,
                'owner_phone'               => $owner?->phone,
                'owner_payment_info'        => $owner?->payment_info,
                'owner_sham_cash_image_url' => $owner?->sham_cash_image_url,
                'topup_requests'            => $topupRequests,
                'transactions'              => $transactions,
            ],
        ]);
    }

    public function storeTopupRequest(Request $request)
    {
        $user = $request->user();

        if ($user->isOwner()) {
            return response()->json([
                'message' => app()->getLocale() === 'ar'
                    ? 'شحن المحفظة متاح لحسابات الزبائن فقط.'
                    : 'Wallet top-up is available for customer accounts only.',
            ], 403);
        }

        $request->merge([
            'transfer_reference' => trim((string) $request->input('transfer_reference', '')),
            'notes'              => $request->filled('notes')
                ? trim((string) $request->input('notes'))
                : null,
        ]);

        $validated = $request->validate([
            'amount'             => 'required|numeric|min:1|max:100000000',
            'transfer_reference' => 'required|string|max:255',
            'notes'              => 'nullable|string|max:500',
        ]);

        $topup = WalletTopupRequest::create([
            'user_id'            => $user->id,
            'amount'             => round((float) $validated['amount'], 2),
            'transfer_reference' => $validated['transfer_reference'],
            'notes'              => $validated['notes'] ?? null,
            'status'             => WalletTopupRequest::STATUS_PENDING,
        ]);

        $topup->load('user');

        $formattedAmount = $this->formatSyp((float) $topup->amount);
        $owners = User::where('role', 'owner')->get();
        foreach ($owners as $owner) {
            $owner->notify(new class($topup, $formattedAmount) extends Notification {
                public function __construct(
                    public WalletTopupRequest $topup,
                    public string $formattedAmount
                ) {}

                public function via(object $notifiable): array
                {
                    return ['database'];
                }

                public function toArray(object $notifiable): array
                {
                    $customerName = $this->topup->user?->name ?? 'زبون';
                    return [
                        'target_role'      => 'owner',
                        'type'             => 'wallet_topup_request',
                        'title_ar'         => 'طلب شحن محفظة جديد',
                        'title_en'         => 'New Wallet Top-Up Request',
                        'body_ar'          => "أرسل {$customerName} طلب شحن بمبلغ {$this->formattedAmount} ل.س • رقم الحوالة: {$this->topup->transfer_reference}.",
                        'body_en'          => "{$customerName} submitted a wallet top-up of {$this->formattedAmount} SYP • Ref: {$this->topup->transfer_reference}.",
                        'related_order_id' => null,
                        'related_topup_id' => $this->topup->id,
                        'remaining_days'   => null,
                        'is_read'          => false,
                    ];
                }
            });
        }

        return response()->json([
            'message' => app()->getLocale() === 'ar'
                ? 'تم إرسال طلب شحن المحفظة بنجاح وبانتظار مراجعة صاحب المكتبة.'
                : 'Wallet top-up request submitted and awaiting library owner verification.',
            'data' => $this->formatTopupRequest($topup),
        ], 201);
    }

    public function ownerIndex(Request $request)
    {
        $query = WalletTopupRequest::with(['user', 'reviewer'])->latest();

        if ($request->filled('status') && in_array($request->status, [
            WalletTopupRequest::STATUS_PENDING,
            WalletTopupRequest::STATUS_APPROVED,
            WalletTopupRequest::STATUS_REJECTED,
        ], true)) {
            $query->where('status', $request->status);
        }

        $items = $query->get()
            ->map(fn (WalletTopupRequest $req) => $this->formatTopupRequest($req))
            ->values()
            ->all();

        $pendingCount = WalletTopupRequest::where('status', WalletTopupRequest::STATUS_PENDING)->count();
        $approvedCount = WalletTopupRequest::where('status', WalletTopupRequest::STATUS_APPROVED)->count();
        $rejectedCount = WalletTopupRequest::where('status', WalletTopupRequest::STATUS_REJECTED)->count();

        return response()->json([
            'data' => $items,
            'meta' => [
                'pending_count'  => $pendingCount,
                'approved_count' => $approvedCount,
                'rejected_count' => $rejectedCount,
            ],
        ]);
    }

    public function approve(Request $request, WalletTopupRequest $topupRequest)
    {
        $reviewer = $request->user();

        $updated = DB::transaction(function () use ($topupRequest, $reviewer) {
            $locked = WalletTopupRequest::with('user')
                ->lockForUpdate()
                ->findOrFail($topupRequest->id);

            if ($locked->status !== WalletTopupRequest::STATUS_PENDING) {
                $msg = app()->getLocale() === 'ar'
                    ? 'تمت مراجعة طلب الشحن هذا مسبقاً.'
                    : 'This top-up request has already been reviewed.';
                throw ValidationException::withMessages(['status' => [$msg]]);
            }

            $customer = User::lockForUpdate()->findOrFail($locked->user_id);
            $newBalance = round((float) ($customer->wallet_balance ?? 0) + (float) $locked->amount, 2);
            $customer->wallet_balance = $newBalance;
            $customer->save();

            $locked->status = WalletTopupRequest::STATUS_APPROVED;
            $locked->rejection_reason = null;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->save();

            WalletTransaction::create([
                'user_id'        => $customer->id,
                'type'           => WalletTransaction::TYPE_TOPUP,
                'amount'         => (float) $locked->amount,
                'balance_after'  => $newBalance,
                'description_ar' => "شحن المحفظة (حوالة #{$locked->transfer_reference})",
                'description_en' => "Wallet top-up (Transfer #{$locked->transfer_reference})",
                'reference'      => $locked->transfer_reference,
            ]);

            $formattedAmount = $this->formatSyp((float) $locked->amount);
            $formattedBalance = $this->formatSyp($newBalance);

            $customer->notify(new class($locked, $formattedAmount, $formattedBalance) extends Notification {
                public function __construct(
                    public WalletTopupRequest $topup,
                    public string $formattedAmount,
                    public string $formattedBalance
                ) {}

                public function via(object $notifiable): array
                {
                    return ['database'];
                }

                public function toArray(object $notifiable): array
                {
                    return [
                        'target_role'      => 'borrower',
                        'type'             => 'wallet_topup_approved',
                        'title_ar'         => 'تم قبول طلب شحن المحفظة',
                        'title_en'         => 'Wallet Top-Up Approved',
                        'body_ar'          => "تمت إضافة {$this->formattedAmount} ل.س إلى محفظتك بعد التحقق من الحوالة #{$this->topup->transfer_reference}. رصيدك الحالي: {$this->formattedBalance} ل.س.",
                        'body_en'          => "{$this->formattedAmount} SYP was credited to your wallet (Transfer #{$this->topup->transfer_reference}). Current balance: {$this->formattedBalance} SYP.",
                        'related_order_id' => null,
                        'related_topup_id' => $this->topup->id,
                        'remaining_days'   => null,
                        'is_read'          => false,
                    ];
                }
            });

            return $locked->fresh(['user', 'reviewer']);
        });

        return response()->json([
            'message' => app()->getLocale() === 'ar'
                ? 'تم قبول طلب الشحن وإضافة الرصيد لمحفظة الزبون.'
                : 'Top-up request approved and wallet credited.',
            'data' => $this->formatTopupRequest($updated),
        ]);
    }

    public function reject(Request $request, WalletTopupRequest $topupRequest)
    {
        $reviewer = $request->user();

        $validated = $request->validate([
            'reason'           => 'nullable|string|max:500',
            'rejection_reason' => 'nullable|string|max:500',
        ]);

        $rawReason = $validated['reason'] ?? $validated['rejection_reason'] ?? null;
        $reason = is_string($rawReason) ? trim($rawReason) : null;
        if ($reason === '') {
            $reason = null;
        }

        $updated = DB::transaction(function () use ($topupRequest, $reviewer, $reason) {
            $locked = WalletTopupRequest::with('user')
                ->lockForUpdate()
                ->findOrFail($topupRequest->id);

            if ($locked->status !== WalletTopupRequest::STATUS_PENDING) {
                $msg = app()->getLocale() === 'ar'
                    ? 'تمت مراجعة طلب الشحن هذا مسبقاً.'
                    : 'This top-up request has already been reviewed.';
                throw ValidationException::withMessages(['status' => [$msg]]);
            }

            $locked->status = WalletTopupRequest::STATUS_REJECTED;
            $locked->rejection_reason = $reason;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->save();

            $customer = $locked->user;
            if ($customer) {
                $formattedAmount = $this->formatSyp((float) $locked->amount);
                $customer->notify(new class($locked, $formattedAmount, $reason) extends Notification {
                    public function __construct(
                        public WalletTopupRequest $topup,
                        public string $formattedAmount,
                        public ?string $reason
                    ) {}

                    public function via(object $notifiable): array
                    {
                        return ['database'];
                    }

                    public function toArray(object $notifiable): array
                    {
                        $bodyAr = "تم رفض طلب شحن المحفظة بمبلغ {$this->formattedAmount} ل.س (حوالة #{$this->topup->transfer_reference}).";
                        $bodyEn = "Your wallet top-up request of {$this->formattedAmount} SYP (Transfer #{$this->topup->transfer_reference}) was rejected.";
                        if ($this->reason !== null) {
                            $bodyAr .= " السبب: {$this->reason}";
                            $bodyEn .= " Reason: {$this->reason}";
                        }

                        return [
                            'target_role'      => 'borrower',
                            'type'             => 'wallet_topup_rejected',
                            'title_ar'         => 'تم رفض طلب شحن المحفظة',
                            'title_en'         => 'Wallet Top-Up Rejected',
                            'body_ar'          => $bodyAr,
                            'body_en'          => $bodyEn,
                            'related_order_id' => null,
                            'related_topup_id' => $this->topup->id,
                            'remaining_days'   => null,
                            'is_read'          => false,
                        ];
                    }
                });
            }

            return $locked->fresh(['user', 'reviewer']);
        });

        return response()->json([
            'message' => app()->getLocale() === 'ar'
                ? 'تم رفض طلب الشحن بنجاح.'
                : 'Top-up request rejected.',
            'data' => $this->formatTopupRequest($updated),
        ]);
    }

    private function formatTopupRequest(WalletTopupRequest $req): array
    {
        return [
            'id'                 => $req->id,
            'user_id'            => $req->user_id,
            'customer_name'      => $req->user?->name,
            'customer_phone'     => $req->user?->phone,
            'amount'             => number_format((float) $req->amount, 2, '.', ''),
            'transfer_reference' => $req->transfer_reference,
            'notes'              => $req->notes,
            'status'             => $req->status,
            'rejection_reason'   => $req->rejection_reason,
            'reviewed_at'        => optional($req->reviewed_at)->toIso8601ZuluString(),
            'created_at'         => optional($req->created_at)->toIso8601ZuluString(),
        ];
    }

    private function formatTransaction(WalletTransaction $tx): array
    {
        return [
            'id'             => $tx->id,
            'type'           => $tx->type,
            'direction'      => $tx->isCredit() ? 'credit' : 'debit',
            'amount'         => number_format((float) $tx->amount, 2, '.', ''),
            'balance_after'  => number_format((float) $tx->balance_after, 2, '.', ''),
            'description_ar' => $tx->description_ar,
            'description_en' => $tx->description_en,
            'reference'      => $tx->reference,
            'created_at'     => optional($tx->created_at)->toIso8601ZuluString(),
        ];
    }

    private function formatSyp(float $amount): string
    {
        if (abs($amount - round($amount)) < 0.005) {
            return number_format($amount, 0, '.', ',');
        }

        return number_format($amount, 2, '.', ',');
    }
}
