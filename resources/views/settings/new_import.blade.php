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
          <div class="br3 ba b--gray-monica bg-white mb4" id="new-import-progress-card"
               data-status-url="{{ route('settings.new_import.status', ['id' => $importJob->id]) }}">
            <div class="pa3 bb b--gray-monica">
              <h3>Import progress</h3>
              <p class="mb2">
                <strong>{{ $importJob->filename }}</strong>
                <span id="new-import-status-text">({{ ucfirst($importJob->status) }})</span>
              </p>

              <div class="mb3" style="background:#e5e7eb;border-radius:4px;overflow:hidden;height:14px;">
                <div
                  id="new-import-progress-bar"
                  style="height:14px;width:{{ $importJob->progressPct() }}%;background:#1d72b8;transition:width .2s ease;"
                ></div>
              </div>

              <div class="row">
                <div class="col-12 col-sm-4">
                  <strong id="new-import-progress-percent">{{ $importJob->progressPct() }}%</strong>
                  <div class="small">Processed</div>
                </div>
                <div class="col-12 col-sm-4">
                  <strong id="new-import-processed">{{ $importJob->processed_rows }}</strong>
                  <div class="small">Rows done</div>
                </div>
                <div class="col-12 col-sm-4">
                  <strong id="new-import-total">{{ $importJob->total_rows }}</strong>
                  <div class="small">Total rows</div>
                </div>
              </div>

              <div class="mt3" id="new-import-result">
                @if(in_array($importJob->status, ['completed', 'failed', 'cancelled']))
                  <p class="mb0">
                    {{ ucfirst($importJob->status) }}
                    @if($importJob->status === 'failed' && !empty($importJob->errors))
                      @php
                        $errors = is_string($importJob->errors) ? json_decode($importJob->errors, true) ?? [] : ($importJob->errors ?? []);
                      @endphp
                      @if(!empty($errors[0]['message']))
                        - {{ $errors[0]['message'] }}
                      @endif
                    @endif
                  </p>
                @else
                  <p class="mb0">The import is running in the background.</p>
                @endif
              </div>
            </div>
          </div>

          <script>
            (function () {
              const card = document.getElementById('new-import-progress-card');
              if (!card) return;

              const statusUrl = card.getAttribute('data-status-url');
              const bar = document.getElementById('new-import-progress-bar');
              const percent = document.getElementById('new-import-progress-percent');
              const processed = document.getElementById('new-import-processed');
              const total = document.getElementById('new-import-total');
              const statusText = document.getElementById('new-import-status-text');
              const result = document.getElementById('new-import-result');
              let timer = null;
              let stopped = false;

              const doneStates = ['completed', 'failed', 'cancelled'];

              function render(data) {
                const pct = data.progress_pct || 0;
                bar.style.width = pct + '%';
                percent.textContent = pct + '%';
                processed.textContent = data.processed_rows || 0;
                total.textContent = data.total_rows || 0;
                statusText.textContent = '(' + data.status + ')';

                if (data.status === 'completed') {
                  result.innerHTML = '<p class="mb0">Import completed.</p>';
                } else if (data.status === 'failed') {
                  const message = (data.errors && data.errors.length && data.errors[0].message)
                    ? data.errors[0].message
                    : 'Import failed.';
                  result.innerHTML = '<p class="mb0">' + message + '</p>';
                } else if (data.status === 'cancelled') {
                  result.innerHTML = '<p class="mb0">Import cancelled.</p>';
                }
              }

              function poll() {
                if (stopped) {
                  return;
                }

                fetch(statusUrl + '?t=' + Date.now(), {
                  cache: 'no-store',
                  headers: {
                    'Accept': 'application/json'
                  }
                })
                  .then(function (response) { return response.json(); })
                  .then(function (payload) {
                    if (!payload || !payload.data) return;
                    const data = payload.data;
                    render(data);

                    const isDone = doneStates.indexOf(data.status) !== -1;

                    if (isDone) {
                      stopped = true;
                      if (timer) window.clearTimeout(timer);
                      timer = null;
                      return;
                    }

                    timer = window.setTimeout(poll, 2000);
                  })
                  .catch(function () {
                    stopped = true;
                    if (timer) window.clearTimeout(timer);
                    timer = null;
                  });
              }

              poll();
            })();
          </script>
        @endisset

        @if (config('monica.requires_subscription') && $accountHasLimitations)
          <p class="requires-subscription">{{ trans('settings.import_need_subscription') }}</p>
        @endif
      </div>
    </div>
  </div>
</div>

@endsection
