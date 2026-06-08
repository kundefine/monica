<template>
  <div class="br3 ba b--gray-monica bg-white mb4">
    <div class="pa3 bb b--gray-monica">
      <div class="flex items-start justify-between">
        <div class="mr3">
          <h3 class="mb1">Import progress</h3>
          <p class="mb2">
            <strong>{{ state.filename }}</strong>
          </p>
        </div>

        <div
          class="f6 pa2 br2"
          :style="statusBadgeStyle"
        >
          {{ statusLabel(state.status) }}
        </div>
      </div>

      <p class="mb3">
        {{ resultText }}
      </p>

      <div class="mb3" style="background:#e5e7eb;border-radius:4px;overflow:hidden;height:14px;">
        <div
          role="progressbar"
          aria-valuemin="0"
          aria-valuemax="100"
          :aria-valuenow="state.progressPct"
          :style="progressBarStyle"
        ></div>
      </div>

      <div class="row">
        <div class="col-12 col-sm-3">
          <strong>{{ state.progressPct }}%</strong>
          <div class="small">Complete</div>
        </div>
        <div class="col-12 col-sm-3">
          <strong>{{ state.processedRows }}</strong>
          <div class="small">Processed</div>
        </div>
        <div class="col-12 col-sm-3">
          <strong>{{ state.failedRows }}</strong>
          <div class="small">Failed</div>
        </div>
        <div class="col-12 col-sm-3">
          <strong>{{ state.totalRows }}</strong>
          <div class="small">Total rows</div>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
export default {
  name: 'NewImportProgress',

  props: {
    statusUrl: {
      type: String,
      required: true,
    },
    filename: {
      type: String,
      default: '',
    },
    status: {
      type: String,
      default: 'pending',
    },
    totalRows: {
      type: Number,
      default: 0,
    },
    processedRows: {
      type: Number,
      default: 0,
    },
    failedRows: {
      type: Number,
      default: 0,
    },
    progressPct: {
      type: Number,
      default: 0,
    },
  },

  data() {
    return {
      timer: null,
      stopped: false,
      state: {
        filename: this.filename,
        status: this.status || 'pending',
        totalRows: this.totalRows || 0,
        processedRows: this.processedRows || 0,
        failedRows: this.failedRows || 0,
        progressPct: this.status === 'completed' ? 100 : (this.progressPct || 0),
        errors: [],
      },
    };
  },

  computed: {
    isDone() {
      return ['completed', 'failed', 'cancelled'].indexOf(this.state.status) !== -1;
    },

    resultText() {
      if (this.state.status === 'completed') {
        return 'Import completed.';
      }

      if (this.state.status === 'failed') {
        const message = this.state.errors && this.state.errors.length && this.state.errors[0].message
          ? this.state.errors[0].message
          : 'Import failed.';

        return message;
      }

      if (this.state.status === 'cancelled') {
        return 'Import cancelled.';
      }

      if (this.state.status === 'processing') {
        return 'The import is running in the background.';
      }

      return 'Waiting for the background worker to start.';
    },

    progressBarStyle() {
      const theme = this.statusTheme(this.state.status);

      return {
        height: '14px',
        width: this.state.progressPct + '%',
        backgroundColor: theme.bar,
        transition: 'width .2s ease',
      };
    },

    statusBadgeStyle() {
      const theme = this.statusTheme(this.state.status);

      return {
        textTransform: 'capitalize',
        backgroundColor: theme.bg,
        color: theme.fg,
      };
    },
  },

  mounted() {
    this.poll();
  },

  beforeDestroy() {
    this.stopPolling();
  },

  methods: {
    normalizePayload(payload) {
      if (!payload || typeof payload !== 'object') {
        return null;
      }

      if (payload.data && typeof payload.data === 'object') {
        return payload.data;
      }

      return payload;
    },

    progressFor(data) {
      const value = Number(data.progress_pct);

      if (Number.isFinite(value)) {
        return Math.max(0, Math.min(100, value));
      }

      const processed = Number(data.processed_rows) || 0;
      const total = Number(data.total_rows) || 0;

      if (total <= 0) {
        return 0;
      }

      return Math.max(0, Math.min(100, Math.round((processed / total) * 100)));
    },

    statusLabel(status) {
      return (status || 'pending').replace(/_/g, ' ');
    },

    statusTheme(status) {
      switch (status) {
        case 'completed':
          return { bg: '#d1fae5', fg: '#065f46', bar: '#10b981' };
        case 'failed':
          return { bg: '#fee2e2', fg: '#991b1b', bar: '#dc2626' };
        case 'cancelled':
          return { bg: '#e5e7eb', fg: '#374151', bar: '#6b7280' };
        case 'processing':
          return { bg: '#dbeafe', fg: '#1d4ed8', bar: '#1d72b8' };
        default:
          return { bg: '#f3f4f6', fg: '#374151', bar: '#94a3b8' };
      }
    },

    applyData(data) {
      const status = data.status || 'pending';
      const progressPct = status === 'completed' ? 100 : this.progressFor(data);

      this.state = {
        filename: data.filename || this.state.filename,
        status,
        totalRows: Number(data.total_rows) || 0,
        processedRows: Number(data.processed_rows) || 0,
        failedRows: Number(data.failed_rows) || 0,
        progressPct,
        errors: Array.isArray(data.errors) ? data.errors : [],
      };
    },

    stopPolling() {
      this.stopped = true;

      if (this.timer) {
        window.clearTimeout(this.timer);
        this.timer = null;
      }
    },

    async poll() {
      if (this.stopped) {
        return;
      }

      try {
        const response = await fetch(this.statusUrl + '?t=' + Date.now(), {
          cache: 'no-store',
          headers: {
            Accept: 'application/json',
          },
        });

        if (!response.ok) {
          throw new Error('Unable to refresh import progress.');
        }

        const data = this.normalizePayload(await response.json());

        if (!data) {
          throw new Error('Invalid import progress response.');
        }

        this.applyData(data);

        if (this.isDone) {
          this.$nextTick(() => {
            this.stopPolling();
          });
          return;
        }

        this.timer = window.setTimeout(() => this.poll(), 2000);
      } catch (error) {
        this.state = Object.assign({}, this.state, {
          errors: this.state.errors,
        });
        this.timer = window.setTimeout(() => this.poll(), 2000);
      }
    },
  },
};
</script>
