<?php

namespace Modules\ProviderManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Carbon\Carbon;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\ProviderManagement\Entities\Provider;
use Modules\ProviderManagement\Lib\PendingCollectionService;
use Modules\ProviderManagement\Services\ZoneLeadPlan;
use Modules\TransactionModule\Entities\Account;
use Modules\TransactionModule\Entities\Transaction;
use Modules\UserManagement\Entities\User;
use \Illuminate\Foundation\Auth\Access\AuthorizesRequests;

/**
 * Admin panel -> "Provider Pending Amount Collect".
 *
 * Cash-after-service se jo admin commission provider par pending banti hai
 * (account_payable) uski provider-wise list + detail + collect.
 */
class PendingCollectionController extends Controller
{
    use AuthorizesRequests;

    protected Provider $provider;
    protected User $user;

    public function __construct(Provider $provider, User $user)
    {
        $this->provider = $provider;
        $this->user = $user;
    }

    /**
     * Provider-wise pending list.
     */
    public function index(Request $request): Renderable
    {
        $this->authorize('provider_view');

        $search = $request->get('search', '');
        $showAll = $request->get('filter') === 'all';

        $providers = $this->provider
            ->with(['owner.account'])
            ->when($search !== '', function ($query) use ($search) {
                $keys = explode(' ', $search);
                $query->where(function ($q) use ($keys) {
                    foreach ($keys as $key) {
                        $q->orWhere('company_name', 'LIKE', '%' . $key . '%')
                            ->orWhere('company_phone', 'LIKE', '%' . $key . '%')
                            ->orWhere('id', 'LIKE', '%' . $key . '%');
                    }
                });
            })
            ->when(!$showAll, function ($query) {
                $query->where(function ($q) {
                    $q->whereHas('owner.account', fn($account) => $account->where('account_payable', '>', 0))
                        ->orWhere('operating_mode', 'manager')
                        ->orWhereExists(function ($sub) {
                            $sub->select(DB::raw(1))
                                ->from('zone_provider_lead_plans as zplp')
                                ->join('zones as z', 'z.id', '=', 'zplp.zone_id')
                                ->whereColumn('zplp.provider_id', 'providers.id')
                                ->where('zplp.is_active', 1)
                                ->where('z.booking_leads_enabled', 1);
                        });
                });
            })
            ->orderByDesc('created_at')
            ->paginate(pagination_limit())
            ->appends(['search' => $search, 'filter' => $request->get('filter')]);

        $stats = $this->providerStats($providers->pluck('id')->all());
        $managerPending = [];
        $leadPending = [];
        foreach ($providers as $provider) {
            $leadPending[$provider->id] = ZoneLeadPlan::forProvider($provider->id);
            if (!providerIsManager($provider)) continue;
            $rows = PendingCollectionService::servicemanPendingList($provider->id, null, null, '', 200, 1, 'all')['data'];
            $managerPending[$provider->id] = round(array_sum(array_column($rows, 'pending_amount')), 2);
        }
        $threshold = PendingCollectionService::overdueDaysThreshold();

        $totalPending = (float) $this->user
            ->where('user_type', PROVIDER_USER_TYPES[0])
            ->join('accounts', 'accounts.user_id', '=', 'users.id')
            ->sum('accounts.account_payable');
        $allManagerIds = $this->provider->where('operating_mode', 'manager')->pluck('id');
        foreach ($allManagerIds as $managerId) {
            $rows = PendingCollectionService::servicemanPendingList($managerId, null, null, '', 200, 1, 'all')['data'];
            $totalPending += array_sum(array_column($rows, 'pending_amount'));
        }

        // Zone lead subscription dues (fixed / commission) bhi total me count hoti hain.
        $totalLeadPending = 0.0;
        $leadProviderIds = $this->provider
            ->whereNotNull('zone_id')
            ->whereExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('zone_provider_lead_plans as zplp')
                    ->join('zones as z', 'z.id', '=', 'zplp.zone_id')
                    ->whereColumn('zplp.provider_id', 'providers.id')
                    ->where('zplp.is_active', 1)
                    ->where('z.booking_leads_enabled', 1);
            })
            ->pluck('id');
        foreach ($leadProviderIds as $leadProviderId) {
            $plan = ZoneLeadPlan::forProvider($leadProviderId);
            $totalLeadPending += (float) ($plan['amount_due'] ?? 0);
        }
        $totalPending += $totalLeadPending;

        return view('providermanagement::admin.pending-collection.index',
            compact('providers', 'stats', 'managerPending', 'leadPending', 'search', 'threshold', 'showAll', 'totalPending', 'totalLeadPending'));
    }

    /**
     * Ek provider ka detail — serviceman-wise pending, bookings, reviews.
     */
    public function show($provider_id, Request $request): Renderable|RedirectResponse
    {
        $this->authorize('provider_view');

        $provider = $this->provider->with(['owner.account', 'zone'])->find($provider_id);
        if (!isset($provider)) {
            Toastr::error(translate(DEFAULT_404['message']));
            return back();
        }
        $isManager = providerIsManager($provider);

        [$from, $to] = $this->dateRange($request);

        // Current balances are all-time; the date filter below is for histories only.
        $servicemen = PendingCollectionService::servicemanPendingList(
            $provider->id, null, null, '', 200, 1, 'all'
        )['data'];
        $servicemanPayouts = DB::table('accounts as a')
            ->join('servicemen as s', 's.user_id', '=', 'a.user_id')
            ->where('s.provider_id', $provider->id)
            ->pluck('a.account_receivable', 's.id');
        foreach ($servicemen as &$servicemanRow) {
            $servicemanRow['admin_payout_due'] = $isManager
                ? round((float) ($servicemanPayouts[$servicemanRow['serviceman_id']] ?? 0), 2)
                : 0.0;
        }
        unset($servicemanRow);

        $pendingAmount = $isManager
            ? round(array_sum(array_column($servicemen, 'pending_amount')), 2)
            : (float) ($provider->owner?->account?->account_payable ?? 0);
        $pendingSince = $isManager
            ? collect($servicemen)->filter(fn($row) => (float) ($row['pending_amount'] ?? 0) > 0 && !empty($row['oldest_pending_at']))
                ->pluck('oldest_pending_at')->map(fn($date) => Carbon::parse($date))->sort()->first()
            : PendingCollectionService::providerPendingSince($provider->id);
        $overdueDays = $pendingSince ? (int) $pendingSince->diffInDays(Carbon::now()) : 0;
        $threshold = PendingCollectionService::overdueDaysThreshold();

        $bookingStats = DB::table('bookings')
            ->where('provider_id', $provider->id)
            ->select('booking_status', DB::raw('COUNT(*) as total'))
            ->groupBy('booking_status')
            ->pluck('total', 'booking_status');

        // Serviceman-wise rating (review uske naam ke saath dikhega)
        $servicemanRatings = DB::table('reviews')
            ->where('provider_id', $provider->id)
            ->whereNotNull('serviceman_id')
            ->select('serviceman_id', DB::raw('COUNT(*) as total'), DB::raw('AVG(review_rating) as average'))
            ->groupBy('serviceman_id')
            ->get()->keyBy('serviceman_id');

        foreach ($servicemen as &$row) {
            $rating = $servicemanRatings[$row['serviceman_id']] ?? null;
            $row['total_reviews'] = (int) ($rating->total ?? 0);
            $row['average_rating'] = round((float) ($rating->average ?? 0), 1);
        }
        unset($row);

        $reviews = DB::table('reviews as r')
            ->leftJoin('servicemen as s', 's.id', '=', 'r.serviceman_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('r.provider_id', $provider->id)
            ->orderByDesc('r.created_at')
            ->limit(20)
            ->select(
                'r.id', 'r.review_rating', 'r.review_comment', 'r.created_at',
                'u.first_name as serviceman_first_name', 'u.last_name as serviceman_last_name'
            )
            ->get();

        $reviewSummary = DB::table('reviews')
            ->where('provider_id', $provider->id)
            ->select(DB::raw('COUNT(*) as total'), DB::raw('AVG(review_rating) as average'))
            ->first();

        // Konsi-konsi service provider ke servicemen ne deliver ki (with bookings)
        $services = DB::table('bookings as b')
            ->leftJoin('categories as sc', 'sc.id', '=', 'b.sub_category_id')
            ->leftJoin('categories as mc', 'mc.id', '=', 'b.category_id')
            ->where('b.provider_id', $provider->id)
            ->when($from, fn($q) => $q->whereDate('b.created_at', '>=', $from))
            ->when($to, fn($q) => $q->whereDate('b.created_at', '<=', $to))
            ->select(
                DB::raw("COALESCE(sc.name, '-') as service_name"),
                DB::raw("COALESCE(mc.name, '-') as category_name"),
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN b.booking_status = 'completed' THEN 1 ELSE 0 END) as completed")
            )
            ->groupBy('sc.name', 'mc.name')
            ->orderByDesc('total')
            ->get();

        $totalServicemanPending = array_sum(array_column($servicemen, 'pending_amount'));

        $providerPayments = DB::table('transactions')
            ->where('from_user_id', $provider->owner?->id)
            ->where('trx_type', 'paid_commission')
            ->when($from, fn($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn($q) => $q->whereDate('created_at', '<=', $to))
            ->orderByDesc('created_at')->limit(100)
            ->get(['id', 'debit as amount', 'created_at']);

        $servicemanCollections = DB::table('serviceman_cash_collections as c')
            ->join('servicemen as s', 's.id', '=', 'c.serviceman_id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('c.provider_id', $provider->id)
            ->when($from, fn($q) => $q->whereDate('c.created_at', '>=', $from))
            ->when($to, fn($q) => $q->whereDate('c.created_at', '<=', $to))
            ->orderByDesc('c.created_at')->limit(100)
            ->select('c.id', 'c.amount', 'c.note', 'c.created_at', 'u.first_name', 'u.last_name')
            ->get();

        $salaryPayments = $isManager
            ? DB::table('manager_salary_payments')->where('provider_id', $provider->id)->orderByDesc('salary_month')->get()
            : collect();

        $bookingLedgers = DB::table('bookings as b')
            ->join('booking_details_amounts as a', 'a.booking_id', '=', 'b.id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'b.sub_category_id')
            ->leftJoin('categories as mc', 'mc.id', '=', 'b.category_id')
            ->leftJoin('servicemen as s', 's.id', '=', 'b.serviceman_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('b.provider_id', $provider->id)
            ->where('b.booking_status', 'completed')
            ->where('b.payment_method', 'cash_after_service')
            ->whereNotNull('b.serviceman_id')->whereNull('a.booking_repeat_id')
            ->groupBy('b.id', 'b.serviceman_id', 'b.readable_id', 'b.created_at', 'b.total_booking_amount',
                'b.extra_fee', 'b.total_tax_amount', 'b.platform_fee', 'sc.name', 'mc.name', 'u.first_name', 'u.last_name')
            ->orderByDesc('b.created_at')
            ->select('b.id', 'b.serviceman_id', 'b.readable_id', 'b.created_at', 'b.total_booking_amount',
                'b.extra_fee', 'b.total_tax_amount', 'b.platform_fee', 'sc.name as sub_category_name',
                'mc.name as category_name', 'u.first_name as serviceman_first_name',
                'u.last_name as serviceman_last_name',
                DB::raw('SUM(a.admin_commission) as admin_share'),
                DB::raw('SUM(a.provider_commission) as provider_share'),
                DB::raw('SUM(a.serviceman_earning) as serviceman_earning'),
                DB::raw('SUM(a.discount_by_admin) as admin_discount'),
                DB::raw('SUM(a.coupon_discount_by_admin) as admin_coupon_discount'),
                DB::raw('SUM(a.campaign_discount_by_admin) as admin_campaign_discount'))
            ->get();

        $allCollections = DB::table('serviceman_cash_collections')
            ->where('provider_id', $provider->id)
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'serviceman_id', 'amount', 'note', 'created_at'])
            ->groupBy('serviceman_id');

        foreach ($bookingLedgers->groupBy('serviceman_id') as $servicemanId => $ledgerGroup) {
            $oldestFirst = $ledgerGroup->sortBy('created_at')->values();
            $remainingByBooking = [];
            $adminRemainingByBooking = [];
            $providerRemainingByBooking = [];
            foreach ($oldestFirst as $ledger) {
                $bookingSplit = PendingCollectionService::bookingDueBreakdown($provider, (object) [
                    'extra_fee' => $ledger->extra_fee,
                    'total_tax_amount' => $ledger->total_tax_amount,
                    'platform_fee' => $ledger->platform_fee ?? 0,
                    'admin_commission' => $ledger->admin_share,
                    'provider_commission' => $ledger->provider_share,
                    'serviceman_earning' => $ledger->serviceman_earning,
                    'discount_by_admin' => $ledger->admin_discount ?? 0,
                    'coupon_discount_by_admin' => $ledger->admin_coupon_discount ?? 0,
                    'campaign_discount_by_admin' => $ledger->admin_campaign_discount ?? 0,
                ]);
                $ledger->admin_due = $bookingSplit['admin_due'];
                $ledger->provider_due = $bookingSplit['provider_due'];
                $ledger->serviceman_due = $bookingSplit['due'];
                $remainingByBooking[] = $bookingSplit['due'];
                $adminRemainingByBooking[] = $bookingSplit['admin_due'];
                $providerRemainingByBooking[] = $bookingSplit['provider_due'];
                $ledger->serviceman_payment_history = [];
                $ledger->serviceman_collected = 0.0;
                $ledger->admin_collected = 0.0;
                $ledger->provider_collected = 0.0;
            }

            $bookingIndex = 0;
            foreach ($allCollections[$servicemanId] ?? [] as $receipt) {
                $left = round((float) $receipt->amount, 2);
                while ($left > 0.009 && $bookingIndex < $oldestFirst->count()) {
                    if ($remainingByBooking[$bookingIndex] <= 0.009) {
                        $bookingIndex++;
                        continue;
                    }
                    $amount = round(min($left, $remainingByBooking[$bookingIndex]), 2);
                    $ledger = $oldestFirst[$bookingIndex];
                    $ledger->serviceman_collected = round($ledger->serviceman_collected + $amount, 2);
                    $adminAmount = round(min($amount, $adminRemainingByBooking[$bookingIndex]), 2);
                    $providerAmount = round($amount - $adminAmount, 2);
                    $ledger->admin_collected = round($ledger->admin_collected + $adminAmount, 2);
                    $ledger->provider_collected = round($ledger->provider_collected + $providerAmount, 2);
                    $adminRemainingByBooking[$bookingIndex] = round($adminRemainingByBooking[$bookingIndex] - $adminAmount, 2);
                    $providerRemainingByBooking[$bookingIndex] = round($providerRemainingByBooking[$bookingIndex] - $providerAmount, 2);
                    $ledger->serviceman_payment_history[] = [
                        'amount' => $amount,
                        'note' => $receipt->note,
                        'created_at' => $receipt->created_at,
                    ];
                    $left = round($left - $amount, 2);
                    $remainingByBooking[$bookingIndex] = round($remainingByBooking[$bookingIndex] - $amount, 2);
                    if ($remainingByBooking[$bookingIndex] <= 0.009) {
                        $bookingIndex++;
                    }
                }
            }

            foreach ($oldestFirst as $index => $ledger) {
                $ledger->serviceman_pending = round(max($remainingByBooking[$index] ?? 0, 0), 2);
                $ledger->admin_pending = round(max($adminRemainingByBooking[$index] ?? 0, 0), 2);
                $ledger->provider_pending = round(max($providerRemainingByBooking[$index] ?? 0, 0), 2);
            }
        }

        if ($from || $to) {
            $bookingLedgers = $bookingLedgers->filter(function ($booking) use ($from, $to) {
                $date = Carbon::parse($booking->created_at)->toDateString();
                return (!$from || $date >= $from) && (!$to || $date <= $to);
            })->values();
        }

        // Zone lead subscription (fixed / commission) — admin yahi se collect karta hai.
        $leadPlan = ZoneLeadPlan::forProvider($provider->id);
        $leadPlanPayments = DB::table('zone_provider_lead_plan_payments')
            ->where('provider_id', $provider->id)
            ->where('zone_id', $provider->zone_id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return view('providermanagement::admin.pending-collection.show', compact(
            'provider',
            'servicemen',
            'pendingAmount',
            'pendingSince',
            'overdueDays',
            'threshold',
            'bookingStats',
            'reviews',
            'reviewSummary',
            'services',
            'totalServicemanPending',
            'providerPayments',
            'servicemanCollections',
            'bookingLedgers',
            'salaryPayments',
            'isManager',
            'leadPlan',
            'leadPlanPayments',
        ));
    }

    /** Admin records a bank/manual payout for digital-booking serviceman earnings. */
    public function payServiceman(Request $request): RedirectResponse
    {
        $this->authorize('provider_update');
        $validator = Validator::make($request->all(), [
            'provider_id' => 'required|exists:providers,id',
            'serviceman_id' => 'required|exists:servicemen,id',
            'amount' => 'required|numeric|min:0.01',
            'note' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            Toastr::error(translate('Amount is required and must be greater than 0'));
            return back();
        }

        $provider = $this->provider->find($request['provider_id']);
        if (!$provider || !providerIsManager($provider)) {
            Toastr::error(translate('Serviceman payout is available only for manager accounts'));
            return back();
        }
        $serviceman = DB::table('servicemen as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $request['serviceman_id'])->where('s.provider_id', $provider->id)
            ->select('s.id', 's.user_id')->first();
        if (!$serviceman) {
            Toastr::error(translate(DEFAULT_404['message']));
            return back();
        }

        try {
            DB::transaction(function () use ($request, $provider, $serviceman) {
                $servicemanAccount = Account::where('user_id', $serviceman->user_id)->lockForUpdate()->first();
                $amount = round((float) $request['amount'], 2);
                if (!$servicemanAccount || $amount > (float) $servicemanAccount->account_receivable) {
                    throw new \DomainException(translate('Amount can not be greater than serviceman payout due'));
                }

                $adminId = User::where('user_type', ADMIN_USER_TYPES[0])->value('id');
                $adminAccount = Account::where('user_id', $adminId)->lockForUpdate()->first();
                if (!$adminAccount) throw new \RuntimeException('Admin account is missing');

                $servicemanAccount->account_receivable -= $amount;
                $servicemanAccount->save();
                $adminAccount->total_expense += $amount;
                $adminAccount->save();

                Transaction::create([
                    'ref_trx_id' => null,
                    'booking_id' => null,
                    'trx_type' => 'serviceman_payout',
                    'debit' => $amount,
                    'credit' => 0,
                    'balance' => $servicemanAccount->account_receivable,
                    'from_user_id' => $adminId,
                    'to_user_id' => $serviceman->user_id,
                    'from_user_account' => ACCOUNT_STATES[3]['value'],
                    'to_user_account' => null,
                ]);
                Transaction::create([
                    'ref_trx_id' => null,
                    'booking_id' => null,
                    'trx_type' => 'serviceman_payout',
                    'debit' => $amount,
                    'credit' => 0,
                    'balance' => $adminAccount->total_expense,
                    'from_user_id' => $adminId,
                    'to_user_id' => $serviceman->user_id,
                    'from_user_account' => ACCOUNT_STATES[1]['value'],
                    'to_user_account' => ACCOUNT_STATES[3]['value'],
                    'reference_note' => $request->input('note'),
                ]);
            });
        } catch (\DomainException $exception) {
            Toastr::error($exception->getMessage());
            return back();
        }

        Toastr::success(translate('Serviceman payout recorded'));
        return back();
    }

    /** Admin records the fixed manager salary after completing its bank transfer. */
    public function payManagerSalary(Request $request): RedirectResponse
    {
        $this->authorize('provider_update');
        $validator = Validator::make($request->all(), [
            'provider_id' => 'required|exists:providers,id',
            'salary_month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'note' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            Toastr::error(translate('Select a valid salary month'));
            return back();
        }

        $provider = $this->provider->find($request['provider_id']);
        $amount = round((float) ($provider?->manager_monthly_salary ?? 0), 2);
        if (!$provider || !providerIsManager($provider) || $amount <= 0) {
            Toastr::error(translate('Configure a positive manager monthly salary first'));
            return back();
        }

        $salaryMonth = Carbon::createFromFormat('Y-m', $request['salary_month'])->startOfMonth()->toDateString();
        try {
            DB::transaction(function () use ($provider, $amount, $salaryMonth, $request) {
                $adminId = User::where('user_type', ADMIN_USER_TYPES[0])->value('id');
                $adminAccount = Account::where('user_id', $adminId)->lockForUpdate()->first();
                if (!$adminAccount) throw new \RuntimeException('Admin account is missing');
                $adminAccount->total_expense += $amount;
                $adminAccount->save();

                $paymentId = (string) \Illuminate\Support\Str::uuid();
                DB::table('manager_salary_payments')->insert([
                    'id' => $paymentId,
                    'provider_id' => $provider->id,
                    'paid_by' => auth()->id(),
                    'salary_month' => $salaryMonth,
                    'amount' => $amount,
                    'reference_note' => $request->input('note'),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                Transaction::create([
                    'ref_trx_id' => null,
                    'booking_id' => null,
                    'trx_type' => 'manager_salary',
                    'debit' => $amount,
                    'credit' => 0,
                    'balance' => $adminAccount->total_expense,
                    'from_user_id' => $adminId,
                    'to_user_id' => $provider->user_id,
                    'from_user_account' => ACCOUNT_STATES[1]['value'],
                    'to_user_account' => null,
                    'reference_note' => $salaryMonth . ($request->input('note') ? ' · ' . $request->input('note') : ''),
                ]);
            });
        } catch (\Illuminate\Database\QueryException $exception) {
            Toastr::error(translate('Salary for this month has already been recorded'));
            return back();
        }

        Toastr::success(translate('Manager salary payment recorded'));
        return back();
    }

    /**
     * Admin provider se pending commission collect karta hai.
     */
    public function collectCash(Request $request): RedirectResponse
    {
        $this->authorize('provider_update');

        $validator = Validator::make($request->all(), [
            'provider_id' => 'required|exists:providers,id',
            'serviceman_id' => 'nullable|exists:servicemen,id',
            'amount' => 'required|numeric|decimal:0,2|min:0.01',
        ]);

        if ($validator->fails()) {
            Toastr::error(translate('Amount is required and must be greater than 0'));
            return back();
        }

        $providerUserId = get_user_id($request['provider_id'], PROVIDER_USER_TYPES[0]);
        $provider = $this->provider->find($request['provider_id']);
        if ($provider && providerIsManager($provider)) {
            if (!$request->filled('serviceman_id')) {
                Toastr::error(translate('Select a serviceman for direct manager-mode collection'));
                return back();
            }

            $serviceman = DB::table('servicemen as s')
                ->join('users as u', 'u.id', '=', 's.user_id')
                ->where('s.id', $request['serviceman_id'])
                ->where('s.provider_id', $provider->id)
                ->select('s.id', 's.provider_id', 's.user_id', 'u.first_name', 'u.last_name')
                ->first();
            if (!$serviceman) {
                Toastr::error(translate(DEFAULT_404['message']));
                return back();
            }

            try {
                DB::transaction(function () use ($request, $provider, $serviceman) {
                    DB::table('servicemen')->where('id', $serviceman->id)->lockForUpdate()->first();
                    $snapshot = PendingCollectionService::servicemanSnapshot($provider->id, $serviceman->id);
                    $amount = round((float) $request['amount'], 2);
                    if ($amount > (float) $snapshot['pending']) {
                        throw new \DomainException(translate('Amount can not be greater than pending balance'));
                    }

                    $adminId = User::where('user_type', ADMIN_USER_TYPES[0])->value('id');
                    $adminAccount = Account::where('user_id', $adminId)->lockForUpdate()->first();
                    if (!$adminAccount) {
                        throw new \RuntimeException('Admin account is missing');
                    }
                    $adminAccount->received_balance += $amount;
                    $adminAccount->account_receivable = max(0, $adminAccount->account_receivable - $amount);
                    $adminAccount->save();

                    $this->collection->create([
                        'provider_id' => $provider->id,
                        'serviceman_id' => $serviceman->id,
                        'amount' => $amount,
                        'collected_by' => auth()->id(),
                        'note' => $request->input('note') ?: 'Collected directly by admin',
                    ]);

                    $receiptTransaction = Transaction::create([
                        'ref_trx_id' => null,
                        'booking_id' => null,
                        'trx_type' => TRX_TYPE['received_commission'],
                        'debit' => 0,
                        'credit' => $amount,
                        'balance' => $adminAccount->received_balance,
                        'from_user_id' => $serviceman->user_id,
                        'to_user_id' => $adminId,
                        'from_user_account' => null,
                        'to_user_account' => ACCOUNT_STATES[1]['value'],
                    ]);

                    Transaction::create([
                        'ref_trx_id' => $receiptTransaction->id,
                        'booking_id' => null,
                        'trx_type' => TRX_TYPE['receivable_commission'],
                        'debit' => $amount,
                        'credit' => 0,
                        'balance' => $adminAccount->account_receivable,
                        'from_user_id' => $adminId,
                        'to_user_id' => $serviceman->user_id,
                        'from_user_account' => ACCOUNT_STATES[3]['value'],
                        'to_user_account' => null,
                    ]);
                });
            } catch (\DomainException $exception) {
                Toastr::error($exception->getMessage());
                return back();
            }

            Toastr::success(translate('Amount collected directly from serviceman'));
            return back();
        }

        $providerUser = $this->user->with(['account'])->find($providerUserId);

        if (is_null($providerUser) || is_null($providerUser->account)) {
            Toastr::error(translate(DEFAULT_404['message']));
            return back();
        }

        if ($request['amount'] > $providerUser->account->account_payable) {
            Toastr::error(translate(COLLECT_CASH_FAIL_200['message']));
            return back();
        }

        collectCashTransaction($request->provider_id, $request['amount']);

        Toastr::success(translate(COLLECT_CASH_SUCCESS_200['message']));
        return back();
    }

    /**
     * Admin provider se zone lead subscription ka pending amount collect karta hai.
     * Fixed ho ya commission — dono ka due isi se settle hota hai aur admin
     * ledger me income entry banti hai.
     */
    public function collectLeadSubscription(Request $request): RedirectResponse
    {
        $this->authorize('provider_update');

        $validator = Validator::make($request->all(), [
            'provider_id' => 'required|exists:providers,id',
            'amount' => 'required|numeric|decimal:0,2|min:0.01',
            'note' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            Toastr::error(translate('Amount is required and must be greater than 0'));
            return back();
        }

        $provider = $this->provider->find($request['provider_id']);
        if (!$provider || empty($provider->zone_id)) {
            Toastr::error(translate(DEFAULT_404['message']));
            return back();
        }

        try {
            ZoneLeadPlan::collect(
                $provider->id,
                $provider->zone_id,
                round((float) $request['amount'], 2),
                $request->input('note'),
                auth()->id()
            );
        } catch (\DomainException $exception) {
            Toastr::error($exception->getMessage());
            return back();
        }

        Toastr::success(translate('Zone lead subscription payment recorded'));
        return back();
    }

    /**
     * Provider-wise ek saath stats (booking counts, serviceman count, pending since).
     *
     * @param  array<int, string>  $providerIds
     */
    private function providerStats(array $providerIds): array
    {
        if (empty($providerIds)) {
            return [];
        }

        $bookings = DB::table('bookings')
            ->whereIn('provider_id', $providerIds)
            ->select(
                'provider_id',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN booking_status = 'completed' THEN 1 ELSE 0 END) as completed")
            )
            ->groupBy('provider_id')
            ->get()->keyBy('provider_id');

        $servicemen = DB::table('servicemen')
            ->whereIn('provider_id', $providerIds)
            ->whereNull('deleted_at')
            ->select('provider_id', DB::raw('COUNT(*) as total'))
            ->groupBy('provider_id')
            ->get()->keyBy('provider_id');

        $stats = [];
        foreach ($providerIds as $id) {
            $pendingSince = PendingCollectionService::providerPendingSince($id);
            $overdueDays = $pendingSince ? (int) $pendingSince->diffInDays(Carbon::now()) : 0;

            $stats[$id] = [
                'total_bookings' => (int) ($bookings[$id]->total ?? 0),
                'completed_bookings' => (int) ($bookings[$id]->completed ?? 0),
                'servicemen' => (int) ($servicemen[$id]->total ?? 0),
                'pending_since' => $pendingSince,
                'overdue_days' => $overdueDays,
            ];
        }

        return $stats;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function dateRange(Request $request): array
    {
        $from = $request['from'] ?? null;
        $to = $request['to'] ?? null;

        try {
            $from = $from ? Carbon::parse($from)->toDateString() : null;
            $to = $to ? Carbon::parse($to)->toDateString() : null;
        } catch (\Throwable $e) {
            $from = null;
            $to = null;
        }

        return [$from, $to];
    }
}
