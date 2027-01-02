<?php

namespace Modules\ProviderManagement\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\TransactionModule\Entities\Account;
use Modules\TransactionModule\Entities\Transaction;
use Modules\UserManagement\Entities\User;
use Modules\ZoneManagement\Entities\Zone;

/**
 * Zone lead subscription ka poora business logic.
 *
 * Jab kisi zone me "provider booking leads" ON hota hai, us zone ke provider
 * leads receive karte hain (booking seedha unhe assign hoti hai). Us privilege
 * ke badle provider admin ko do tarah se pay karta hai:
 *
 *  1. fixed      -> ek fix subscription amount, ek duration (1/6/12 mahine) ke
 *                   liye. Admin ye bhi tay karta hai ki provider ke kitne active
 *                   servicemen ho sakte hain (team size limit).
 *  2. commission -> har completed lead booking par admin ka ek % share. Duration
 *                   ke andar jitni lead bookings complete hui, unka total admin
 *                   ka accrued share banta hai.
 *
 * Duration (starts_on .. ends_on) hi "period" hai. Jab period khatam hota hai,
 * admin next period shuru karta hai (renew) aur us period ka due collect karta
 * hai. Collect karte waqt payment `zone_provider_lead_plan_payments` me record
 * hoti hai aur admin ledger (`accounts` + `transactions`) me entry banti hai —
 * isliye ye amount admin ke pending-collection flow ke saath consistent rehta
 * hai aur provider ko bhi dikhta hai ki kitna dena hai.
 */
class ZoneLeadPlan
{
    public const MODE_FIXED = 'fixed';
    public const MODE_COMMISSION = 'commission';

    /** Kya is zone me booking leads enable hain. */
    public static function enabledForZone(?string $zoneId): bool
    {
        return $zoneId !== null && (bool) Zone::whereKey($zoneId)->value('booking_leads_enabled');
    }

    /** (provider, zone) ka plan row (ya null). */
    public static function record(string $providerId, string $zoneId): ?object
    {
        return DB::table('zone_provider_lead_plans')
            ->where('provider_id', $providerId)->where('zone_id', $zoneId)->first();
    }

    /** Provider ke active servicemen ki ginti (team size). */
    public static function servicemanCount(string $providerId): int
    {
        return (int) DB::table('servicemen as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.provider_id', $providerId)
            ->where('u.is_active', 1)
            ->count();
    }

    /** Billing mode ka human readable label. */
    public static function modeLabel(string $billingMode): string
    {
        return $billingMode === self::MODE_COMMISSION
            ? translate('Admin share per completed booking')
            : translate('Fixed subscription amount');
    }

    /**
     * Provider ka poora lead-plan snapshot — chahe plan na ho tab bhi null.
     * (Pending collection ke liye convenience wrapper.)
     */
    public static function forProvider(string $providerId): ?array
    {
        $provider = DB::table('providers')->where('id', $providerId)->first();
        if (!$provider || empty($provider->zone_id)) {
            return null;
        }
        if (!self::enabledForZone($provider->zone_id)) {
            return null;
        }
        if (!self::record($providerId, $provider->zone_id)) {
            return null;
        }

        return self::status($providerId, $provider->zone_id);
    }

    /**
     * Plan ka current status + due/accrued/collected breakdown.
     *
     * @return array<string, mixed>
     */
    public static function status(string $providerId, string $zoneId): array
    {
        $plan = self::record($providerId, $zoneId);
        $status = 'not_configured';
        $count = self::servicemanCount($providerId);
        if ($plan) {
            $today = Carbon::today()->toDateString();
            $status = match (true) {
                !$plan->is_active => 'disabled',
                $today < $plan->starts_on => 'upcoming',
                $today > $plan->ends_on => 'expired',
                $count > $plan->service_limit => 'over_limit',
                default => 'active',
            };
        }

        $billingMode = $plan->billing_mode ?? self::MODE_FIXED;
        $accrued = 0.0;
        $leadBookingCount = 0;

        if ($plan) {
            if ($billingMode === self::MODE_COMMISSION) {
                // Completed lead bookings par admin ka recorded share (booking
                // complete hone par snapshot banta hai — sirf period ke andar).
                $regular = DB::table('bookings')
                    ->where('provider_id', $providerId)->where('zone_id', $zoneId)
                    ->where('is_zone_lead', 1)->where('booking_status', 'completed')
                    ->whereNotNull('lead_admin_commission_amount')
                    ->selectRaw('COALESCE(SUM(lead_admin_commission_amount), 0) as total, COUNT(*) as cnt')
                    ->first();

                $repeat = DB::table('booking_repeats as br')
                    ->join('bookings as b', 'b.id', '=', 'br.booking_id')
                    ->where('br.provider_id', $providerId)->where('b.zone_id', $zoneId)
                    ->where('b.is_zone_lead', 1)->where('br.booking_status', 'completed')
                    ->whereNotNull('br.lead_admin_commission_amount')
                    ->selectRaw('COALESCE(SUM(br.lead_admin_commission_amount), 0) as total, COUNT(*) as cnt')
                    ->first();

                $accrued = round((float) ($regular->total ?? 0) + (float) ($repeat->total ?? 0), 2);
                $leadBookingCount = (int) ($regular->cnt ?? 0) + (int) ($repeat->cnt ?? 0);
            }
        }

        $collected = 0.0;
        if ($plan) {
            $payments = DB::table('zone_provider_lead_plan_payments')
                ->where('provider_id', $providerId)->where('zone_id', $zoneId);
            if ($billingMode !== self::MODE_COMMISSION) {
                // Fixed: sirf current period ke payments count hote hain, taaki
                // renew hone par naya period fresh due dikhaye.
                $payments->where('period_start', $plan->starts_on)->where('period_end', $plan->ends_on);
            }
            $collected = round((float) $payments->sum('amount'), 2);
        }

        $expected = $billingMode === self::MODE_COMMISSION
            ? $accrued
            : (float) ($plan->price ?? 0);

        $periodLabel = $plan
            ? Carbon::parse($plan->starts_on)->format('d M, Y') . ' – ' . Carbon::parse($plan->ends_on)->format('d M, Y')
            : null;
        $zoneName = $plan ? (Zone::whereKey($zoneId)->value('name') ?: '-') : '-';

        return [
            'status' => $status,
            'billing_mode' => $billingMode,
            'mode_label' => self::modeLabel($billingMode),
            'commission_percent' => $plan?->commission_percent === null ? null : (float) $plan->commission_percent,
            'amount_due' => max(0, round($expected - $collected, 2)),
            'amount_accrued' => $accrued,
            'amount_expected' => round($expected, 2),
            'amount_collected' => $collected,
            'lead_bookings_count' => $leadBookingCount,
            'price' => $plan ? (string) $plan->price : null,
            'duration_months' => $plan ? (int) $plan->duration_months : null,
            'starts_on' => $plan->starts_on ?? null,
            'ends_on' => $plan->ends_on ?? null,
            'period_label' => $periodLabel,
            'due_since' => $plan->ends_on ?? null,
            'serviceman_limit' => $plan ? (int) $plan->service_limit : null,
            'serviceman_count' => $count,
            'zone_id' => $zoneId,
            'zone_name' => $zoneName,
            'is_active' => $plan ? (bool) $plan->is_active : false,
            'reason' => $plan ? self::reason($billingMode, $plan, $leadBookingCount, $zoneName, $periodLabel) : null,
        ];
    }

    /**
     * Admin ke liye short explanation — "ye payment kis liye le rahe hain".
     */
    private static function reason(string $billingMode, object $plan, int $leadBookingCount, string $zoneName, ?string $periodLabel): string
    {
        if ($billingMode === self::MODE_COMMISSION) {
            return translate('Admin share per completed booking')
                . ' (' . rtrim(rtrim(number_format((float) $plan->commission_percent, 2), '0'), '.') . '%)'
                . ' · ' . $leadBookingCount . ' ' . translate('completed lead bookings')
                . ' · ' . $zoneName . ' · ' . $periodLabel;
        }

        return translate('Fixed subscription amount')
            . ' · ' . $zoneName . ' · ' . $periodLabel
            . ' · ' . translate('Max') . ' ' . (int) $plan->service_limit . ' ' . translate('active servicemen');
    }

    /**
     * Admin provider se zone lead subscription ka pending amount record karta hai.
     *
     * - Payment row `zone_provider_lead_plan_payments` me (current period ke
     *   against) jaati hai.
     * - Admin ledger me `zone_lead_subscription` trx se income record hoti hai
     *   (accounts.received_balance badhta hai).
     *
     * @return array fresh status snapshot
     *
     * @throws \DomainException jab plan na ho ya amount due se zyada ho
     */
    public static function collect(string $providerId, string $zoneId, float $amount, ?string $note = null, ?string $collectedBy = null): array
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new \DomainException(translate('Amount is required and must be greater than 0'));
        }

        $plan = self::record($providerId, $zoneId);
        if (!$plan) {
            throw new \DomainException(translate('Configure the zone lead subscription before collecting a payment'));
        }

        $status = self::status($providerId, $zoneId);
        if ($amount > (float) $status['amount_due'] + 0.009) {
            throw new \DomainException(translate('Payment amount cannot exceed the current amount due'));
        }

        DB::transaction(function () use ($providerId, $zoneId, $amount, $note, $collectedBy, $plan) {
            DB::table('zone_provider_lead_plan_payments')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'provider_id' => $providerId,
                'zone_id' => $zoneId,
                'period_start' => $plan->starts_on,
                'period_end' => $plan->ends_on,
                'amount' => $amount,
                'collected_by' => $collectedBy,
                'note' => $note,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Admin ledger: provider -> admin subscription income.
            $adminId = User::where('user_type', ADMIN_USER_TYPES[0])->value('id');
            $providerUserId = DB::table('providers')->where('id', $providerId)->value('user_id');
            if ($adminId) {
                $adminAccount = Account::where('user_id', $adminId)->lockForUpdate()->first();
                if ($adminAccount) {
                    $adminAccount->received_balance = (float) $adminAccount->received_balance + $amount;
                    $adminAccount->save();

                    Transaction::create([
                        'ref_trx_id' => null,
                        'booking_id' => null,
                        'trx_type' => TRX_TYPE['zone_lead_subscription'],
                        'debit' => $amount,
                        'credit' => 0,
                        'balance' => $adminAccount->received_balance,
                        'from_user_id' => $providerUserId,
                        'to_user_id' => $adminId,
                        'from_user_account' => null,
                        'to_user_account' => ACCOUNT_STATES[1]['value'],
                        'reference_note' => rtrim(($status['mode_label'] ?? '') . ' · ' . ($status['period_label'] ?? '') . ($note ? ' · ' . $note : ''), ' ·'),
                    ]);
                }
            }
        });

        return self::status($providerId, $zoneId);
    }
}
