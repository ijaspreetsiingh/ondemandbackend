<?php

namespace Modules\ServicemanModule\Http\Controllers\Web\Admin;

use App\Traits\UploadSizeHelperTrait;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\CategoryManagement\Entities\Category;
use Modules\ProviderManagement\Entities\Provider;
use Modules\ProviderManagement\Entities\SubscribedService;
use Modules\ServicemanModule\Entities\ServicemanCategory;
use Modules\UserManagement\Entities\Serviceman;
use Modules\UserManagement\Entities\User;

class ProviderServicemanController extends Controller
{
    use AuthorizesRequests;
    use UploadSizeHelperTrait;

    public function create(string $providerId)
    {
        $this->authorize('provider_update');

        $provider = Provider::findOrFail($providerId);
        $categories = $this->providerAssignableCategories($provider->id);

        return view('servicemanmodule::admin.provider.create-serviceman', compact('provider', 'categories'));
    }

    public function store(Request $request, string $providerId): RedirectResponse
    {
        $this->authorize('provider_update');

        $provider = Provider::findOrFail($providerId);
        $check = $this->validateUploadedFile($request, ['profile_image']);
        if ($check !== true) {
            return $check;
        }

        $request->validate([
            'first_name' => 'required|string|max:191',
            'last_name' => 'required|string|max:191',
            'phone' => 'required|string|max:30',
            'email' => 'required|email|max:191',
            'password' => 'required|string|min:8',
            'confirm_password' => 'required|same:password',
            'profile_image' => 'required|image|max:' . uploadMaxFileSizeInKB('image') . '|mimes:' . implode(',', array_column(IMAGEEXTENSION, 'key')),
            'identity_type' => 'required|in:passport,driving_license,nid,trade_license,aadhaar_card,pan_card',
            'identity_number' => 'required|string|max:191',
            'identity_image' => 'required|array|min:1',
            'identity_image.*' => 'required|image|max:' . uploadMaxFileSizeInKB('image') . '|mimes:' . implode(',', array_column(IMAGEEXTENSION, 'key')),
            'sub_category_ids' => 'required|array|min:1',
            'sub_category_ids.*' => 'required|exists:categories,id',
        ]);

        $subCategoryIds = array_values(array_unique(array_filter((array) $request->input('sub_category_ids', []))));
        $allowedIds = array_map('strval', array_column($this->providerAssignableCategories($provider->id), 'id'));
        if (empty($subCategoryIds) || array_diff(array_map('strval', $subCategoryIds), $allowedIds)) {
            Toastr::error(translate('Select categories assigned to this provider'));
            return back()->withInput();
        }

        if (User::where('email', $request->email)->exists()) {
            Toastr::error(translate('Email already taken'));
            return back()->withInput();
        }
        if (User::where('phone', $request->phone)->exists()) {
            Toastr::error(translate('Phone already taken'));
            return back()->withInput();
        }

        $identityImages = [];
        foreach ($request->file('identity_image', []) as $image) {
            $identityImages[] = [
                'image' => file_uploader('serviceman/identity/', APPLICATION_IMAGE_FORMAT, $image),
                'storage' => getDisk(),
            ];
        }

        DB::transaction(function () use ($request, $provider, $identityImages, $subCategoryIds) {
            $user = new User();
            $user->first_name = $request->first_name;
            $user->last_name = $request->last_name;
            $user->email = $request->email;
            $user->phone = $request->phone;
            $user->profile_image = file_uploader('serviceman/profile/', APPLICATION_IMAGE_FORMAT, $request->file('profile_image'));
            $user->identification_number = $request->identity_number;
            $user->identification_type = $request->identity_type;
            $user->identification_image = $identityImages;
            $user->password = bcrypt($request->password);
            $user->user_type = 'provider-serviceman';
            $user->is_active = 1;
            $user->save();

            $serviceman = new Serviceman();
            $serviceman->provider_id = $provider->id;
            $serviceman->user_id = $user->id;
            $serviceman->save();

            $categories = Category::whereIn('id', $subCategoryIds)->get(['id', 'parent_id']);
            $now = now();
            $rows = $categories->map(fn ($category) => [
                'serviceman_id' => $serviceman->id,
                'category_id' => $category->parent_id ?? $category->id,
                'sub_category_id' => $category->id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            ServicemanCategory::insert($rows);
        });

        Toastr::success(translate(SERVICE_STORE_200['message']));
        return redirect()->route('admin.provider.details', [$provider->id, 'web_page' => 'serviceman_list']);
    }

    public function destroy(string $providerId, string $servicemanId): RedirectResponse
    {
        $this->authorize('provider_update');

        $serviceman = Serviceman::where('provider_id', $providerId)->findOrFail($servicemanId);
        $serviceman->delete();

        Toastr::success(translate(DEFAULT_DELETE_200['message']));
        return redirect()->route('admin.provider.details', [$providerId, 'web_page' => 'serviceman_list']);
    }

    private function providerAssignableCategories(string $providerId): array
    {
        $subCategoryIds = SubscribedService::where('provider_id', $providerId)
            ->where('is_subscribed', 1)
            ->pluck('sub_category_id')
            ->unique()
            ->values();

        if ($subCategoryIds->isEmpty()) {
            return [];
        }

        $categories = Category::whereIn('id', $subCategoryIds)->get(['id', 'name', 'parent_id']);
        $parentNames = Category::whereIn('id', $categories->pluck('parent_id')->filter()->unique())
            ->pluck('name', 'id');

        return $categories->map(fn ($category) => [
            'id' => $category->id,
            'label' => $category->parent_id
                ? ($parentNames[$category->parent_id] ?? '') . ' → ' . $category->name
                : $category->name,
        ])->values()->all();
    }
}
