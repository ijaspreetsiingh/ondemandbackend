<?php

namespace Modules\ServiceManagement\Support;

use Modules\ProviderManagement\Entities\Provider;

class MarketplaceServiceVisibility
{
    public static function forProvider(Provider $provider): \Closure
    {
        return function ($query) use ($provider) {
            $query->withoutGlobalScope('provider_service_visibility')
                ->where(function ($visibility) use ($provider) {
                    $visibility->where(function ($shared) use ($provider) {
                        $shared->whereNull('services.provider_id')
                            ->where(function ($exclusive) use ($provider) {
                                $exclusive->where('services.is_single_provider', 0)
                                    ->orWhereNull('services.single_provider_id')
                                    ->orWhere('services.single_provider_id', $provider->id);
                            })
                            ->whereNotExists(function ($copies) use ($provider) {
                                $copies->selectRaw('1')->from('services as copies')
                                    ->whereColumn('copies.parent_service_id', 'services.id')
                                    ->where('copies.provider_id', $provider->id)
                                    ->where('copies.zone_id', $provider->zone_id)
                                    ->where('copies.approval_status', 'approved')
                                    ->whereNull('copies.deleted_at');
                            });
                    })->orWhere(function ($owned) use ($provider) {
                        $owned->where('services.provider_id', $provider->id)
                            ->where('services.zone_id', $provider->zone_id)
                            ->where('services.approval_status', 'approved');
                    });
                });
        };
    }
}
