{{-- FIN-V5-29: Finance workbooks with a daily report. 'choose' (the draft form: own workbooks, the marker says the choice was
     shown), 'picked' (the preview) or 'sent' (the frozen copies, read-only links for the writer or the Owner). --}}
@php
    $saved = fn (string $utc): string => \App\Finance\FinanceDailyReports::local($utc);
@endphp
@if($mode === 'choose')
    <fieldset class="border rounded p-3" data-daily-report-workbooks>
        <legend class="h6 float-none w-auto px-1 mb-1">{{ __('finance_workspace.report.title') }}</legend>
        <input type="hidden" name="finance_workbooks_shown" value="1">
        <p class="small text-body-secondary mb-2" id="report-workbooks-help">{{ __('finance_workspace.report.help') }}</p>
        @if($errors->has('finance_workbooks'))<div class="alert alert-danger py-2 small" role="alert">{{ $errors->first('finance_workbooks') }}</div>@endif
        @forelse($workbooks as $workbook)
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="finance_workbooks[]" value="{{ $workbook['id'] }}" id="report-workbook-{{ $workbook['id'] }}"
                    aria-describedby="report-workbooks-help" @checked(in_array((string) $workbook['id'], (array) old('finance_workbooks', $workbook['picked'] ? [(string) $workbook['id']] : []), true))>
                <label class="form-check-label" for="report-workbook-{{ $workbook['id'] }}"><bdi>{{ $workbook['title'] }}</bdi>
                    <span class="small text-body-secondary">· {{ __('finance_workspace.report.revision', ['revision' => $workbook['revision'], 'saved' => $saved($workbook['updated_at'])]) }}</span></label>
            </div>
        @empty
            <p class="small mb-2">{{ __('finance_workspace.report.empty') }}</p>
        @endforelse
        <a class="btn btn-sm btn-label-secondary mt-2" href="{{ route('staff.finance-workspace.index', ['lang' => $locale]) }}">{{ __('finance_workspace.report.open_workspace') }}</a>
    </fieldset>
@elseif($mode === 'picked')
    <section class="card mb-6" aria-labelledby="report-workbooks-picked" data-daily-report-workbooks-picked>
        <div class="card-header"><h2 id="report-workbooks-picked" class="h6 mb-0">{{ __('finance_workspace.report.picked') }}</h2></div>
        <div class="card-body">
            @forelse($workbooks as $workbook)
                <p class="mb-1"><bdi>{{ $workbook['title'] }}</bdi> <span class="small text-body-secondary">· {{ __('finance_workspace.report.revision', ['revision' => $workbook['revision'], 'saved' => $saved($workbook['updated_at'])]) }}</span></p>
            @empty
                <p class="mb-0 text-body-secondary">{{ __('finance_workspace.report.none_picked') }}</p>
            @endforelse
            <p class="small text-body-secondary mt-2 mb-0">{{ __('finance_workspace.report.help') }}</p>
        </div>
    </section>
@elseif($workbooks !== [])
    <section class="card mb-6" aria-labelledby="report-workbooks-sent" data-daily-report-workbooks-sent>
        <div class="card-header"><h2 id="report-workbooks-sent" class="h6 mb-0">{{ __('finance_workspace.report.sent') }}</h2></div>
        <ul class="list-group list-group-flush">
            @foreach($workbooks as $workbook)
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2" data-report-workbook="{{ $workbook['id'] }}">
                    <span><bdi>{{ $workbook['title'] }}</bdi> <span class="small text-body-secondary">· {{ __('finance_workspace.report.revision', ['revision' => $workbook['revision'], 'saved' => $saved($workbook['saved_at'])]) }}</span></span>
                    <a class="btn btn-sm btn-label-primary" href="{{ route($route, ['id' => $reportId, 'copy' => $workbook['id'], 'lang' => $locale]) }}">{{ __('finance_workspace.report.view') }}<span class="visually-hidden"> {{ $workbook['title'] }}</span></a>
                </li>
            @endforeach
        </ul>
    </section>
@endif
