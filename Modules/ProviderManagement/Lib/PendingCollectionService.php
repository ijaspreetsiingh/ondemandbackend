<?php

namespace Modules\ProviderManagement\Lib;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\BookingModule\Entities\Booking;

/**
 * Cash-after-service ke baad banne wale pending commission ka calculation.
 *
 * Flow samajhne ke liye:
 *  - Customer cash_after_service choose karta hai -> serviceman customer se
 *    pura cash le leta hai.
 *  - Us cash me se provider edit me set ki hui DONO commissions cut hoti hain:
 *      * admin_commission    (admin ka %  + platform fee)
 *      * provider_commission (provider ka %)
 *    Iske alawa visiting / extra charge (bookings.extra_fee) bhi poora admin
 *    ka hota hai — usme koi commission lagti hi nahi, wo 100% wapas jata hai.
 *    Yahi teen cheezein serviceman ke paas pending rehti hain jo wo provider ko
 *    wapas deta hai. Bacha hua (serviceman_earning) uski apni kamai hai.
 *  - Booking complete hone par ye breakdown booking_details_amounts me snapshot
 *    ban ke store ho jaata hai (BookingTrait::calculateCommissionDetails).
 *
 * Isi liye serviceman ka "pending" = uski completed cash bookings ke
 * (admin_commission + provider_commission + extra_fee) ka sum, jisme se provider
 * ne jo recover kiya (serviceman_cash_collections) use ghata dete hain.
 */
class PendingCollectionService
{
    /** Kitne din tak hisaab clear na hone par "overdue" (red) mana jaye. */
    public const DEFAULT_OVERDUE_DAYS = 4;

    /**
     * Business settings se overdue days lo. Setting na mile to default 4.
     */
    public static function overdueDaysThreshold(): int
    {
        try {
            $value = business_config('pending_collection_overdue_days', 'provider_config')->live_values ?? null;
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        } catch (\Throwable $e) {
            // setting missing / boot issue -> default hi use karo
        }

        return self::DEFAULT_OVERDUE_DAYS;
    }

    /**
     * Provider ke saare completed cash bookings ki raw rows (per booking), jinse
     * due / serviceman-share nikala jaata hai. Charge-owner logic (admin panel ke
     * "Extra Charge Distribution") per-provider hoti hai, isliye raw rows chahiye.
     *
     * @return Collection<int, object>
     */
    public static function cashBookingRows(string $providerId, ?string $servicemanId = null, ?string $from = null, ?string $to = null): Collection
    {
        $rows = DB::table('bookings as b')
            ->leftJoin('booking_details_amounts as a', 'a.booking_id', '=', 'b.id')
            ->where('b.provider_id', $providerId)
            ->where('b.payment_method', 'cash_after_service')
            ->where('b.booking_status', 'completed')
            ->whereNotNull('b.serviceman_id')
            ->where(function ($q) {
                $q->whereNull('a.booking_repeat_id')->orWhereNull('a.id');
            })
            ->when($servicemanId, fn($q) => $q->where('b.serviceman_id', $servicemanId))
            ->when($from, fn($q) => $q->whereDate('b.created_at', '>=', $from))
            ->when($to, fn($q) => $q->whereDate('b.created_at', '<=', $to))
            ->select(
                'b.id as booking_id',
                'b.serviceman_id',
                'b.created_at',
                'b.extra_fee',
                'b.total_tax_amount',
                'b.platform_fee',
                'a.admin_commission',
                'a.provider_commission',
                'a.serviceman_earning',
                'a.discount_by_admin',
                'a.coupon_discount_by_admin',
                'a.campaign_discount_by_admin'
            )
            ->orderBy('b.created_at')
            ->get();

        // Purani (is code update se pehle complete hui) bookings ka
        // booking_details_amounts snapshot save hi nahi hua tha. Pehle INNER JOIN
        // ki wajah se aisi bookings poori list se bahar ho jaati thin (pending
        // kam dikhta tha). Ab LEFT JOIN se row aati hai — usme commission columns
        // khaali hote hain, isliye runtime par provider config se nikaal ke
        // bhar dete hain. Isse purani bookings bhi 0 0 ke bajaye asli amount
        // dikhati hain.
        return self::withRuntimeCommissions($rows);
    }

    /**
     * Jin rows ka commission snapshot maujood nahi (purani bookings), unke
     * admin/provider/serviceman shares runtime par nikaal kar bhar do taaki
     * aage ka poora due/earning math bina change chale.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private static function withRuntimeCommissions(Collection $rows): Collection
    {
        $needsFill = $rows->filter(fn($row) => $row->admin_commission === null);
        if ($needsFill->isEmpty()) {
            return $rows;
        }

        foreach ($needsFill as $row) {
            $row->admin_commission = 0;
            $row->provider_commission = 0;
            $row->serviceman_earning = 0;
            $row->discount_by_admin = 0;
            $row->coupon_discount_by_admin = 0;
            $row->campaign_discount_by_admin = 0;

            $booking = Booking::find($row->booking_id);
            if (!$booking) {
                continue;
            }

            $computed = $booking->calculateCommissionDetails($booking);
            $row->admin_commission = round((float) $computed['adminCommission'], 2);
            $row->provider_commission = round((float) $computed['providerCommission'], 2);
            $row->serviceman_earning = round((float) $computed['servicemanEarning'], 2);

            // Snapshot ka admin_commission GROSS hota hai (usme admin ke diye
            // gaye discount ka hissa shaamil hai). Purani booking me wo alag
            // column me nahi milta, isliye gross - net ka farak discount column
            // me daal dete hain taaki net admin due ledger ke barabar aaye.
            $adminDiscount = (float) $computed['adminCommission'] - (float) $computed['adminCommissionWithoutCost'];
            if ($adminDiscount > 0) {
                $row->discount_by_admin = round($adminDiscount, 2);
            }
        }

        return $rows;
    }

    /**
     * Admin ka provider par pending — "Due to Admin".
     *
     * Ledger me ye `accounts.account_payable` hota hai, lekin purani bookings ka
     * ledger entry bhi nahi bana tha, isliye live booking data se nikaalte hain:
     *  - har completed cash booking ka admin hissa (net admin commission +
     *    owner-admin wale extra fee / tax), minus
     *  - jo provider ne admin ko already pay kar diya (paid_commission debits).
     */
    public static function providerAdminDue(string $providerId): array
    {
        $provider = DB::table('providers')->where('id', $providerId)->first();
        $accrued = 0.0;

        if ($provider) {
            foreach (self::cashBookingRows($providerId) as $row) {
                $accrued += (float) self::bookingDueBreakdown($provider, $row)['admin_due'];
            }
        }

        $providerUserId = DB::table('providers')->where('id', $providerId)->value('user_id');
        $provider = DB::table('providers')->where('id', $providerId)->first();
        $collected = $provider && providerIsManager($provider)
            ? (float) DB::table('serviceman_cash_collections')->where('provider_id', $providerId)->sum('amount')
            : ($providerUserId
                ? (float) DB::table('transactions')
                    ->where('from_user_id', $providerUserId)
                    ->where('trx_type', 'paid_commission')
                    ->sum('debit')
                : 0.0);

        return [
            'accrued' => round($accrued, 2),
            'collected' => round($collected, 2),
            'due' => round(max($accrued - $collected, 0), 2),
        ];
    }

    /**
     * Ek cash booking par serviceman provider ko kitna wapas dega (due) aur uski
     * apni kamai kitni hai — charge-owner setting lagakar.
     *
     * @return array{due: float, serviceman_earning: float}
     */
    public static function bookingDueShare($provider, object $row): array
    {
        $charges = [
            'extra_fee' => (float) ($row->extra_fee ?? 0),
            'tax' => (float) ($row->total_tax_amount ?? 0),
            'platform_fee' => (float) ($row->platform_fee ?? 0) ?: (float) ($provider->platform_fee_amount ?? 0),
        ];

        $adjust = providerBookingChargeDueAdjustment($provider, $charges);

        // Snapshot ka admin_commission GROSS hota hai (usme admin ke diye gaye
        // discount/coupon/campaign ki promotional cost bhi shaamil hai). Lekin
        // customer ne wo discount paisa to diya hi nahi — ledger admin ka NET
        // commission rakhta hai. Isliye due nikaalne se pehle admin ke discount
        // hata dete hain, warna serviceman bina_vajah zyada paisa wapas karta
        // (uski kamai galat kam ho jaati).
        $netAdminCommission = (float) $row->admin_commission - self::adminDiscountOf($row);

        $due = $netAdminCommission + (float) $row->provider_commission + (float) $row->extra_fee + $adjust['due'];
        $servicemanEarning = (float) $row->serviceman_earning + $adjust['serviceman'];

        return [
            'due' => round(max($due, 0), 2),
            'serviceman_earning' => round(max($servicemanEarning, 0), 2),
        ];
    }

    /**
     * Booking par admin ke diye gaye total discount (promotional cost).
     * Purani rows me ye columns missing ho sakte hain -> 0.
     */
    private static function adminDiscountOf(object $row): float
    {
        return (float) ($row->discount_by_admin ?? 0)
            + (float) ($row->coupon_discount_by_admin ?? 0)
            + (float) ($row->campaign_discount_by_admin ?? 0);
    }

    /**
     * Split the amount due back from a Service Man by its configured owner.
     * Platform fee is already included in the stored commission shares.
     */
    public static function bookingDueBreakdown($provider, object $row): array
    {
        $owners = providerChargeOwners($provider);

        // admin_due NET se start hota hai (promotional discount hata ke), ledger
        // ke hisab se. provider_due baad me residual (due - admin_due) se set
        // hota hai taaki dono jod kar exactly "due" aaye.
        $adminDue = (float) ($row->admin_commission ?? 0) - self::adminDiscountOf($row);
        $providerDue = (float) ($row->provider_commission ?? 0);
        $extraFee = (float) ($row->extra_fee ?? 0);
        $tax = (float) ($row->total_tax_amount ?? 0);

        if (($owners['extra_fee'] ?? 'admin') === 'admin') {
            $adminDue += $extraFee;
        } elseif (($owners['extra_fee'] ?? 'admin') === 'provider') {
            $providerDue += $extraFee;
        }

        if (($owners['tax'] ?? 'provider') === 'admin') {
            $adminDue += $tax;
        } elseif (($owners['tax'] ?? 'provider') === 'provider') {
            $providerDue += $tax;
        }

        $share = self::bookingDueShare($provider, $row);

        // Admin ka hissa 0 se neeche nahi ja sakta. Agar admin ka net discount ke
        // baad negative aa gaya to usko 0 par clamp karo aur bacha hua (shortfall)
        // provider ke hisse me adjust kar do — isse admin_due + provider_due == due
        // exactly rehta hai aur serviceman ki total wapasi (due) nahi badalti.
        $adminDue = round(max($adminDue, 0), 2);
        $providerDue = round($share['due'] - $adminDue, 2);

        return [
            'due' => $share['due'],
            'admin_due' => $adminDue,
            'provider_due' => $providerDue,
            'serviceman_earning' => $share['serviceman_earning'],
        ];
    }

    /**
     * Provider ke saare completed cash bookings ki kul "due" (jo serviceman
     * wapas dega) serviceman-wise grouped. Charge-owner setting ke hisab se.
     *
     * @return Collection  serviceman_id => due (float)
     */
    public static function dueMap(string $providerId, ?string $from = null, ?string $to = null): Collection
    {
        $provider = DB::table('providers')->where('id', $providerId)->first();
        $rows = self::cashBookingRows($providerId, null, $from, $to);

        return $rows
            ->groupBy('serviceman_id')
            ->map(function ($group) use ($provider) {
                return round($group->sum(fn($row) => self::bookingDueShare($provider, $row)['due']), 2);
            });
    }

    /**
     * Provider ke saare completed cash bookings par serviceman ki kul kamai
     * serviceman-wise grouped (charge-owner setting lagakar).
     *
     * @return Collection  serviceman_id => earning (float)
     */
    public static function servicemanEarningMap(string $providerId, ?string $from = null, ?string $to = null): Collection
    {
        $provider = DB::table('providers')->where('id', $providerId)->first();
        $rows = self::cashBookingRows($providerId, null, $from, $to);

        return $rows
            ->groupBy('serviceman_id')
            ->map(function ($group) use ($provider) {
                return round($group->sum(fn($row) => self::bookingDueShare($provider, $row)['serviceman_earning']), 2);
            });
    }

    /**
     * Serviceman jo paisa provider ko wapas deta hai, uska owner-wise split —
     * kitna admin ka aur kitna provider ka apna. serviceman-wise grouped.
     *
     * Serviceman customer se pura cash leta hai aur usme se (admin_commission +
     * provider_commission + routed extra charges) provider ko wapas deta hai.
     * Usme admin aur provider dono ka hissa mix hota hai — isliye alag-alag
     * dikhana zaroori hai.
     *
     * @return Collection  serviceman_id => array{admin_due: float, provider_due: float, total_return: float}
     */
    public static function servicemanDueSplitMap(string $providerId, ?string $from = null, ?string $to = null): Collection
    {
        $provider = DB::table('providers')->where('id', $providerId)->first();
        $rows = self::cashBookingRows($providerId, null, $from, $to);

        return $rows
            ->groupBy('serviceman_id')
            ->map(function ($group) use ($provider) {
                $admin = 0.0;
                $prov = 0.0;
                foreach ($group as $row) {
                    $breakdown = self::bookingDueBreakdown($provider, $row);
                    $admin += (float) $breakdown['admin_due'];
                    $prov += (float) $breakdown['provider_due'];
                }
                return [
                    'admin_due' => round($admin, 2),
                    'provider_due' => round($prov, 2),
                    'total_return' => round($admin + $prov, 2),
                ];
            });
    }

    /**
     * Provider ne ab tak apne servicemen se jo cash recover kiya.
     *
     * @return Collection  serviceman_id => collected (float)
     */
    public static function collectedMap(string $providerId, ?string $from = null, ?string $to = null): Collection
    {
        return DB::table('serviceman_cash_collections')
            ->where('provider_id', $providerId)
            ->when($from, fn($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn($q) => $q->whereDate('created_at', '<=', $to))
            ->groupBy('serviceman_id')
            ->select('serviceman_id', DB::raw('SUM(amount) as collected'))
            ->pluck('collected', 'serviceman_id');
    }

    /**
     * Allocate each cash receipt to the serviceman's oldest completed cash
     * booking first. Provider app booking history uses this to show exactly
     * which receipt reduced each booking balance.
     *
     * @return array<string, array<int, array{id: string, amount: float, note: ?string, created_at: string}>>
     */
    public static function servicemanPaymentAllocations(string $providerId, string $servicemanId): array
    {
        $provider = DB::table('providers')->where('id', $providerId)->first();
        if (!$provider) {
            return [];
        }

        $bookingRows = self::cashBookingRows($providerId, $servicemanId)->values();
        if ($bookingRows->isEmpty()) {
            return [];
        }

        $remainingByBooking = [];
        foreach ($bookingRows as $row) {
            $remainingByBooking[] = self::bookingDueShare($provider, $row)['due'];
        }

        $receipts = DB::table('serviceman_cash_collections')
            ->where('provider_id', $providerId)
            ->where('serviceman_id', $servicemanId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'amount', 'note', 'created_at']);

        $allocations = [];
        $bookingIndex = 0;
        foreach ($receipts as $receipt) {
            $left = round((float) $receipt->amount, 2);

            while ($left > 0.009 && $bookingIndex < $bookingRows->count()) {
                if ($remainingByBooking[$bookingIndex] <= 0.009) {
                    $bookingIndex++;
                    continue;
                }

                $amount = round(min($left, $remainingByBooking[$bookingIndex]), 2);
                $bookingId = (string) $bookingRows[$bookingIndex]->booking_id;
                $allocations[$bookingId][] = [
                    'id' => (string) $receipt->id,
                    'amount' => $amount,
                    'note' => $receipt->note,
                    'created_at' => (string) $receipt->created_at,
                ];

                $left = round($left - $amount, 2);
                $remainingByBooking[$bookingIndex] = round($remainingByBooking[$bookingIndex] - $amount, 2);
                if ($remainingByBooking[$bookingIndex] <= 0.009) {
                    $bookingIndex++;
                }
            }
        }

        return $allocations;
    }

    /**
     * Provider ke saare servicemen ki booking counts (cash + online dono).
     *
     * @return Collection  serviceman_id => object {total, completed, canceled, ongoing}
     */
    public static function bookingStatsMap(string $providerId): Collection
    {
        $rows = DB::table('bookings')
            ->where('provider_id', $providerId)
            ->whereNotNull('serviceman_id')
            ->groupBy('serviceman_id')
            ->select(
                'serviceman_id',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN booking_status = 'completed' THEN 1 ELSE 0 END) as completed"),
                DB::raw("SUM(CASE WHEN booking_status = 'canceled' THEN 1 ELSE 0 END) as canceled"),
                DB::raw("SUM(CASE WHEN booking_status = 'ongoing' THEN 1 ELSE 0 END) as ongoing")
            )
            ->get();

        return $rows->keyBy('serviceman_id');
    }

    /**
     * FIFO se sabse purani "unsettled" commission ki date nikalo.
     * items ascending order me hone chahiye.
     *
     * @param  array<int, array{date: Carbon, amount: float}>  $items
     */
    public static function oldestUnsettledDate(array $items, float $settled): ?Carbon
    {
        $remaining = $settled;

        foreach ($items as $item) {
            $amount = (float) $item['amount'];
            if ($amount <= 0) {
                continue;
            }

            if ($remaining >= $amount) {
                $remaining -= $amount;
                continue;
            }

            // Ye booking pura settle nahi hui -> yahi sabse purani pending hai
            return $item['date'];
        }

        return null;
    }

    /**
     * Kisi ek serviceman ki commission entries (booking-wise) ascending date order me.
     * Har entry = us booking ki due (charge-owner setting lagakar).
     *
     * @return Collection<int, object>
     */
    public static function servicemanCommissionEntries(string $providerId, string $servicemanId, ?string $from = null, ?string $to = null): Collection
    {
        $provider = DB::table('providers')->where('id', $providerId)->first();

        return self::cashBookingRows($providerId, $servicemanId, $from, $to)
            ->map(function ($row) use ($provider) {
                $share = self::bookingDueShare($provider, $row);
                $breakdown = self::bookingDueBreakdown($provider, $row);
                return (object) [
                    'booking_id' => $row->booking_id,
                    'created_at' => $row->created_at,
                    'amount' => $share['due'],
                    'admin_due' => $breakdown['admin_due'],
                    'provider_due' => $breakdown['provider_due'],
                    'serviceman_earning' => $share['serviceman_earning'],
                ];
            })
            ->values();
    }

    /**
     * Ek serviceman ka poora pending snapshot (date range optional).
     *
     * @return array
     */
    public static function servicemanSnapshot(string $providerId, string $servicemanId, ?string $from = null, ?string $to = null): array
    {
        $due = (float) (self::dueMap($providerId, $from, $to)[$servicemanId] ?? 0);
        $collected = (float) (self::collectedMap($providerId, $from, $to)[$servicemanId] ?? 0);
        $pending = round(max($due - $collected, 0), 2);
        $earning = (float) (self::servicemanEarningMap($providerId, $from, $to)[$servicemanId] ?? 0);
        $split = self::servicemanDueSplitMap($providerId, $from, $to)[$servicemanId]
            ?? ['admin_due' => 0.0, 'provider_due' => 0.0, 'total_return' => 0.0];

        $entries = self::servicemanCommissionEntries($providerId, $servicemanId, $from, $to);
        $items = $entries->map(fn($e) => [
            'date' => Carbon::parse($e->created_at),
            'amount' => (float) $e->amount,
        ])->all();

        $oldestAt = self::oldestUnsettledDate($items, $collected);
        $overdueDays = $oldestAt ? (int) $oldestAt->diffInDays(Carbon::now()) : 0;
        $threshold = self::overdueDaysThreshold();

        return [
            'due' => round($due, 2),
            'admin_due' => round((float) $split['admin_due'], 2),
            'provider_due' => round((float) $split['provider_due'], 2),
            'total_return' => round((float) $split['total_return'], 2),
            'collected' => round($collected, 2),
            'pending' => $pending,
            'earning' => round($earning, 2),
            'oldest_pending_at' => $oldestAt,
            'overdue_days' => $overdueDays,
            'is_overdue' => $oldestAt !== null && $overdueDays >= $threshold,
            'threshold' => $threshold,
        ];
    }

    /**
     * Admin side: provider par kitne din se pending pada hua hai.
     * FIFO: payable_commission credits vs kul paid_commission (collect).
     */
    public static function providerPendingSince(string $providerId): ?Carbon
    {
        $providerUserId = DB::table('providers')->where('id', $providerId)->value('user_id');
        if (!$providerUserId) {
            return null;
        }

        $entries = DB::table('transactions')
            ->where('from_user_id', $providerUserId)
            ->whereIn('trx_type', ['payable_commission', 'payable_extra_fee', 'payable_tax'])
            ->orderBy('created_at')
            ->select('created_at', 'credit as amount')
            ->get();

        $settled = (float) DB::table('transactions')
            ->where('from_user_id', $providerUserId)
            ->where('trx_type', 'paid_commission')
            ->sum('debit');

        $items = $entries->map(fn($e) => [
            'date' => Carbon::parse($e->created_at),
            'amount' => (float) $e->amount,
        ])->all();

        return self::oldestUnsettledDate($items, $settled);
    }

    /**
     * Provider ke servicemen ki list + pending breakdown (paginated).
     *
     * @return array{total:int, last_page:int, data:array}
     */
    public static function servicemanPendingList(
        string $providerId,
        ?string $from = null,
        ?string $to = null,
        string $search = '',
        int $limit = 10,
        int $offset = 1,
        ?string $status = null
    ): array {
        $base = DB::table('servicemen as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.provider_id', $providerId)
            ->where('u.user_type', 'provider-serviceman')
            ->whereNull('s.deleted_at')
            ->when($search !== '', function ($q) use ($search) {
                $keys = explode(' ', $search);
                $q->where(function ($sub) use ($keys) {
                    foreach ($keys as $key) {
                        $sub->orWhere('u.first_name', 'LIKE', '%' . $key . '%')
                            ->orWhere('u.last_name', 'LIKE', '%' . $key . '%')
                            ->orWhere('u.phone', 'LIKE', '%' . $key . '%')
                            ->orWhere('u.email', 'LIKE', '%' . $key . '%');
                    }
                });
            })
            ->when($status !== null && $status !== 'all', function ($q) use ($status) {
                $q->where('u.is_active', $status === 'active' ? 1 : 0);
            });

        $total = (clone $base)->count();

        $rows = $base
            ->orderBy('u.first_name')
            ->offset(max($offset - 1, 0) * $limit)
            ->limit($limit)
            ->select(
                's.id as serviceman_id',
                's.created_at as joined_at',
                'u.first_name',
                'u.last_name',
                'u.phone',
                'u.email',
                'u.profile_image',
                'u.is_active'
            )
            ->get();

        $due = self::dueMap($providerId, $from, $to);
        $collected = self::collectedMap($providerId, $from, $to);
        $earnings = self::servicemanEarningMap($providerId, $from, $to);
        $stats = self::bookingStatsMap($providerId);
        $threshold = self::overdueDaysThreshold();

        $data = $rows->map(function ($row) use ($providerId, $from, $to, $due, $collected, $earnings, $stats, $threshold) {
            $entries = self::servicemanCommissionEntries($providerId, $row->serviceman_id, $from, $to);
            $collectedAmount = (float) ($collected[$row->serviceman_id] ?? 0);
            $dueAmount = (float) ($due[$row->serviceman_id] ?? 0);
            $earningAmount = (float) ($earnings[$row->serviceman_id] ?? 0);

            $items = $entries->map(fn($e) => [
                'date' => Carbon::parse($e->created_at),
                'amount' => (float) $e->amount,
            ])->all();

            $oldestAt = self::oldestUnsettledDate($items, $collectedAmount);
            $overdueDays = $oldestAt ? (int) $oldestAt->diffInDays(Carbon::now()) : 0;
            $stat = $stats[$row->serviceman_id] ?? null;
            $adminDueAmount = round((float) $entries->sum('admin_due'), 2);
            $providerDueAmount = round((float) $entries->sum('provider_due'), 2);

            return [
                'serviceman_id' => $row->serviceman_id,
                'name' => trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')),
                'first_name' => $row->first_name,
                'last_name' => $row->last_name,
                'phone' => $row->phone,
                'email' => $row->email,
                'profile_image' => $row->profile_image,
                'profile_image_full_path' => $row->profile_image
                    ? getSingleImageFullPath(imagePath: 'serviceman/profile/' . $row->profile_image, s3Storage: null, defaultPath: null)
                    : null,
                'is_active' => (int) $row->is_active,
                'joined_at' => $row->joined_at,
                'total_bookings' => (int) ($stat->total ?? 0),
                'completed_bookings' => (int) ($stat->completed ?? 0),
                'canceled_bookings' => (int) ($stat->canceled ?? 0),
                'ongoing_bookings' => (int) ($stat->ongoing ?? 0),
                'due_amount' => round($dueAmount, 2),
                'admin_due' => $adminDueAmount,
                'provider_due' => $providerDueAmount,
                'collected_amount' => round($collectedAmount, 2),
                'pending_amount' => round(max($dueAmount - $collectedAmount, 0), 2),
                'earning_amount' => round($earningAmount, 2),
                'oldest_pending_at' => $oldestAt?->toDateTimeString(),
                'overdue_days' => $overdueDays,
                'is_overdue' => $oldestAt !== null && $overdueDays >= $threshold,
            ];
        })->values()->all();

        return [
            'total' => $total,
            'last_page' => $limit > 0 ? (int) ceil($total / $limit) : 1,
            'data' => $data,
        ];
    }
}
