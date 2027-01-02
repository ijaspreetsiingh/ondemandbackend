@extends('adminmodule::layouts.master')

@section('title',translate('Provider_Pending_Amount'))

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <div class="page-title-wrap mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h2 class="page-title mb-1">{{$provider->company_name}}</h2>
                    <p class="text-muted mb-0">
                        {{$provider->owner?->first_name}} {{$provider->owner?->last_name}}
                        &middot; {{$provider->owner?->phone}}
                        &middot; {{$provider->zone?->name}}
                    </p>
                </div>
                <a href="{{route('admin.provider.pending_collection.index')}}" class="btn btn--secondary btn-sm">
                    <span class="material-icons align-middle">arrow_back</span>
                    {{translate('Back')}}
                </a>
            </div>

            <div class="card mb-4">
                <div class="card-body">
                    <form action="{{route('admin.provider.pending_collection.show', [$provider->id])}}" method="GET"
                          class="d-flex flex-wrap gap-3 align-items-end">
                        <div>
                            <label class="form-label mb-1">{{translate('From')}}</label>
                            <input type="date" class="form-control" name="from" value="{{request('from')}}">
                        </div>
                        <div>
                            <label class="form-label mb-1">{{translate('To')}}</label>
                            <input type="date" class="form-control" name="to" value="{{request('to')}}">
                        </div>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn--primary">{{translate('Filter')}}</button>
                            @if(request('from') || request('to'))
                                <a href="{{route('admin.provider.pending_collection.show', [$provider->id])}}"
                                   class="btn btn--secondary">{{translate('Reset')}}</a>
                            @endif
                        </div>
                    </form>
                </div>
            </div>

            @if($pendingAmount > 0 && $overdueDays >= $threshold)
                <div class="alert alert-danger d-flex align-items-center gap-2" role="alert">
                    <span class="material-icons">warning</span>
                    <span>
                        {{translate('provider_pending_overdue_notice')}} {{$overdueDays}} {{translate('days')}}
                        ({{translate('Threshold')}}: {{$threshold}} {{translate('days')}}).
                    </span>
                </div>
            @endif

            <div class="row mb-4 g-4">
                <div class="col-lg-3 col-sm-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h3 class="mb-1 text-danger">{{with_currency_symbol($pendingAmount)}}</h3>
                            <p class="text-muted mb-0">{{translate('Provider owes Admin')}}</p>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-sm-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h3 class="mb-1">{{with_currency_symbol($totalServicemanPending)}}</h3>
                            <p class="text-muted mb-0">{{translate('Service Men owe Provider')}}</p>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-sm-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h3 class="mb-1">{{$bookingStats->sum()}}</h3>
                            <p class="text-muted mb-0">
                                {{translate('Total_Bookings')}}
                                ({{translate('completed')}}: {{$bookingStats['completed'] ?? 0}})
                            </p>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-sm-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h3 class="mb-1">
                                {{round((float) ($reviewSummary->average ?? 0), 1)}}
                                <small class="text-muted fs-6">/ 5</small>
                            </h3>
                            <p class="text-muted mb-0">
                                {{translate('Reviews')}} ({{(int) ($reviewSummary->total ?? 0)}})
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="alert alert-info mb-4">
                <strong>{{translate('Provider owes Admin')}}:</strong> Provider's current outstanding balance to Admin.
                <strong>{{translate('Service Men owe Provider')}}:</strong> Cash Provider still needs to collect from Service Men.
                These are separate balances. Collection history shows the actual receipt date and amount. The booking table shows completed cash-after-service bookings assigned to a Service Man. Receipts are displayed against the oldest outstanding bookings. For this report, the Admin share is reduced first, then the Provider share. Receipt records store only a total amount, not a booking ID or share split. Both balance cards show all-time balances. Date filters affect the booking and receipt history rows only.
            </div>

            <div class="card mb-4">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                        <div>
                            <h5 class="mb-1">{{translate('Zone Lead Subscription')}}</h5>
                            <p class="text-muted mb-0">{{translate('Recurring amount this provider pays Admin for receiving booking leads in the assigned zone — either a fixed subscription or a share of each completed booking, as configured by Admin.')}}</p>
                        </div>
                        @if($leadPlan)
                            @php
                                $leadStatusBadge = [
                                    'active' => 'bg-success',
                                    'disabled' => 'bg-secondary',
                                    'upcoming' => 'bg-info',
                                    'expired' => 'bg-dark',
                                    'over_limit' => 'bg-danger',
                                    'not_configured' => 'bg-secondary',
                                ][$leadPlan['status']] ?? 'bg-secondary';
                            @endphp
                            <span class="badge {{$leadStatusBadge}}">
                                {{translate(ucfirst(str_replace('_', ' ', $leadPlan['status'])))}}
                            </span>
                        @endif
                    </div>

                    @if(!$leadPlan)
                        <div class="alert alert-secondary mb-0">
                            {{translate('The zone lead subscription is not configured for this provider. Enable provider booking leads for the zone and set a plan from the provider edit page.')}}
                        </div>
                    @else
                        <div class="alert alert-info">
                            <strong>{{translate('Reason')}}:</strong> {{$leadPlan['reason']}}
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-lg-3 col-sm-6">
                                <div class="border rounded h-100 p-3">
                                    <small class="text-muted d-block">{{translate('Billing type')}}</small>
                                    <span class="fw-semibold">{{$leadPlan['mode_label']}}</span>
                                    @if($leadPlan['billing_mode'] === 'commission')
                                        <small class="text-muted d-block">{{rtrim(rtrim(number_format((float) $leadPlan['commission_percent'], 2), '0'), '.')}}% {{translate('of each completed booking')}}</small>
                                    @endif
                                </div>
                            </div>
                            <div class="col-lg-3 col-sm-6">
                                <div class="border rounded h-100 p-3">
                                    <small class="text-muted d-block">{{translate('Current period')}}</small>
                                    <span class="fw-semibold">{{$leadPlan['period_label']}}</span>
                                    <small class="text-muted d-block">{{$leadPlan['duration_months']}} {{translate('months')}}</small>
                                </div>
                            </div>
                            <div class="col-lg-3 col-sm-6">
                                <div class="border rounded h-100 p-3">
                                    <small class="text-muted d-block">{{translate('Active servicemen')}}</small>
                                    <span class="fw-semibold {{$leadPlan['serviceman_count'] > $leadPlan['serviceman_limit'] ? 'text-danger' : ''}}">
                                        {{$leadPlan['serviceman_count']}} / {{$leadPlan['serviceman_limit']}}
                                    </span>
                                    <small class="text-muted d-block">{{translate('Allowed team size')}}</small>
                                </div>
                            </div>
                            <div class="col-lg-3 col-sm-6">
                                <div class="border rounded h-100 p-3">
                                    <small class="text-muted d-block">
                                        {{$leadPlan['billing_mode'] === 'commission' ? translate('Accrued admin share') : translate('Subscription amount')}}
                                    </small>
                                    <span class="fw-semibold">{{with_currency_symbol($leadPlan['amount_expected'])}}</span>
                                    @if($leadPlan['billing_mode'] === 'commission')
                                        <small class="text-muted d-block">{{$leadPlan['lead_bookings_count']}} {{translate('completed lead bookings')}}</small>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-lg-6 col-sm-6">
                                <div class="border rounded p-3 d-flex justify-content-between align-items-center">
                                    <span class="text-muted">{{translate('Collected')}}</span>
                                    <span class="fw-semibold text-success">{{with_currency_symbol($leadPlan['amount_collected'])}}</span>
                                </div>
                            </div>
                            <div class="col-lg-6 col-sm-6">
                                <div class="border rounded p-3 d-flex justify-content-between align-items-center">
                                    <span class="text-muted">{{translate('Amount due')}}</span>
                                    <span class="fw-bold {{$leadPlan['amount_due'] > 0 ? 'text-danger' : 'text-success'}}">
                                        {{with_currency_symbol($leadPlan['amount_due'])}}
                                    </span>
                                </div>
                            </div>
                        </div>

                        @if($leadPlan['amount_due'] > 0)
                            <form action="{{route('admin.provider.pending_collection.lead.collect')}}" method="POST" class="row g-3 align-items-end">
                                @csrf
                                <input type="hidden" name="provider_id" value="{{$provider->id}}">
                                <div class="col-md-3">
                                    <label class="form-label">{{translate('Collect payment now')}}</label>
                                    <input type="number" name="amount" class="form-control" min="0.01" step="0.01" max="{{$leadPlan['amount_due']}}" value="{{$leadPlan['amount_due']}}" required>
                                    <small class="text-muted">{{translate('Max')}}: {{with_currency_symbol($leadPlan['amount_due'])}}</small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">{{translate('Payment note')}}</label>
                                    <input type="text" name="note" class="form-control" maxlength="255">
                                </div>
                                <div class="col-md-3">
                                    @can('provider_update')
                                        <button type="submit" class="btn btn--primary w-100">{{translate('Collect')}}</button>
                                    @endcan
                                </div>
                            </form>
                        @else
                            <div class="alert alert-success mb-0">
                                <span class="material-icons align-middle">check_circle</span>
                                {{translate('No zone lead subscription amount is pending for the current period.')}}
                            </div>
                        @endif

                        @if($leadPlanPayments->isNotEmpty())
                            <div class="table-responsive mt-3">
                                <table class="table table-sm align-middle mb-0">
                                    <thead><tr><th>{{translate('Date')}}</th><th>{{translate('Period')}}</th><th>{{translate('Amount')}}</th><th>{{translate('Note')}}</th></tr></thead>
                                    <tbody>
                                    @foreach($leadPlanPayments as $leadPayment)
                                        <tr>
                                            <td>{{\Carbon\Carbon::parse($leadPayment->created_at)->format('d M, Y h:i A')}}</td>
                                            <td>{{\Carbon\Carbon::parse($leadPayment->period_start)->format('d M, Y')}} – {{\Carbon\Carbon::parse($leadPayment->period_end)->format('d M, Y')}}</td>
                                            <td class="text-success fw-semibold">{{with_currency_symbol($leadPayment->amount)}}</td>
                                            <td>{{$leadPayment->note ?: '—'}}</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    @endif
                </div>
            </div>

            @if($isManager)
                <div class="card mb-4">
                    <div class="card-body">
                        <h5 class="mb-2">{{translate('Manager monthly salary')}}</h5>
                        <p class="text-muted">{{translate('Configured salary')}}: {{with_currency_symbol($provider->manager_monthly_salary ?? 0)}}. {{translate('Transfer salary outside the panel, then record the payment here. Each month can only be recorded once.')}}</p>
                        @if((float) ($provider->manager_monthly_salary ?? 0) > 0)
                            <form action="{{route('admin.provider.pending_collection.manager.salary')}}" method="POST" class="row g-2 align-items-end">
                                @csrf
                                <input type="hidden" name="provider_id" value="{{$provider->id}}">
                                <div class="col-md-3">
                                    <label class="form-label">{{translate('Salary month')}}</label>
                                    <input type="month" name="salary_month" class="form-control" value="{{now()->format('Y-m')}}" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">{{translate('Transfer reference / note')}}</label>
                                    <input type="text" name="note" class="form-control" maxlength="255">
                                </div>
                                <div class="col-md-3">
                                    @can('provider_update')
                                        <button type="submit" class="btn btn--primary w-100">{{translate('Record salary paid')}}</button>
                                    @endcan
                                </div>
                            </form>
                        @endif
                        <div class="table-responsive mt-3">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th>{{translate('Salary month')}}</th><th>{{translate('Amount')}}</th><th>{{translate('Transfer reference / note')}}</th><th>{{translate('Recorded at')}}</th></tr></thead>
                                <tbody>
                                @forelse($salaryPayments as $salaryPayment)
                                    <tr><td>{{\Carbon\Carbon::parse($salaryPayment->salary_month)->format('F Y')}}</td><td>{{with_currency_symbol($salaryPayment->amount)}}</td><td>{{$salaryPayment->reference_note ?: '—'}}</td><td>{{\Carbon\Carbon::parse($salaryPayment->created_at)->format('d M, Y h:i A')}}</td></tr>
                                @empty
                                    <tr><td colspan="4" class="text-muted">{{translate('No salary payments recorded yet')}}</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif

            @if(!$isManager)
            <div class="card mb-4">
                <div class="card-body p-30">
                    <h5 class="mb-3">{{translate('Collect_Pending_Amount')}}</h5>
                    <form action="{{route('admin.provider.pending_collection.collect')}}" method="POST">
                        @csrf
                        <div class="row g-4 align-items-end">
                            <div class="col-md-4">
                                <div class="form-floating">
                                    <input type="number" class="form-control" name="amount"
                                           min="1" step="any" max="{{$pendingAmount}}"
                                           placeholder="{{translate('Amount')}}" required
                                           {{$pendingAmount <= 0 ? 'disabled' : ''}}>
                                    <input type="hidden" name="provider_id" value="{{$provider->id}}">
                                    <label>{{translate('Amount_*')}}</label>
                                </div>
                                <small class="text-muted">
                                    {{translate('Max')}}: {{with_currency_symbol($pendingAmount)}}
                                </small>
                            </div>
                            <div class="col-md-3">
                                @can('provider_update')
                                    <button type="submit" class="btn btn--primary w-100"
                                            {{$pendingAmount <= 0 ? 'disabled' : ''}}>
                                        {{translate('Collect')}}
                                    </button>
                                @endcan
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            @endif

            <div class="card mb-4">
                <div class="card-body">
                    <h5 class="mb-3">{{$isManager ? translate('Admin collection due directly from servicemen') : translate('Service_Men_Pending_Details')}}</h5>
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                            <tr>
                                <th>{{translate('SL')}}</th>
                                <th>{{translate('Service_Man')}}</th>
                                <th>{{translate('Total_Bookings')}}</th>
                                <th>{{translate('Completed')}}</th>
                                <th>{{translate('Earning_Amount')}}</th>
                                <th>{{translate('Due_Amount')}}</th>
                                <th>{{translate('Collected_Amount')}}</th>
                                <th>{{translate('Pending_Amount')}}</th>
                                <th>{{translate('Reviews')}}</th>
                                <th>{{translate('Status')}}</th>
                                @if($isManager)
                                    <th>{{translate('Collect admin share')}}</th>
                                    <th>{{translate('Pay digital serviceman share')}}</th>
                                @endif
                            </tr>
                            </thead>
                            <tbody>
                            @forelse($servicemen as $key => $serviceman)
                                <tr style="{{$serviceman['is_overdue'] ? 'box-shadow: inset 4px 0 0 0 #dc3545; background-color: rgba(220,53,69,.05);' : ''}}">
                                    <td>{{$key + 1}}</td>
                                    <td>
                                        <div class="d-flex flex-column">
                                            <span class="fw-semibold">{{$serviceman['name']}}</span>
                                            <small class="text-muted">{{$serviceman['phone']}}</small>
                                        </div>
                                    </td>
                                    <td>{{$serviceman['total_bookings']}}</td>
                                    <td>{{$serviceman['completed_bookings']}}</td>
                                    <td>{{with_currency_symbol($serviceman['earning_amount'])}}</td>
                                    <td>{{with_currency_symbol($serviceman['due_amount'])}}</td>
                                    <td class="text-success">{{with_currency_symbol($serviceman['collected_amount'])}}</td>
                                    <td>
                                        <span class="fw-bold {{$serviceman['pending_amount'] > 0 ? 'text-danger' : 'text-success'}}">
                                            {{with_currency_symbol($serviceman['pending_amount'])}}
                                        </span>
                                    </td>
                                    <td>
                                        @if($serviceman['total_reviews'] > 0)
                                            <span class="badge bg-warning text-dark">
                                                {{$serviceman['average_rating']}} ★ ({{$serviceman['total_reviews']}})
                                            </span>
                                        @else
                                            <span class="text-muted">-</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($serviceman['pending_amount'] <= 0)
                                            <span class="badge bg-success">{{translate('Clear')}}</span>
                                        @elseif($serviceman['is_overdue'])
                                            <span class="badge bg-danger">
                                                {{$serviceman['overdue_days']}} {{translate('days_overdue')}}
                                            </span>
                                        @else
                                            <span class="badge bg-warning text-dark">{{translate('Pending')}}</span>
                                        @endif
                                    </td>
                                    @if($isManager)
                                        <td>
                                            @if($serviceman['pending_amount'] > 0)
                                                <form action="{{route('admin.provider.pending_collection.collect')}}" method="POST" class="d-flex gap-1">
                                                    @csrf
                                                    <input type="hidden" name="provider_id" value="{{$provider->id}}">
                                                    <input type="hidden" name="serviceman_id" value="{{$serviceman['serviceman_id']}}">
                                                    <input type="number" class="form-control form-control-sm" name="amount" min="0.01" step="0.01" max="{{$serviceman['pending_amount']}}" value="{{$serviceman['pending_amount']}}" required>
                                                    <button type="submit" class="btn btn-sm btn--primary">{{translate('Collect')}}</button>
                                                </form>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if(($serviceman['admin_payout_due'] ?? 0) > 0)
                                                <form action="{{route('admin.provider.pending_collection.serviceman.payout')}}" method="POST" class="d-flex gap-1">
                                                    @csrf
                                                    <input type="hidden" name="provider_id" value="{{$provider->id}}">
                                                    <input type="hidden" name="serviceman_id" value="{{$serviceman['serviceman_id']}}">
                                                    <input type="number" class="form-control form-control-sm" name="amount" min="0.01" step="0.01" max="{{$serviceman['admin_payout_due']}}" value="{{$serviceman['admin_payout_due']}}" required>
                                                    <input type="text" class="form-control form-control-sm" name="note" maxlength="255" placeholder="{{translate('Transfer reference')}}">
                                                    <button type="submit" class="btn btn-sm btn--secondary">{{translate('Mark paid')}}</button>
                                                </form>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{$isManager ? 12 : 10}}" class="text-center py-5 text-muted">
                                        {{translate('No_service_man_found')}}
                                    </td>
                                </tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="row g-4 mb-4">
                <div class="col-xl-6"><div class="card h-100"><div class="card-body">
                    <h5 class="mb-3">{{$isManager ? translate('Admin received directly from servicemen') : translate('Admin received from Provider')}}</h5>
                    <div class="table-responsive"><table class="table align-middle">
                        <thead><tr><th>{{translate('Date')}}</th><th>{{translate('Amount')}}</th><th>{{translate('Transaction_ID')}}</th></tr></thead>
                        <tbody>
                        @forelse($providerPayments as $payment)
                            <tr><td>{{\Carbon\Carbon::parse($payment->created_at)->format('d M, Y h:i A')}}</td>
                                <td class="text-success fw-semibold">{{with_currency_symbol($payment->amount)}}</td><td><small>{{$payment->id}}</small></td></tr>
                        @empty
                            <tr><td colspan="3" class="text-center text-muted py-4">{{translate('No_payment_found')}}</td></tr>
                        @endforelse
                        </tbody>
                    </table></div>
                </div></div></div>
                <div class="col-xl-6"><div class="card h-100"><div class="card-body">
                    <h5 class="mb-3">{{$isManager ? translate('Direct admin collections from servicemen') : translate('Provider received from Service Man')}}</h5>
                    <div class="table-responsive"><table class="table align-middle">
                        <thead><tr><th>{{translate('Service_Man')}}</th><th>{{translate('Date')}}</th><th>{{translate('Amount')}}</th><th>{{translate('Note')}}</th></tr></thead>
                        <tbody>
                        @forelse($servicemanCollections as $collection)
                            <tr><td>{{trim(($collection->first_name ?? '') . ' ' . ($collection->last_name ?? ''))}}</td>
                                <td>{{\Carbon\Carbon::parse($collection->created_at)->format('d M, Y h:i A')}}</td>
                                <td class="text-success fw-semibold">{{with_currency_symbol($collection->amount)}}</td>
                                <td>{{$collection->note ?: '-'}}</td></tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-muted py-4">{{translate('No_payment_found')}}</td></tr>
                        @endforelse
                        </tbody>
                    </table></div>
                </div></div></div>
            </div>

            <div class="card mb-4">
                <div class="card-body">
                    <h5 class="mb-3">{{translate('Booking_Settlement_Details')}}</h5>
                    <div class="table-responsive"><table class="table align-middle">
                        <thead><tr><th>{{translate('Booking')}}</th><th>{{translate('Date')}}</th>
                            <th>{{translate('Service_Name')}}</th><th>{{translate('Service_Man')}}</th>
                            <th>{{translate('Customer_Paid')}}</th><th>{{translate('Admin share (due / SM-paid)')}}</th>
                            <th>{{translate('Provider share (due / SM-paid)')}}</th><th>{{translate('Service_Man_Earning')}}</th>
                            <th>{{translate('Service Man owes Provider')}}</th><th>{{translate('Service Man paid (FIFO)')}}</th>
                            <th>{{translate('Still due from Service Man')}}</th><th>{{translate('Extra_Fee')}}</th><th>{{translate('Tax')}}</th><th>{{translate('Platform fee (included in share above)')}}</th></tr></thead>
                        <tbody>
                        @forelse($bookingLedgers as $booking)
                            <tr><td><a href="{{route('admin.booking.details', [$booking->id, 'web_page' => 'details'])}}">#{{$booking->readable_id}}</a></td>
                                <td>{{\Carbon\Carbon::parse($booking->created_at)->format('d M, Y')}}</td>
                                <td>{{$booking->sub_category_name ?: ($booking->category_name ?: '-')}}</td>
                                <td>{{trim(($booking->serviceman_first_name ?? '') . ' ' . ($booking->serviceman_last_name ?? '')) ?: '-'}}</td>
                                <td>{{with_currency_symbol($booking->total_booking_amount)}}</td>
                                <td>
                                    {{with_currency_symbol($booking->admin_due)}}
                                    <small class="d-block text-muted">SM-paid allocation: {{with_currency_symbol($booking->admin_collected)}}</small>
                                </td>
                                <td>
                                    {{with_currency_symbol($booking->provider_due)}}
                                    <small class="d-block text-muted">SM-paid allocation: {{with_currency_symbol($booking->provider_collected)}}</small>
                                </td>
                                <td>{{with_currency_symbol($booking->serviceman_earning)}}</td>
                                <td>{{with_currency_symbol($booking->serviceman_due)}}</td>
                                <td>{{with_currency_symbol($booking->serviceman_collected)}}
                                    @if(count($booking->serviceman_payment_history))
                                        <details><summary>{{translate('Payment_History')}}</summary>
                                            @foreach($booking->serviceman_payment_history as $receipt)
                                                <div class="small text-nowrap">
                                                    {{with_currency_symbol($receipt['amount'])}}
                                                    · {{\Carbon\Carbon::parse($receipt['created_at'])->format('d M, Y h:i A')}}
                                                    @if(!empty($receipt['note'])) · {{$receipt['note']}} @endif
                                                </div>
                                            @endforeach
                                        </details>
                                    @endif
                                </td>
                                <td class="fw-semibold {{$booking->serviceman_pending > 0 ? 'text-danger' : 'text-success'}}">{{with_currency_symbol($booking->serviceman_pending)}}</td>
                                <td>{{with_currency_symbol($booking->extra_fee)}}</td>
                                <td>{{with_currency_symbol($booking->total_tax_amount)}}</td>
                                <td>{{with_currency_symbol($booking->platform_fee)}}</td></tr>
                        @empty
                            <tr><td colspan="14" class="text-center py-5 text-muted">{{translate('No_booking_found')}}</td></tr>
                        @endforelse
                        </tbody>
                    </table></div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-body">
                    <h5 class="mb-3">{{translate('Services')}}</h5>
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                            <tr>
                                <th>{{translate('SL')}}</th>
                                <th>{{translate('Service_Name')}}</th>
                                <th>{{translate('Category')}}</th>
                                <th>{{translate('Total_Bookings')}}</th>
                                <th>{{translate('Completed')}}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @forelse($services as $key => $service)
                                <tr>
                                    <td>{{$key + 1}}</td>
                                    <td class="fw-semibold">{{$service->service_name}}</td>
                                    <td>{{$service->category_name}}</td>
                                    <td>{{$service->total}}</td>
                                    <td>{{$service->completed}}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center py-5 text-muted">
                                        {{translate('No_service_found')}}
                                    </td>
                                </tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-body">
                    <h5 class="mb-3">{{translate('Recent_Reviews')}}</h5>
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                            <tr>
                                <th>{{translate('Service_Man')}}</th>
                                <th>{{translate('Rating')}}</th>
                                <th>{{translate('Comment')}}</th>
                                <th>{{translate('Date')}}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @forelse($reviews as $review)
                                <tr>
                                    <td>{{trim(($review->serviceman_first_name ?? '') . ' ' . ($review->serviceman_last_name ?? '')) ?: '-'}}</td>
                                    <td>{{$review->review_rating}} ★</td>
                                    <td>{{Str::limit($review->review_comment, 80)}}</td>
                                    <td>{{\Carbon\Carbon::parse($review->created_at)->format('d M, Y')}}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="text-center py-5 text-muted">
                                        {{translate('No_review_found')}}
                                    </td>
                                </tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
