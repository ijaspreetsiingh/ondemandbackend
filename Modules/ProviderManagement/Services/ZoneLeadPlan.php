<?php

namespace Modules\ProviderManagement\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\ProviderManagement\Entities\SubscribedService;
use Modules\ServiceManagement\Entities\Service;
use Modules\ZoneManagement\Entities\Zone;

class ZoneLeadPlan
{
    public static function enabledForZone(?string $zoneId): bool
    {
        return $zoneId !== null && (bool) Zone::whereKey($zoneId)->value('booking_leads_enabled');
    }

    public static function record(string $providerId, string $zoneId): ?object
    {
        return DB::table('zone_provider_lead_plans')
            ->where('provider_id', $providerId)->where('zone_id', $zoneId)->first();
    }

    public static function servicemanCount(string $providerId): int
    {
        return (int) DB::table('servicemen as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.provider_id', $providerId)
            ->where('u.is_active', 1)
            ->count();
    }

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
        $billingMode = $plan->billing_mode ?? 'fixed';
        $accrued = 0.0;
        $collected = 0.0;
        if ($plan) {
            if ($billingMode === 'commission') {
                $regularAccrued = (float) DB::table('bookings')
                    ->where('provider_id', $providerId)->where('zone_id', $zoneId)
                    ->where('is_zone_lead', 1)->where('booking_status', 'completed')
                    ->whereNotNull('lead_admin_commission_amount')->sum('lead_admin_commission_amount');
                $repeatAccrued = (float) DB::table('booking_repeats as br')
                    ->join('bookings as b', 'b.id', '=', 'br.booking_id')
                    ->where('br.provider_id', $providerId)->where('b.zone_id', $zoneId)
                    ->where('b.is_zone_lead', 1)->where('br.booking_status', 'completed')
                    ->whereNotNull('br.lead_admin_commission_amount')
                    ->sum('br.lead_admin_commission_amount');
                $accrued = round($regularAccrued + $repeatAccrued, 2);
            }
            $payments = DB::table('zone_provider_lead_plan_payments')
                ->where('provider_id', $providerId)->where('zone_id', $zoneId);
            if ($billingMode !== 'commission') {
                $payments->where('period_start', $plan->starts_on)->where('period_end', $plan->ends_on);
            }
            $collected = round((float) $payments->sum('amount'), 2);
        }
        return [
            'status' => $status,
            'billing_mode' => $billingMode,
            'commission_percent' => $plan?->commission_percent === null ? null : (float) $plan->commission_percent,
            'amount_due' => max(0, round(($billingMode === 'commission' ? $accrued : (float) ($plan?->price ?? 0)) - $collected, 2)),
            'amount_accrued' => $accrued,
            'amount_collected' => $collected,
            'price' => $plan ? (string) $plan->price : null,
            'duration_months' => $plan ? (int) $plan->duration_months : null,
            'starts_on' => $plan->starts_on ?? null,
            'ends_on' => $plan->ends_on ?? null,
            'serviceman_limit' => $plan ? (int) $plan->service_limit : null,
            'serviceman_count' => $count,
        ];
    }
}
