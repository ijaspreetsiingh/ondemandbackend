@extends('adminmodule::layouts.master')

@section('title',translate('provider_details'))

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <div class="page-title-wrap mb-3">
                <h2 class="page-title">{{translate('Provider_Details')}}</h2>
            </div>

            <div class="mb-3">
                <ul class="nav nav--tabs nav--tabs__style2">
                    <li class="nav-item">
                        <a class="nav-link {{$webPage=='overview'?'active':''}}"
                           href="{{url()->current()}}?web_page=overview">{{translate('Overview')}}</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{$webPage=='subscribed_services'?'active':''}}"
                           href="{{url()->current()}}?web_page=subscribed_services">{{translate('Subscribed_Services')}}</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{$webPage=='bookings'?'active':''}}"
                           href="{{url()->current()}}?web_page=bookings">{{translate('Bookings')}}</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{$webPage=='serviceman_list'?'active':''}}"
                           href="{{url()->current()}}?web_page=serviceman_list">{{translate('Service_Man_List')}}</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{$webPage=='settings'?'active':''}}"
                           href="{{url()->current()}}?web_page=settings">{{translate('Settings')}}</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{$webPage=='bank_information'?'active':''}}"
                           href="{{url()->current()}}?web_page=bank_information">{{translate('Bank_Information')}}</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{$webPage=='reviews'?'active':''}}"
                           href="{{url()->current()}}?web_page=reviews">{{translate('Reviews')}}</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{$webPage=='subscription'?'active':''}}"
                           href="{{url()->current()}}?web_page=subscription&provider_id={{ request()->id }}">{{translate('Business Plan')}}</a>
                    </li>
                </ul>
            </div>

            <div class="tab-content">
                <div class="tab-pane fade show active" id="subscribed-tab-pane">
                    <div
                        class="d-flex flex-wrap justify-content-between align-items-center border-bottom mx-lg-4 mb-10 gap-3">
                        <ul class="nav nav--tabs">
                            <li class="nav-item">
                                <a class="nav-link {{$status=='all'?'active':''}}"
                                   href="{{url()->current()}}?web_page=subscribed_services&status=all">{{translate('All')}}</a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link {{$status=='subscribed'?'active':''}}"
                                   href="{{url()->current()}}?web_page=subscribed_services&status=subscribed">{{translate('Subscribed')}}</a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link {{$status=='unsubscribed'?'active':''}}"
                                   href="{{url()->current()}}?web_page=subscribed_services&status=unsubscribed">{{translate('Unsubscribed')}}</a>
                            </li>
                        </ul>

                        <div class="d-flex gap-2 fw-medium">
                            <span class="opacity-75">{{translate('Total_Sub_Categories')}}:</span>
                            <span class="title-color">{{$subCategories->total()}}</span>
                        </div>
                    </div>

                    <div class="tab-content">
                        <div class="tab-pane fade show active" id="all-tab-pane">
                            <div class="card">
                                <div class="card-body">
                                    <div class="data-table-top d-flex flex-wrap gap-10 justify-content-between">
                                        <form
                                            action="{{url()->current()}}?web_page=subscribed_services&status={{$status}}"
                                            class="search-form search-form_style-two"
                                            method="POST">
                                            @csrf
                                            <div class="input-group search-form__input_group">
                                            <span class="search-form__icon">
                                                <span class="material-icons">search</span>
                                            </span>
                                                <input type="search" class="theme-input-style search-form__input"
                                                       value="{{$search??''}}" name="search"
                                                       placeholder="{{translate('search_here')}}">
                                            </div>
                                            <button type="submit" class="btn btn--primary">
                                                {{translate('search')}}
                                            </button>
                                        </form>
                                    </div>

                                    <div class="table-responsive">
                                        <table id="example" class="table align-center align-middle">
                                            <thead>
                                            <tr>
                                                <th>{{translate('Sub_Category_Name')}}</th>
                                                <th>{{translate('Services')}}</th>
                                                <th>{{translate('Subscribe_/_Unsubscribe')}}</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @foreach($subCategories as $sub_category)
                                                <tr>
                                                    <td>
                                                        <div data-bs-toggle="modal"
                                                             data-bs-target="#showServiceModal">{{Str::limit($sub_category->sub_category?$sub_category->sub_category->name:'', 30)}}</div>
                                                    </td>
                                                    <td>{{$sub_category->sub_category?$sub_category->sub_category->services_count:0}}</td>
                                                    <td>
                                                        @can('provider_manage_status')
                                                            <label class="switcher" data-bs-toggle="modal"
                                                                   data-bs-target="#deactivateAlertModal">
                                                                <input class="switcher_input route-alert-reload"
                                                                       data-route="{{route('admin.provider.sub_category.update_subscription',[$sub_category->id])}}"
                                                                       data-message="{{translate('want_to_update_status')}}"
                                                                       type="checkbox" {{$sub_category->is_subscribed == 1 ? 'checked' : ''}}>
                                                                <span class="switcher_control"></span>
                                                            </label>
                                                        @endcan
                                                    </td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="d-flex justify-content-end">
                                        {!! $subCategories->links() !!}
                                    </div>

                                    <hr class="my-4">
                                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                                        <h4 class="mb-0">{{translate('Provider Services')}}</h4>
                                        <span class="text-muted">{{translate('Total')}}: {{$providerServices->total()}}</span>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table align-middle">
                                            <thead>
                                            <tr>
                                                <th>{{translate('Service')}}</th>
                                                <th>{{translate('Category')}}</th>
                                                <th>{{translate('Sub Category')}}</th>
                                                <th>{{translate('Price')}}</th>
                                                <th>{{translate('Status')}}</th>
                                                <th>{{translate('Action')}}</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @forelse($providerServices as $service)
                                                <tr>
                                                    <td>
                                                        <div class="d-flex align-items-center gap-2">
                                                            <img src="{{$service->cover_image_full_path ?? asset('public/assets/admin-module/img/placeholder.png')}}" alt="" width="40" height="40" class="rounded">
                                                            <div>
                                                                <a href="{{route('admin.service.detail', [$service->id])}}">{{$service->name}}</a>
                                                                <div class="fs-12 text-muted">{{\Illuminate\Support\Str::limit($service->short_description ?? '', 60)}}</div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td>{{translate($service->category->name ?? '-')}}</td>
                                                    <td>{{translate($service->subCategory->name ?? '-')}}</td>
                                                    <td>
                                                        @forelse($service->variations as $variation)
                                                            <div class="fs-12">{{$variation->variant}}: <b>{{with_currency_symbol($variation->price)}}</b></div>
                                                        @empty
                                                            -
                                                        @endforelse
                                                    </td>
                                                    <td>
                                                        @can('service_manage_status')
                                                            <label class="switcher" data-bs-toggle="modal" data-bs-target="#deactivateAlertModal">
                                                                <input class="switcher_input route-alert" data-route="{{route('admin.service.status-update', [$service->id])}}" data-message="{{translate('want_to_update_status')}}" type="checkbox" {{$service->is_active ? 'checked' : ''}}>
                                                                <span class="switcher_control"></span>
                                                            </label>
                                                        @else
                                                            <span class="badge badge-pill {{$service->is_active ? 'badge-success' : 'badge-secondary'}}">{{translate($service->is_active ? 'Active' : 'Inactive')}}</span>
                                                        @endcan
                                                    </td>
                                                    <td>
                                                        <div class="d-flex gap-2">
                                                            @can('service_update')
                                                                <a href="{{route('admin.service.edit', [$service->id])}}" class="action-btn btn--light-primary" style="--size: 30px"><span class="material-icons">edit</span></a>
                                                            @endcan
                                                            @can('service_delete')
                                                                <button type="button" data-id="delete-service-{{$service->id}}" data-message="{{translate('want_to_delete_this_service')}}?" class="action-btn btn--danger form-alert" style="--size: 30px"><span class="material-symbols-outlined">delete</span></button>
                                                                <form action="{{route('admin.service.delete', [$service->id])}}" method="post" id="delete-service-{{$service->id}}" class="hidden">@csrf @method('DELETE')</form>
                                                            @endcan
                                                        </div>
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr><td colspan="6" class="text-center">{{translate('No data available')}}</td></tr>
                                            @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="d-flex justify-content-end">{!! $providerServices->links() !!}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
