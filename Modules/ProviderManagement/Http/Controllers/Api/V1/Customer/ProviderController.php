<?php

namespace Modules\ProviderManagement\Http\Controllers\Api\V1\Customer;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\BookingModule\Entities\Booking;
use Modules\CategoryManagement\Entities\Category;
use Modules\ProviderManagement\Entities\FavoriteProvider;
use Modules\ProviderManagement\Entities\Provider;
use Modules\ProviderManagement\Entities\SubscribedService;
use Modules\ReviewModule\Entities\Review;
use Modules\ServiceManagement\Entities\FavoriteService;
use Modules\ServiceManagement\Entities\Service;
use Modules\ServiceManagement\Entities\Variation;
use Modules\ZoneManagement\Entities\Zone;

class ProviderController extends Controller
{
    private Provider $provider;
    private Category $category;
    private SubscribedService $subscribed_service;
    private Booking $booking;

    private Service $service;
    private Variation $variation;
    private FavoriteProvider $favoriteProvider;
    private FavoriteService $favoriteService;

    public function __construct(Provider $provider, Review $review, Category $category, SubscribedService $subscribed_service, Booking $booking, Service $service, Variation $variation, FavoriteProvider $favoriteProvider, FavoriteService $favoriteService, Request $request)
    {
        $this->provider = $provider;
        $this->category = $category;
        $this->subscribed_service = $subscribed_service;
        $this->booking = $booking;
        $this->service = $service;
        $this->variation = $variation;
        $this->favoriteProvider = $favoriteProvider;
        $this->favoriteService = $favoriteService;
        $this->review = $review;

        $this->is_customer_logged_in = (bool)auth('api')->user();
        $this->customer_user_id = $this->is_customer_logged_in ? auth('api')->user()->id : $request['guest_id'];
    }

    /**
     * Display a listing of the resource.
     * @param Request $request
     * @return JsonResponse
     */
    public function getProviderList(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric|min:1|max:200',
            'offset' => 'required|numeric|min:1|max:100000',
            'sort_by' => 'in:asc,desc,default,popular',
            'service_availability' => 'in:0,1',
            'category_ids' => 'array',
            'category_ids.*' => 'exists:categories,id',
            'rating' => '',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json(response_formatter(DEFAULT_400, null, error_processor($validator)), 400);
        }

        $searchLat = $request['latitude'] ?? $request['lat'] ?? null;
        $searchLng = $request['longitude'] ?? $request['lng'] ?? null;
        $hasGeoLocation = $searchLat !== null && $searchLng !== null && $searchLat !== '' && $searchLng !== '';

        // Zone hi serviceability ka base hai: provider usi zone ka dikhega jisme wo
        // assigned hai. Customer ki location sirf nearest-first sorting ke liye use hoti hai.
        $zoneId = Config::get('zone_id');

        // Base query with zone filter applied first
        $providersQuery = $this->provider->with([
            'owner',
            'storage',
            'subscribed_services.sub_category' => function ($query) {
                $query->withoutGlobalScopes();
            },
            'subscribed_services.sub_category.translations',
            'subscribed_services.sub_category.storage',
        ])
            ->when(!empty($zoneId), function ($query) use ($zoneId) {
                $query->where('zone_id', $zoneId);
            })
            ->ofStatus(1)
            ->when(business_config('suspend_on_exceed_cash_limit_provider', 'provider_config')->live_values, function ($query) {
                $query->where('is_suspended', 0);
            });

        // Get zone-filtered provider IDs (much fewer than all providers)
        $zoneFilteredProviderIds = $providersQuery->pluck('id')->values()->all();

        // Eligibility check sirf zone ke andar ke providers par (performance ke liye)
        $eligibleProviderIds = [];
        foreach ($zoneFilteredProviderIds as $providerId) {
            $provider = $this->provider->find($providerId);
            if ($provider && nextBookingEligibility($providerId, $provider)) {
                $eligibleProviderIds[] = $providerId;
            }
        }

        // Apply eligible filter on top of zone-filtered query
        $providersQuery->whereIn('id', $eligibleProviderIds)
            ->ofStatus(1)
            ->withCount(['bookings as total_service_served' => function ($query) {
                $query->where('booking_status', 'completed');
            }, 'subscribed_services'])
            ->withCount(['subscribed_services as matching_category_subcategory_count' => function ($query) use ($request, $zoneId) {
                if (!empty($zoneId)) {
                    $query->where('zone_id', $zoneId);
                }
                $query->where('is_subscribed', 1)
                    ->when($request->filled('category_ids'), function ($assignmentQuery) use ($request) {
                        $assignmentQuery->whereIn('category_id', (array) $request->input('category_ids'));
                    });
            }])
            ->when($request->has('category_ids'), function ($query) use ($request) {
                $query->whereHas('subscribed_services', function ($query) use ($request) {
                    $zoneId = Config::get('zone_id');
                    if (!empty($zoneId)) {
                        $query->where('zone_id', $zoneId);
                    }
                    if ($request->has('category_ids')) $query->whereIn('category_id', (array) $request['category_ids']);
                    $query->where('is_subscribed', 1);
                });
            })
            ->when($request->has('rating'), function ($query) use ($request) {
                $query->where('avg_rating', '>=', $request['rating']);
            })
            ->when($request->has('service_availability'), function ($query) use ($request) {
                $query->where('service_availability', $request['service_availability']);
            })
            ->when($request->has('sort_by'), function ($query) use ($request) {
                if ($request['sort_by'] == 'asc' || $request['sort_by'] == 'desc') {
                    $query->orderBy('company_name', $request['sort_by']);
                } elseif ($request['sort_by'] == 'popular') {
                    $query->orderBy('avg_rating', 'desc');
                }
            })
            ->when(!$request->has('sort_by') || $request['sort_by'] === 'default', function ($query) {
                $query->latest();
            })
            ->when(business_config('suspend_on_exceed_cash_limit_provider', 'provider_config')->live_values, function ($query) {
                $query->where('is_suspended', 0);
            });

        if ($hasGeoLocation) {
            $providers = $providersQuery->get();
            $providers = $this->sortByDistanceWithinRadius($providers, (float) $searchLat, (float) $searchLng);

            $page = max(1, (int) $request['offset']);
            $providers = new \Illuminate\Pagination\LengthAwarePaginator(
                $providers->forPage($page, (int) $request['limit'])->values(),
                $providers->count(),
                (int) $request['limit'],
                $page,
                ['path' => '']
            );
        } else {
            $providers = $providersQuery->paginate($request['limit'], ['*'], 'page', $request['offset'])->withPath('');
        }

        // N+1 fix: ek query me saare favourites (pehle har provider ke liye alag query)
        $favoriteIds = $this->favoriteProvider
            ->where('customer_user_id', $this->customer_user_id)
            ->whereIn('provider_id', $providers->pluck('id'))
            ->pluck('provider_id')
            ->flip();

        foreach ($providers as $provider) {
            $provider['is_favorite'] = $favoriteIds->has($provider->id) ? 1 : 0;
        }

        return response()->json(response_formatter(DEFAULT_200, $providers), 200);

    }

    /**
     * Display a listing of the resource.
     * @param Request $request
     * @return JsonResponse
     */
    public function getProviderDetails(Request $request): \Illuminate\Http\JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric|min:1|max:200',
            'offset' => 'required|numeric|min:1|max:100000',
        ]);

        if ($validator->fails()) {
            return response()->json(response_formatter(DEFAULT_400, null, error_processor($validator)), 400);
        }

        $provider = $this->provider->with('owner')->withCount(['bookings as total_service_served' => function($query) {
            $query->where('booking_status', 'completed');
        }, 'subscribed_services'])->find($request['id']);

        if (!isset($provider)) return response()->json(response_formatter(DEFAULT_404), 404);

        $provider['is_favorite'] = $this->favoriteProvider
            ->where('customer_user_id', $this->customer_user_id)
            ->where('provider_id', $provider->id)
            ->exists() ? 1 : 0;

        $review = $this->review
            ->with('customer', 'reviewReply')
            ->where('provider_id', $provider->id)
            ->where('review_comment', '!=', null)
            ->ofStatus(1)
            ->latest()
            ->paginate($request['limit'], ['*'], 'page', $request['offset'])
            ->withPath('');

        $timeSchedule = provider_config('time_schedule', 'service_schedule', $provider['id'])?->live_values;
        $weekEnds = provider_config('weekends', 'service_schedule', $provider['id'])->live_values ?? '';
        $weekEnds = json_decode($weekEnds);
        $timeSchedule = json_decode($timeSchedule);

        $provider['time_schedule'] = $timeSchedule ?? null;
        $provider['weekends'] = $weekEnds ?? [];


        $provider['nextBookingEligibility'] = nextBookingEligibility($provider->id, $provider);
        $provider['scheduleBookingEligibility'] = scheduleBookingEligibility($provider->id, $provider);


        $limitStatus = provider_warning_amount_calculate($provider?->owner?->account->account_payable, $provider?->owner?->account->account_receivable);
        $provider['cash_limit_status'] = $limitStatus == false ? 'available' : $limitStatus;

        $subscribedSubCategoryIds = $this->subscribed_service
            ->ofStatus(1)
            ->where('provider_id', $provider->id)
            ->where('zone_id', $provider->zone_id)
            ->pluck('sub_category_id')
            ->toArray();

        // Resolve shared services and provider-owned copies for this provider.
        // The zone-wide visibility scope can otherwise hide a shared service
        // because a different provider has a copy in the same zone.
        $providerServices = \Modules\ServiceManagement\Support\MarketplaceServiceVisibility::forProvider($provider);

        $subCategories = $this->category->withoutGlobalScopes()
            ->with(['services' => function ($query) use ($providerServices) {
                $providerServices($query);
                $query->ofStatus(1)
                    ->where(function ($query) {
                        $query->whereDoesntHave('service_discount')
                            ->orWhereHas('service_discount');
                    })
                    ->where(function ($query) {
                        $query->whereDoesntHave('category.category_discount')
                            ->orWhereHas('category.category_discount');
                    })
                    ->with(['variations', 'service_discount', 'category.category_discount']);
            }])
            ->whereHas('services', function ($query) use ($providerServices) {
                $providerServices($query);
                $query->ofStatus(1);
            })
            ->whereIn('id', $subscribedSubCategoryIds)
            ->get();

        foreach ($subCategories as $item) {
            if ($item->services) {
                foreach ($item->services as $service) {
                    // Provider profile services are bookable in this provider's
                    // context, including shared platform service records.
                    $service->provider_id = $provider->id;
                    $service->provider_name = $provider->company_name;
                }
                $item->services = self::variationMapper($item->services);

                foreach ($item->services as $service) {
                    $service->is_favorite = $this->favoriteService
                        ->where('customer_user_id', $this->customer_user_id)
                        ->where('service_id', $service->id)
                        ->exists() ? 1 : 0;
                }
            }
        }

        $ratingGroupCount = DB::table('reviews')->where('provider_id', $provider->id)
            ->where('is_active', 1)
            ->select('review_rating', DB::raw('count(review_comment) as total_comment'), DB::raw('count(*) as total'))
            ->groupBy('review_rating')
            ->get();

        $totalRating = 0;
        $ratingCount = 0;
        $reviewCount = 0;

        foreach ($ratingGroupCount as $count) {
            $totalRating += round($count->review_rating * $count->total, 2);
            $ratingCount += $count->total;
            $reviewCount += $count->total_comment;
        }

        $ratingInfo = [
            'rating_count' => $ratingCount,
            'review_count' => $reviewCount,
            'average_rating' => round(divnum($totalRating, $ratingCount), 2),
            'rating_group_count' => $ratingGroupCount,
        ];

        return response()->json(response_formatter(DEFAULT_200, ['provider' => $provider, 'sub_categories' => $subCategories, 'reviews' => $review, 'rating' => $ratingInfo]), 200);
    }

    /**
     * Service offers for one subcategory in the selected zone.
     * Each service is returned with its actual provider context.
     */
    public function getMarketplaceOffers(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'sub_category_id' => 'required|string|exists:categories,id',
            'service_id' => 'nullable|string',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
        ]);
        $zoneId = Config::get('zone_id');
        if ($validator->fails() || !$zoneId || !Zone::query()->whereKey($zoneId)->exists()) {
            return response()->json(response_formatter(DEFAULT_400), 400);
        }

        $subCategoryId = $request->input('sub_category_id');
        $serviceFilterId = $request->input('service_id');
        $familyFilterId = null;
        if (!empty($serviceFilterId)) {
            $requestedService = $this->service->withoutGlobalScope('provider_service_visibility')
                ->select('id', 'parent_service_id')
                ->find($serviceFilterId);
            if ($requestedService) {
                $familyFilterId = $requestedService->parent_service_id ?: $requestedService->id;
            }
        }

        $searchLat = $request->input('latitude', $request->input('lat'));
        $searchLng = $request->input('longitude', $request->input('lng'));
        $hasGeoLocation = is_numeric($searchLat) && is_numeric($searchLng);

        $providers = $this->provider->ofStatus(1)->ofApproval(1)
            ->where('zone_id', $zoneId)
            ->where('service_availability', 1)
            ->when(business_config('suspend_on_exceed_cash_limit_provider', 'provider_config')->live_values, function ($query) {
                $query->where('is_suspended', 0);
            })
            ->withCount(['bookings as total_service_served' => function ($query) {
                $query->where('booking_status', 'completed');
            }])
            ->whereHas('subscribed_services', function ($query) use ($zoneId, $subCategoryId) {
                $query->where('zone_id', $zoneId)
                    ->where('sub_category_id', $subCategoryId)
                    ->where('is_subscribed', 1);
            })->get();

        $priceZoneIds = array_values(array_filter(array_unique([$zoneId, global_zone_id()])));
        $offers = [];
        foreach ($providers as $provider) {
            if (!nextBookingEligibility($provider->id, $provider)) {
                continue;
            }

            $distance = null;
            if ($hasGeoLocation) {
                [$providerLat, $providerLng] = getProviderCoordinates($provider);
                if ($providerLat !== null && $providerLng !== null) {
                    $distance = round(calculateDistance((float) $searchLat, (float) $searchLng, $providerLat, $providerLng), 2);
                }
            }

            $query = $this->service->where('sub_category_id', $subCategoryId)
                ->ofStatus(1)
                ->whereHas('variations', function ($variationQuery) use ($priceZoneIds) {
                    $variationQuery->withoutGlobalScope('zone_wise_data');
                    if (!empty($priceZoneIds)) {
                        $variationQuery->whereIn('zone_id', $priceZoneIds);
                    }
                    $variationQuery->where('price', '>', 0);
                })
                ->with(['variations', 'service_discount', 'category.category_discount']);

            $visibility = \Modules\ServiceManagement\Support\MarketplaceServiceVisibility::forProvider($provider);
            $visibility($query);

            if ($familyFilterId !== null) {
                $query->where(function ($familyQuery) use ($familyFilterId) {
                    $familyQuery->where('services.id', $familyFilterId)
                        ->orWhere('services.parent_service_id', $familyFilterId);
                });
            }

            foreach (self::variationMapper($query->get()) as $service) {
                $variations = $service['variations_app_format']['zone_wise_variations'] ?? [];
                $prices = array_values(array_filter(
                    array_map(fn ($v) => isset($v['price']) ? (float) $v['price'] : 0, $variations),
                    fn ($p) => $p > 0
                ));
                if (empty($prices)) {
                    continue;
                }

                $serviceData = $service->toArray();
                $serviceData['provider_id'] = $provider->id;
                $serviceData['provider_name'] = $provider->company_name;
                $offers[] = [
                    'family_id' => $service->parent_service_id ?: $service->id,
                    'min_price' => min($prices),
                    'provider' => [
                        'id' => $provider->id,
                        'company_name' => $provider->company_name,
                        'logo_full_path' => $provider->logo_full_path,
                        'avg_rating' => (float) ($provider->avg_rating ?? 0),
                        'rating_count' => (int) ($provider->rating_count ?? 0),
                        'service_availability' => (int) ($provider->service_availability ?? 0),
                        'total_service_served' => (int) ($provider->total_service_served ?? 0),
                        'distance' => $distance,
                    ],
                    'service' => $serviceData,
                ];
            }
        }

        usort($offers, function ($a, $b) use ($hasGeoLocation) {
            if ($hasGeoLocation) {
                $distA = $a['provider']['distance'] ?? PHP_FLOAT_MAX;
                $distB = $b['provider']['distance'] ?? PHP_FLOAT_MAX;
                if ($distA !== $distB) {
                    return $distA <=> $distB;
                }
            }
            $ratingCmp = ($b['provider']['avg_rating'] ?? 0) <=> ($a['provider']['avg_rating'] ?? 0);
            if ($ratingCmp !== 0) {
                return $ratingCmp;
            }
            return ($a['min_price'] ?? PHP_FLOAT_MAX) <=> ($b['min_price'] ?? PHP_FLOAT_MAX);
        });

        return response()->json(response_formatter(DEFAULT_200, $offers), 200);
    }

    /**
     * Display a listing of the resource.
     * @param Request $request
     * @return JsonResponse
     */
    public function getProviderListBySubCategory(Request $request): JsonResponse
    {
        $searchLat = $request['latitude'] ?? $request['lat'] ?? null;
        $searchLng = $request['longitude'] ?? $request['lng'] ?? null;
        $hasGeoLocation = $searchLat !== null && $searchLng !== null && $searchLat !== '' && $searchLng !== '';
        $zoneId = Config::get('zone_id');

        $providers = $this->provider->with(['owner'])
            ->ofApproval(1)
            ->when(!empty($zoneId), function ($query) use ($zoneId) {
                $query->where('zone_id', $zoneId);
            })
            ->whereHas('subscribed_services', function ($query) use ($request) {
                $zoneId = Config::get('zone_id');
                if (!empty($zoneId)) {
                    $query->where('zone_id', $zoneId);
                }
                $query->where('sub_category_id', $request['sub_category_id'])
                    ->where('is_subscribed', 1);
            })
            ->where('service_availability', 1)
            ->when(business_config('suspend_on_exceed_cash_limit_provider', 'provider_config')->live_values, function ($query) {
                $query->where('is_suspended', 0);
            })
            ->where('is_active', 1)
            ->get();

        // Performance: collect all provider IDs first, then check eligibility
        // to avoid N+1 queries. Pass provider object to nextBookingEligibility
        // to skip extra DB query per provider.
        $providerIds = $providers->pluck('id')->values()->all();
        $eligibleProviderIds = [];
        foreach ($providerIds as $providerId) {
            $provider = $providers->firstWhere('id', $providerId);
            if ($provider && nextBookingEligibility($providerId, $provider)) {
                $eligibleProviderIds[] = $providerId;
            }
        }

        $eligibleProviders = $providers->whereIn('id', $eligibleProviderIds)->values();
        $allowMultipleProviders = (bool) Zone::query()
            ->whereKey($zoneId)
            ->value('allow_multiple_providers_per_category');
        if (!$allowMultipleProviders) {
            $eligibleProviders = $eligibleProviders->take(1)->values();
        }

        foreach ($eligibleProviders as $provider) {
            $limitStatus = provider_warning_amount_calculate(
                $provider->owner->account->account_payable,
                $provider->owner->account->account_receivable
            );
            $provider['cash_limit_status'] = $limitStatus === false ? 'available' : $limitStatus;

            $provider['is_favorite'] = $this->favoriteProvider
                ->where('customer_user_id', $this->customer_user_id)
                ->where('provider_id', $provider->id)
                ->exists() ? 1 : 0;
        }

        if ($hasGeoLocation) {
            $eligibleProviders = $this->sortByDistanceWithinRadius(collect($eligibleProviders), (float) $searchLat, (float) $searchLng)->values();
        }

        return response()->json(response_formatter(DEFAULT_200, $eligibleProviders), 200);
    }

    /**
     * Zone ka initial + maximum search radius (app ke progressive-radius popup flow ke liye).
     * Zone na ho to defaults: initial 5 km, max 15 km.
     */
    public function searchRadius(): JsonResponse
    {
        $zoneId = Config::get('zone_id');
        $zone = !empty($zoneId) ? Zone::query()->find($zoneId) : null;

        $global = \Modules\BusinessSettingsModule\Entities\BusinessSettings::query()
            ->where('settings_type', 'location_search')
            ->whereIn('key_name', ['initial_search_radius', 'max_search_radius', 'radius_increment_step', 'max_search_attempts', 'show_popup_on_location_change'])
            ->get()
            ->keyBy('key_name');

        return response()->json(response_formatter(DEFAULT_200, [
            'initial_radius' => (float) ($zone?->provider_search_radius ?? $global->get('initial_search_radius')?->live_values ?? 5),
            'max_radius' => (float) ($zone?->max_search_radius ?? $global->get('max_search_radius')?->live_values ?? 15),
            'radius_increment_step' => (float) ($global->get('radius_increment_step')?->live_values ?? 5),
            'max_search_attempts' => (int) ($global->get('max_search_attempts')?->live_values ?? 5),
            'show_popup_on_location_change' => (bool) ($global->get('show_popup_on_location_change')?->live_values ?? 1),
            'zone_id' => $zone?->id,
            'allow_multiple_providers_per_category' => (bool) ($zone?->allow_multiple_providers_per_category ?? false),
            'booking_leads_enabled' => (bool) ($zone?->booking_leads_enabled ?? false),
        ]), 200);
    }

    /**
     * Customer coordinates ke hisab se providers ko distance se sort karo.
     * Radius filter query-level ho chuka hai (radius_provider_ids — provider ki
     * location ya uske serviceman ki live location, dono count hote hain),
     * isliye yahan sirf distance attach + nearest-first sort.
     * Jiske paas coordinates nahi wo last (distance null).
     */
    private function sortByDistanceWithinRadius($providers, float $lat, float $lng)
    {
        $providers = $providers->map(function ($provider) use ($lat, $lng) {
            [$providerLat, $providerLng] = getProviderCoordinates($provider);
            $provider->distance = ($providerLat !== null && $providerLng !== null)
                ? round(calculateDistance($lat, $lng, $providerLat, $providerLng), 2)
                : null;

            return $provider;
        });

        return $providers->sortBy(fn ($provider) => $provider->distance ?? PHP_FLOAT_MAX)->values();
    }

    private function variationMapper($services)
    {
        $services->map(function ($service) {
            $service['variations_app_format'] = self::variationsAppFormat($service);
            return $service;
        });
        return $services;
    }

    private function variationsAppFormat($service): array
    {
        $formatting = [];
        $zoneId = Config::get('zone_id');

        $formatting['zone_id'] = $zoneId;

        // Current zone priority; missing variants catch-all zone se fill.
        $variations = effective_zone_variations($service, $zoneId);
        $firstVariation = $variations->first();
        $formatting['default_price'] = $firstVariation ? $firstVariation->price : 0;

        if ($formatting['default_price'] == 0 && isset($service->min_bidding_price) && $service->min_bidding_price > 0) {
            $formatting['default_price'] = $service->min_bidding_price;
        }

        foreach ($variations as $data) {
            $formatting['zone_wise_variations'][] = [
                'variant_key' => $data['variant_key'],
                'variant_name' => $data['variant'],
                'price' => $data['price']
            ];
        }
        return $formatting;
    }

    public function getAvailableProvider(Request $request): \Illuminate\Http\JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric|min:1|max:200',
            'offset' => 'required|numeric|min:1|max:100000',
            'sort_by' => 'in:asc,desc',
            'booking_id' => 'required|uuid',
            'rating' => '',
        ]);

        if ($validator->fails()) {
            return response()->json(response_formatter(DEFAULT_400, null, error_processor($validator)), 400);
        }

        $booking = $this->booking->where('id', $request->booking_id)->first();

        $providers = $this->provider
            ->where('zone_id', $booking->zone_id)
            ->ofStatus(1)
            ->when(isset($booking->sub_category_id), function ($query) use ($request, $booking) {
                $query->whereHas('subscribed_services', function ($query) use ($request, $booking) {
                    $query->where('sub_category_id', $booking->sub_category_id)->where('is_subscribed', 1);
                });
            })
            ->when($request->has('rating'), function ($query) use ($request) {
                $query->where('avg_rating', '>=', $request['rating']);
            })
            ->when($request->has('sort_by'), function ($query) use ($request) {
                $query->orderBy('company_name', $request['sort_by']);
            })
            ->when(!$request->has('sort_by'), function ($query) use ($request) {
                $query->latest();
            })
            ->paginate($request['limit'], ['*'], 'offset', $request['offset'])->withPath('');

        foreach ($providers as $provider) {
            $provider['is_favorite'] = $this->favoriteProvider->where('customer_user_id', $this->customer_user_id)->where('provider_id', $provider->id)->exists() ? 1 : 0;
        }


        return response()->json(response_formatter(DEFAULT_200, $providers), 200);
    }

    public function getAvailableService(Request $request): \Illuminate\Http\JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric|min:1|max:200',
            'offset' => 'required|numeric|min:1|max:100000',
            'service_ids' => 'array',
            'service_ids.*' => 'exists:services,id',
        ]);

        if ($validator->fails()) {
            return response()->json(response_formatter(DEFAULT_400, null, error_processor($validator)), 400);
        }

        $serivces = $this->service
            ->where('is_active', 1)
            ->whereIn('id', $request['service_ids'])
            ->paginate($request['limit'], ['*'], 'offset', $request['offset'])->withPath('');

        return response()->json(response_formatter(DEFAULT_200, $serivces), 200);
    }

    public function rebookingInformation(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric|min:1|max:200',
            'offset' => 'required|numeric|min:1|max:100000',
            'booking_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json(response_formatter(DEFAULT_400, null, error_processor($validator)), 400);
        }

        $booking = $this->booking->with('detail')->where('id', $request->booking_id)->first();
        $bookingServices = $booking->detail ?? [];

        //provider ...
        $provider = $this->provider
            ->where('id', $booking?->provider?->id)
            ->ofStatus(1)
            ->whereHas('owner', function ($query) {
                $query->ofStatus(1);
            })
            ->where('zone_id', $request->header('zoneid'))
            ->when(business_config('suspend_on_exceed_cash_limit_provider', 'provider_config')->live_values, function ($query) {
                $query->where('is_suspended', 0);
            })
            ->whereHas('subscribed_services', function ($query) use ($request, $booking) {
                $query->where('sub_category_id', $booking->sub_category_id)->where('is_subscribed', 1);
            })
            ->first();

        //service ...
        $services = [];
        foreach ($bookingServices as $key => $service) {
            $serviceData = $this->service->where('id', $service->service_id)->active()->first();

            // Current zone ka price, ya catch-all "All over the World" ka default.
            $variation = $serviceData
                ? variation_for_zone(
                    $service->service_id,
                    $service->variant_key,
                    $request->header('zoneid') ?: Config::get('zone_id')
                )
                : null;
            $unitPrice = $variation?->price;

            $services[] = [
                'service_id' => $service->service_id,
                'service_name' => $service->service_name,
                'variant_key' => $service->variant_key,

                'service_unit_cost' => $unitPrice,
                'booking_service_unit_cost' => $service->service_cost,

                'is_available' => $unitPrice !== null ? 1 : 0,
                'is_price_changed' => ($unitPrice === null || (float) $unitPrice === (float) $service->service_cost) ? 0 : 1,
            ];
        }

        $isServiceInfoUnchanged = count(array_filter($services, function ($service) {
            return $service['is_price_changed'] === 1;
        })) === 0 ? 1 : 0;

        $data = [
            'is_provider_available' => $provider ? 1 : 0,
            'is_service_info_unchanged' => $isServiceInfoUnchanged,
            'services' => $services,
        ];

        if ($validator->fails()) {
            return response()->json(response_formatter(DEFAULT_400, null, error_processor($validator)), 400);
        }

        return response()->json(response_formatter(DEFAULT_200, $data), 200);
    }

}
