@extends('adminmodule::layouts.master')

@section('title', translate('Add_Serviceman'))

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <div class="page-title-wrap mb-3 d-flex flex-wrap align-items-center justify-content-between gap-3">
                <h2 class="page-title">{{ translate('Add_New_Serviceman') }} — {{ $provider->company_name }}</h2>
                <a class="btn btn--secondary" href="{{ route('admin.provider.details', [$provider->id, 'web_page' => 'serviceman_list']) }}">{{ translate('Back') }}</a>
            </div>

            @include('servicemanmodule::admin.provider._create-serviceman-form')
        </div>
    </div>
@endsection