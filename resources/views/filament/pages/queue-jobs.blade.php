<x-filament-panels::page>
    <div style="display:flex;gap:8px;margin-bottom:16px;">
        <button
            type="button"
            wire:click="switchTab('pending')"
            style="padding:7px 16px;border-radius:8px;font-size:14px;font-weight:500;cursor:pointer;border:1px solid {{ $tab === 'pending' ? '#2563eb' : '#d1d5db' }};background:{{ $tab === 'pending' ? '#2563eb' : '#ffffff' }};color:{{ $tab === 'pending' ? '#ffffff' : '#374151' }};"
        >
            待执行 / 执行中 ({{ $this->pendingCount }})
        </button>
        <button
            type="button"
            wire:click="switchTab('failed')"
            style="padding:7px 16px;border-radius:8px;font-size:14px;font-weight:500;cursor:pointer;border:1px solid {{ $tab === 'failed' ? '#dc2626' : '#d1d5db' }};background:{{ $tab === 'failed' ? '#dc2626' : '#ffffff' }};color:{{ $tab === 'failed' ? '#ffffff' : ($this->failedCount > 0 ? '#dc2626' : '#374151') }};"
        >
            失败任务 ({{ $this->failedCount }})
        </button>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
