@extends('layouts.skeleton')

@section('content')

<div class="settings new-import">

  <div class="breadcrumb">
    <div class="{{ Auth::user()->getFluidLayout() }}">
      <div class="row">
        <div class="col-12">
          <ul class="horizontal">
            <li>
              <a href="{{ route('dashboard.index') }}">{{ trans('app.breadcrumb_dashboard') }}</a>
            </li>
            <li>
              <a href="{{ route('settings.index') }}">{{ trans('app.breadcrumb_settings') }}</a>
            </li>
            <li>
              New Import
            </li>
          </ul>
        </div>
      </div>
    </div>
  </div>

  <div class="{{ Auth::user()->getFluidLayout() }}">
    <div class="row">
      @include('settings._sidebar')

      <div class="col-12 col-sm-9">
        <h3 class="with-actions">
          New Import
        </h3>

        <p>Upload a CSV or vCard file. The file will be stored on disk and processed in the background.</p>

        @include('partials.errors')

        <div class="br3 ba b--gray-monica bg-white mb4">
          <div class="pa3 bb b--gray-monica">
            <form action="{{ route('settings.new_import.store') }}" method="POST" enctype="multipart/form-data">
              @csrf

              <div class="form-group">
                <label for="file">CSV or vCard file</label>
                <input
                  type="file"
                  class="form-control-file"
                  name="file"
                  id="file"
                  accept=".csv,.vcf,.vcard,text/csv,text/vcard"
                  required
                >
                <small class="form-text text-muted">
                  Maximum upload size: {{ config('monica.max_upload_size') }} KB
                </small>
              </div>

              <div class="form-group actions">
                <button type="submit" class="btn btn-primary">Start import</button>
              </div>
            </form>
          </div>
        </div>

        @isset($importJob)
          <new-import-progress
            status-url="{{ route('settings.new_import.status', ['id' => $importJob->id]) }}"
            :filename='@json($importJob->filename)'
            :status='@json($importJob->status)'
            :total-rows="{{ (int) $importJob->total_rows }}"
            :processed-rows="{{ (int) $importJob->processed_rows }}"
            :failed-rows="{{ (int) $importJob->failed_rows }}"
            :progress-pct="{{ (int) $importJob->progressPct() }}"
          ></new-import-progress>
        @endisset

        @if (config('monica.requires_subscription') && $accountHasLimitations)
          <p class="requires-subscription">{{ trans('settings.import_need_subscription') }}</p>
        @endif
      </div>
    </div>
  </div>
</div>

@endsection
