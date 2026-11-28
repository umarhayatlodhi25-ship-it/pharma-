@extends('layouts.app')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Firebase Asynchronous Sync Monitor</h1>
            <p class="text-sm text-slate-500">
                MariaDB is authoritative. Cloud sync status:
                <span class="font-semibold {{ $firestoreEnabled ? 'text-emerald-600' : 'text-amber-600' }}">
                    {{ $firestoreEnabled ? 'ENABLED' : 'DISABLED (Local Outbox Queuing Only)' }}
                </span>
                @if($lastSyncedAt)
                    &middot; Last synced: {{ \Carbon\Carbon::parse($lastSyncedAt)->diffForHumans() }}
                @endif
            </p>
        </div>

        @if($counts['failed'] > 0)
        <form action="{{ route('admin.firebase-sync.retry-all') }}" method="POST">
            @csrf
            <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold rounded-lg shadow-xs">
                Retry All Failed ({{ $counts['failed'] }})
            </button>
        </form>
        @endif
    </div>

    <div class="grid grid-cols-2 md:grid-cols-6 gap-4">
        @foreach(['pending' => 'slate', 'processing' => 'blue', 'synced' => 'emerald', 'retry' => 'amber', 'failed' => 'rose', 'conflict' => 'purple'] as $key => $color)
            <a href="{{ route('admin.firebase-sync.index', ['status' => $key]) }}" class="bg-white p-4 rounded-xl border border-slate-200 shadow-xs hover:border-blue-400 transition">
                <p class="text-xs font-semibold uppercase text-slate-400">{{ $key }}</p>
                <p class="text-2xl font-bold text-{{ $color }}-600 mt-1">{{ $counts[$key] }}</p>
            </a>
        @endforeach
    </div>

    <div class="bg-white rounded-xl border border-slate-200 shadow-xs overflow-x-auto">
        <table class="w-full text-sm text-left">
            <thead class="bg-slate-50 text-slate-600 text-xs uppercase border-b border-slate-200">
                <tr>
                    <th class="px-4 py-3">Event</th>
                    <th class="px-4 py-3">Aggregate</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Attempts</th>
                    <th class="px-4 py-3">Sanitized Error</th>
                    <th class="px-4 py-3 text-right">Action</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($events as $event)
                <tr>
                    <td class="px-4 py-3">
                        <div class="font-semibold text-slate-800">{{ $event->event_type }}</div>
                        <div class="text-xs text-slate-400 font-mono">{{ $event->event_id }}</div>
                    </td>
                    <td class="px-4 py-3">
                        <div class="text-slate-700">{{ $event->aggregate_type }}</div>
                        <div class="text-xs text-slate-400 font-mono">{{ $event->aggregate_uuid }}</div>
                    </td>
                    <td class="px-4 py-3">
                        <span class="px-2 py-1 text-xs font-bold rounded-full bg-slate-100 text-slate-700 uppercase">{{ $event->status }}</span>
                    </td>
                    <td class="px-4 py-3">{{ $event->attempts }} / {{ $event->max_attempts }}</td>
                    <td class="px-4 py-3 text-xs text-rose-600 max-w-xs truncate">{{ $event->last_error ?: '—' }}</td>
                    <td class="px-4 py-3 text-right">
                        @if(in_array($event->status, ['failed', 'retry'], true))
                        <form action="{{ route('admin.firebase-sync.retry', $event->id) }}" method="POST" class="inline">
                            @csrf
                            <button type="submit" class="px-3 py-1 bg-amber-500 hover:bg-amber-600 text-white text-xs font-semibold rounded-md">
                                Retry
                            </button>
                        </form>
                        @endif
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" class="px-4 py-8 text-center text-slate-400">No Firebase sync events recorded.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $events->links() }}</div>
</div>
@endsection

