<div
    x-data="onlineOfflineWidget({
        statusUrl: '{{ route('connectivity.status') }}',
        modeUrl: '{{ route('connectivity.mode.update') }}',
        syncUrl: '{{ route('connectivity.sync-now') }}',
        csrfToken: '{{ csrf_token() }}',
        isAdmin: {{ auth()->user() && auth()->user()->isAdmin() ? 'true' : 'false' }},
        adminSyncUrl: '{{ auth()->user() && auth()->user()->isAdmin() ? route('admin.firebase-sync.index') : '' }}'
    })"
    x-init="init()"
    @keydown.escape.window="open = false"
    class="relative"
>
    <!-- Topbar Status Pill -->
    <button
        type="button"
        @click="togglePanel()"
        class="inline-flex items-center gap-2 px-2.5 py-1.5 rounded-full text-xs font-semibold border transition focus:outline-none focus:ring-2 focus:ring-blue-500"
        :class="badgeClasses"
        :title="statusTooltip"
        aria-label="Online and Offline Mode Status"
    >
        <span class="relative flex h-2 w-2">
            <span
                x-show="isEffectivelyOnline"
                class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"
            ></span>
            <span
                class="relative inline-flex rounded-full h-2 w-2"
                :class="dotClass"
            ></span>
        </span>

        <span x-text="shortLabel"></span>

        <template x-if="pendingCount > 0 || failedCount > 0">
            <span
                class="ml-0.5 px-1.5 py-0.5 text-[10px] font-bold rounded-full leading-none"
                :class="failedCount > 0 ? 'bg-rose-600 text-white' : 'bg-amber-500 text-white'"
                x-text="failedCount > 0 ? (failedCount + '!') : pendingCount"
            ></span>
        </template>

        <i class="fa-solid fa-chevron-down text-[10px] opacity-70 hidden sm:inline"></i>
    </button>

    <!-- Dropdown / Queue Panel -->
    <div
        x-show="open"
        x-cloak
        @click.outside="open = false"
        x-transition:enter="transition ease-out duration-150"
        x-transition:enter-start="opacity-0 scale-95"
        x-transition:enter-end="opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-100"
        x-transition:leave-start="opacity-100 scale-100"
        x-transition:leave-end="opacity-0 scale-95"
        class="absolute right-0 mt-2 w-80 sm:w-96 bg-white rounded-2xl shadow-xl border border-slate-200 z-50 overflow-hidden text-left"
    >
        <!-- Header -->
        <div class="px-4 py-3 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
            <div>
                <h3 class="text-sm font-bold text-slate-800 flex items-center gap-2">
                    <i class="fa-solid fa-signal text-xs" :class="isEffectivelyOnline ? 'text-emerald-600' : 'text-amber-600'"></i>
                    <span>Connectivity & Sync</span>
                </h3>
                <p class="text-[11px] text-slate-500" x-text="statusSubtitle"></p>
            </div>
            <button
                type="button"
                @click="fetchStatus(true)"
                :disabled="loading"
                class="p-1.5 text-slate-500 hover:text-slate-800 hover:bg-slate-200/60 rounded-lg transition"
                title="Refresh Status"
            >
                <i class="fa-solid fa-rotate text-xs" :class="{ 'animate-spin': loading }"></i>
            </button>
        </div>

        <div class="p-4 space-y-4">
            <!-- Mode Switcher (Auto / Online / Offline) -->
            <div>
                <label class="block text-[11px] font-bold uppercase tracking-wider text-slate-400 mb-1.5">
                    Operating Mode
                </label>
                <div class="grid grid-cols-3 gap-1 bg-slate-100 p-1 rounded-xl border border-slate-200">
                    <button
                        type="button"
                        @click="setMode('auto')"
                        :disabled="switchingMode"
                        class="px-2 py-1.5 rounded-lg text-xs font-semibold transition flex items-center justify-center gap-1"
                        :class="mode === 'auto' ? 'bg-white text-blue-600 shadow-xs' : 'text-slate-600 hover:text-slate-900'"
                    >
                        <i class="fa-solid fa-wand-magic-sparkles text-[10px]"></i>
                        <span>Auto</span>
                    </button>
                    <button
                        type="button"
                        @click="setMode('online')"
                        :disabled="switchingMode"
                        class="px-2 py-1.5 rounded-lg text-xs font-semibold transition flex items-center justify-center gap-1"
                        :class="mode === 'online' ? 'bg-emerald-600 text-white shadow-xs' : 'text-slate-600 hover:text-slate-900'"
                    >
                        <i class="fa-solid fa-globe text-[10px]"></i>
                        <span>Online</span>
                    </button>
                    <button
                        type="button"
                        @click="setMode('offline')"
                        :disabled="switchingMode"
                        class="px-2 py-1.5 rounded-lg text-xs font-semibold transition flex items-center justify-center gap-1"
                        :class="mode === 'offline' ? 'bg-amber-600 text-white shadow-xs' : 'text-slate-600 hover:text-slate-900'"
                    >
                        <i class="fa-solid fa-plane text-[10px]"></i>
                        <span>Offline</span>
                    </button>
                </div>
            </div>

            <!-- Connection Diagnostics -->
            <div class="grid grid-cols-3 gap-2 text-center">
                <div class="p-2 rounded-xl bg-slate-50 border border-slate-200/70">
                    <div class="text-[10px] font-semibold uppercase text-slate-400">Browser</div>
                    <div class="text-xs font-bold mt-0.5" :class="browserOnline ? 'text-emerald-600' : 'text-rose-600'" x-text="browserOnline ? 'Online' : 'Offline'"></div>
                </div>
                <div class="p-2 rounded-xl bg-slate-50 border border-slate-200/70">
                    <div class="text-[10px] font-semibold uppercase text-slate-400">Local DB</div>
                    <div class="text-xs font-bold mt-0.5" :class="dbConnected ? 'text-emerald-600' : 'text-rose-600'" x-text="dbConnected ? 'Ready' : 'Down'"></div>
                </div>
                <div class="p-2 rounded-xl bg-slate-50 border border-slate-200/70">
                    <div class="text-[10px] font-semibold uppercase text-slate-400">Cloud</div>
                    <div class="text-xs font-bold mt-0.5" :class="cloudStatusClass" x-text="cloudStatusText"></div>
                </div>
            </div>

            <!-- Feedback Message -->
            <template x-if="feedbackMessage">
                <div
                    class="px-3 py-2 rounded-xl text-xs font-medium border"
                    :class="feedbackError ? 'bg-rose-50 border-rose-200 text-rose-700' : 'bg-blue-50 border-blue-200 text-blue-700'"
                    x-text="feedbackMessage"
                ></div>
            </template>

            <!-- Sync Now & Queue Summary -->
            <div class="flex items-center justify-between gap-2 pt-1">
                <div class="text-xs text-slate-600">
                    <span class="font-bold text-slate-800" x-text="pendingCount"></span> pending
                    <template x-if="failedCount > 0">
                        <span class="text-rose-600 font-semibold">
                            &middot; <span x-text="failedCount"></span> failed
                        </span>
                    </template>
                    <template x-if="lastSyncedAt">
                        <div class="text-[10px] text-slate-400">Last sync: <span x-text="lastSyncedAt"></span></div>
                    </template>
                </div>

                <button
                    type="button"
                    @click="syncNow()"
                    :disabled="syncing || mode === 'offline' || !browserOnline"
                    class="px-3 py-1.5 rounded-lg text-xs font-semibold text-white bg-blue-600 hover:bg-blue-700 disabled:opacity-50 disabled:cursor-not-allowed transition inline-flex items-center gap-1.5 shadow-xs"
                >
                    <i class="fa-solid fa-arrows-rotate text-[11px]" :class="{ 'animate-spin': syncing }"></i>
                    <span x-text="syncing ? 'Syncing...' : 'Sync Now'"></span>
                </button>
            </div>

            <!-- Pending Queue List -->
            <div class="border-t border-slate-100 pt-3">
                <div class="flex items-center justify-between mb-2">
                    <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Pending Queue</span>
                    <template x-if="isAdmin && adminSyncUrl">
                        <a :href="adminSyncUrl" class="text-[11px] font-semibold text-blue-600 hover:underline">
                            Full Monitor &rarr;
                        </a>
                    </template>
                </div>

                <div class="max-h-48 overflow-y-auto space-y-1.5 pr-1">
                    <template x-if="recentItems.length === 0">
                        <div class="py-4 text-center text-xs text-slate-400">
                            <i class="fa-solid fa-circle-check text-emerald-500 mr-1"></i>
                            No pending items in queue.
                        </div>
                    </template>

                    <template x-for="item in recentItems" :key="item.source + '-' + item.id">
                        <div class="p-2 rounded-lg bg-slate-50 border border-slate-200/70 flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="text-xs font-semibold text-slate-800 truncate" x-text="item.type"></div>
                                <div class="text-[10px] text-slate-500 truncate">
                                    <span x-text="item.target"></span> &middot; <span x-text="item.created_at"></span>
                                </div>
                                <template x-if="item.error">
                                    <div class="text-[10px] text-rose-600 truncate mt-0.5" x-text="item.error"></div>
                                </template>
                            </div>
                            <span
                                class="px-1.5 py-0.5 text-[10px] font-bold uppercase rounded-md shrink-0"
                                :class="item.status === 'failed' || item.status === 'conflict' ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-700'"
                                x-text="item.status"
                            ></span>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>
</div>

@once
<script>
function onlineOfflineWidget(config) {
    return {
        open: false,
        loading: false,
        switchingMode: false,
        syncing: false,
        browserOnline: typeof navigator !== 'undefined' ? navigator.onLine : true,
        mode: 'auto',
        effectiveStatus: 'online',
        dbConnected: true,
        cloud: {
            firebase_configured: false,
            firestore_enabled: false,
            firebase_reachable: false,
            neon_configured: false,
            neon_reachable: false,
            any_reachable: false,
        },
        pendingCount: 0,
        failedCount: 0,
        lastSyncedAt: null,
        recentItems: [],
        feedbackMessage: '',
        feedbackError: false,
        pollTimer: null,

        init() {
            window.addEventListener('online', () => {
                this.browserOnline = true;
                this.fetchStatus(true);
            });
            window.addEventListener('offline', () => {
                this.browserOnline = false;
            });

            this.fetchStatus(false);

            this.pollTimer = setInterval(() => {
                if (document.visibilityState === 'visible') {
                    this.fetchStatus(false);
                }
            }, 30000);
        },

        togglePanel() {
            this.open = !this.open;
            if (this.open) {
                this.fetchStatus(false);
            }
        },

        get isEffectivelyOnline() {
            if (this.mode === 'offline') return false;
            if (!this.browserOnline) return false;
            return this.effectiveStatus === 'online';
        },

        get shortLabel() {
            if (this.mode === 'offline') return 'Offline (Manual)';
            if (!this.browserOnline || this.effectiveStatus === 'offline') return 'Offline';
            return this.mode === 'online' ? 'Online' : 'Online (Auto)';
        },

        get statusSubtitle() {
            if (this.mode === 'offline') return 'Manual Offline Mode: Local DB active, cloud sync paused';
            if (!this.browserOnline) return 'No browser network connection detected';
            if (this.effectiveStatus === 'offline') return 'Cloud/Server unreachable — queuing locally';
            return 'Connected and ready to sync';
        },

        get statusTooltip() {
            return `${this.shortLabel} — ${this.pendingCount} pending, ${this.failedCount} failed`;
        },

        get badgeClasses() {
            if (this.mode === 'offline') {
                return 'bg-amber-50 text-amber-800 border-amber-300 hover:bg-amber-100';
            }
            if (!this.isEffectivelyOnline) {
                return 'bg-rose-50 text-rose-700 border-rose-300 hover:bg-rose-100';
            }
            return 'bg-emerald-50 text-emerald-700 border-emerald-300 hover:bg-emerald-100';
        },

        get dotClass() {
            if (this.mode === 'offline') return 'bg-amber-500';
            if (!this.isEffectivelyOnline) return 'bg-rose-500';
            return 'bg-emerald-500';
        },

        get cloudStatusText() {
            if (this.mode === 'offline') return 'Paused';
            if (!this.cloud.firebase_configured && !this.cloud.neon_configured) return 'Local Only';
            return this.cloud.any_reachable ? 'Connected' : 'Unreachable';
        },

        get cloudStatusClass() {
            if (this.mode === 'offline') return 'text-amber-600';
            if (!this.cloud.firebase_configured && !this.cloud.neon_configured) return 'text-slate-600';
            return this.cloud.any_reachable ? 'text-emerald-600' : 'text-rose-600';
        },

        applyStatusPayload(data) {
            if (!data || !data.queue) return;
            this.mode = data.mode || 'auto';
            this.effectiveStatus = data.effective_status || 'offline';
            this.dbConnected = Boolean(data.local_db && data.local_db.connected);
            this.cloud = data.cloud || this.cloud;
            this.pendingCount = Number(data.queue.total_pending || 0);
            this.failedCount = Number(data.queue.total_failed || 0);
            this.lastSyncedAt = data.queue.last_synced_at || null;
            this.recentItems = Array.isArray(data.queue.recent_items) ? data.queue.recent_items : [];
        },

        async fetchStatus(force = false) {
            this.loading = true;
            try {
                const url = force ? `${config.statusUrl}?force=1` : config.statusUrl;
                const res = await fetch(url, {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin',
                });
                if (res.ok) {
                    const data = await res.json();
                    this.applyStatusPayload(data);
                }
            } catch (err) {
                this.effectiveStatus = 'offline';
            } finally {
                this.loading = false;
            }
        },

        async setMode(newMode) {
            this.switchingMode = true;
            this.feedbackMessage = '';
            this.feedbackError = false;
            try {
                const res = await fetch(config.modeUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': config.csrfToken,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ mode: newMode }),
                });
                const data = await res.json();
                if (!res.ok) {
                    this.feedbackError = true;
                    this.feedbackMessage = data.message || 'Could not update mode.';
                    return;
                }
                if (data.status) {
                    this.applyStatusPayload(data.status);
                }
                this.feedbackMessage = data.message || '';
            } catch (err) {
                this.feedbackError = true;
                this.feedbackMessage = 'Failed to update mode while server is unreachable.';
            } finally {
                this.switchingMode = false;
            }
        },

        async syncNow() {
            this.syncing = true;
            this.feedbackMessage = '';
            this.feedbackError = false;
            try {
                const res = await fetch(config.syncUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': config.csrfToken,
                    },
                    credentials: 'same-origin',
                });
                const data = await res.json();
                if (!res.ok || data.ok === false) {
                    this.feedbackError = true;
                }
                this.feedbackMessage = data.message || 'Sync finished.';
                if (data.status) {
                    this.applyStatusPayload(data.status);
                }
            } catch (err) {
                this.feedbackError = true;
                this.feedbackMessage = 'Sync failed: unable to reach server.';
            } finally {
                this.syncing = false;
            }
        }
    };
}
</script>
@endonce
