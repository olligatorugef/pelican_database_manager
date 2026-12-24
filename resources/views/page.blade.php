@php
    $t = fn (string $key, array $params = []) => __('database-manager::strings.' . $key, $params);
    $tc = fn (string $key, int $count, array $params = []) => trans_choice('database-manager::strings.' . $key, $count, $params + ['count' => $count]);
    $databases = $this->databases();
    $database = $this->database();
    $tables = $this->tableList();
    $write = $this->canWrite();
    $size = fn ($bytes) => \Illuminate\Support\Number::fileSize((int) $bytes, precision: 1);
    $tabs = $this->tableName
        ? ['browse' => ['tabler-table', 'views.browse'], 'structure' => ['tabler-columns', 'views.structure'], 'indexes' => ['tabler-list-search', 'views.indexes'], 'foreign' => ['tabler-link', 'views.foreign'], 'sql' => ['tabler-terminal-2', 'views.sql'], 'export' => ['tabler-download', 'views.export']]
        : ['tables' => ['tabler-layout-list', 'views.tables'], 'sql' => ['tabler-terminal-2', 'views.sql'], 'import' => ['tabler-upload', 'views.import'], 'export' => ['tabler-download', 'views.export'], 'info' => ['tabler-info-circle', 'views.info']];
    // Hide what the user's permissions do not allow.
    $tabs = array_filter($tabs, fn ($v, $k) => match ($k) { 'sql' => $this->canSql(), 'import' => $this->canImport(), 'export' => $this->canExport(), default => true }, ARRAY_FILTER_USE_BOTH);
@endphp

<x-filament-panels::page>
    <style>
        .dm { --dm-border: rgba(127, 127, 127, .22); --dm-muted: rgb(113, 113, 122); --dm-soft: rgba(127, 127, 127, .06); display: grid; grid-template-columns: 16rem minmax(0, 1fr); gap: 1rem; align-items: start; }
        @media (max-width: 1024px) { .dm { grid-template-columns: minmax(0, 1fr); } }
        .dm-side { border: 1px solid var(--dm-border); border-radius: .875rem; background: var(--dm-soft); display: flex; flex-direction: column; position: sticky; top: 5rem; max-height: calc(100vh - 6.5rem); overflow: hidden; }
        @media (max-width: 1024px) { .dm-side { position: static; max-height: 22rem; } }
        .dm-side-head { padding: .75rem; border-bottom: 1px solid var(--dm-border); display: flex; flex-direction: column; gap: .5rem; }
        .dm-side select, .dm-input, .dm-select { width: 100%; border-radius: .5rem; border: 1px solid var(--dm-border); background: transparent; padding: .4rem .6rem; font-size: .8125rem; color: inherit; }
        .dm-side select option, .dm-select option { color: #111; }
        .dm-list { overflow-y: auto; padding: .375rem; display: flex; flex-direction: column; gap: 1px; }
        .dm-item { display: flex; align-items: center; gap: .5rem; width: 100%; text-align: left; padding: .375rem .5rem; border-radius: .5rem; font-size: .8125rem; }
        .dm-item:hover { background: rgba(127, 127, 127, .12); }
        .dm-item.on { background: color-mix(in oklab, var(--primary-500) 18%, transparent); font-weight: 600; }
        .dm-item span.n { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dm-item small { color: var(--dm-muted); font-size: .6875rem; font-variant-numeric: tabular-nums; }
        .dm-main { display: flex; flex-direction: column; gap: 1rem; min-width: 0; }
        .dm-head { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; justify-content: space-between; }
        .dm-crumb { display: flex; flex-wrap: wrap; align-items: center; gap: .375rem; font-size: .9375rem; }
        .dm-crumb button { font-weight: 600; }
        .dm-crumb button:hover { text-decoration: underline; }
        .dm-chip { display: inline-flex; align-items: center; gap: .3rem; padding: .15rem .55rem; border-radius: 9999px; font-size: .6875rem; border: 1px solid var(--dm-border); color: var(--dm-muted); }
        .dm-tabs { display: flex; flex-wrap: wrap; gap: .25rem; border-bottom: 1px solid var(--dm-border); }
        .dm-tab { display: inline-flex; align-items: center; gap: .4rem; padding: .55rem .85rem; font-size: .8125rem; border-bottom: 2px solid transparent; margin-bottom: -1px; color: var(--dm-muted); }
        .dm-tab:hover { color: inherit; }
        .dm-tab.on { border-color: var(--primary-500); color: inherit; font-weight: 600; }
        .dm-card { border: 1px solid var(--dm-border); border-radius: .875rem; padding: 1rem 1.125rem; background: var(--dm-soft); display: flex; flex-direction: column; gap: .875rem; }
        .dm-card h3 { font-size: .9375rem; font-weight: 600; }
        .dm-muted { color: var(--dm-muted); font-size: .8125rem; line-height: 1.45; }
        .dm-row { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
        .dm-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); gap: .875rem 1rem; }
        .dm-field { display: flex; flex-direction: column; gap: .3rem; font-size: .8125rem; }
        .dm-field > span { font-weight: 500; }
        .dm-check { display: flex; gap: .5rem; align-items: center; font-size: .8125rem; }
        .dm-result { border: 1px solid var(--dm-border); border-radius: .75rem; overflow: hidden; }
        .dm-result-head { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: space-between; padding: .5rem .75rem; background: rgba(127, 127, 127, .08); font-size: .75rem; }
        .dm-result-head code { font-size: .75rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 70%; }
        .dm-scroll { overflow: auto; max-height: 28rem; }
        .dm-grid-table { border-collapse: collapse; width: 100%; font-size: .75rem; }
        .dm-grid-table th { position: sticky; top: 0; background: rgb(39 39 42); color: #fff; text-align: left; font-weight: 600; padding: .4rem .6rem; white-space: nowrap; }
        .dm-grid-table td { padding: .35rem .6rem; border-top: 1px solid var(--dm-border); white-space: nowrap; max-width: 28rem; overflow: hidden; text-overflow: ellipsis; font-family: ui-monospace, monospace; }
        .dm-grid-table tr:nth-child(even) td { background: rgba(127, 127, 127, .05); }
        .dm-null { color: var(--dm-muted); font-style: italic; }
        .dm-err { color: rgb(239 68 68); font-size: .8125rem; padding: .625rem .75rem; font-family: ui-monospace, monospace; white-space: pre-wrap; }
        .dm-ok { color: rgb(34 197 94); font-size: .8125rem; padding: .625rem .75rem; }
        .dm-alert { border: 1px solid rgba(239, 68, 68, .4); background: rgba(239, 68, 68, .08); border-radius: .75rem; padding: .875rem 1rem; font-size: .8125rem; display: flex; gap: .75rem; }
        .dm-history { display: flex; flex-direction: column; gap: .25rem; max-height: 16rem; overflow-y: auto; }
        .dm-history button { text-align: left; font-family: ui-monospace, monospace; font-size: .7rem; padding: .35rem .5rem; border-radius: .375rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dm-history button:hover { background: rgba(127, 127, 127, .12); }
        .dm-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); gap: .75rem; }
        .dm-stat { border: 1px solid var(--dm-border); border-radius: .75rem; padding: .75rem .875rem; }
        .dm-stat small { color: var(--dm-muted); font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; }
        .dm-stat div { font-size: 1.125rem; font-weight: 600; margin-top: .15rem; font-variant-numeric: tabular-nums; }
        .dm-pre { font-family: ui-monospace, monospace; font-size: .72rem; white-space: pre-wrap; word-break: break-all; }
        .dm-sql-layout { display: grid; grid-template-columns: minmax(0, 1fr) 16rem; gap: 1rem; align-items: start; }
        @media (max-width: 1280px) { .dm-sql-layout { grid-template-columns: minmax(0, 1fr); } }
    </style>

    @if ($databases->isEmpty())
        <div class="dm-card" style="align-items:center;text-align:center;padding:3rem 1rem">
            <x-filament::icon icon="tabler-database-off" style="width:2.5rem;height:2.5rem;color:var(--dm-muted)" />
            <h3>{{ $t('no_databases') }}</h3>
            <p class="dm-muted">{{ $t('no_databases_desc') }}</p>
        </div>
    @else
        <div class="dm">
            {{-- Sidebar: database and tables --}}
            <aside class="dm-side" x-data="{ filter: '' }">
                <div class="dm-side-head">
                    <select wire:change="selectDatabase($event.target.value)" aria-label="{{ $t('database') }}">
                        @foreach ($databases as $db)
                            <option value="{{ $db->id }}" @selected($db->id === $this->databaseId)>{{ $db->database }}</option>
                        @endforeach
                    </select>
                    @if ($tables)
                        <input type="search" class="dm-input" x-model="filter" placeholder="{{ $t('filter_tables') }}">
                    @endif
                </div>
                <div class="dm-list">
                    <a href="{{ $this->viewUrl(null, 'tables') }}" wire:navigate class="dm-item {{ !$this->tableName && $this->tab === 'tables' ? 'on' : '' }}">
                        <x-filament::icon icon="tabler-layout-list" style="width:1rem;height:1rem" />
                        <span class="n">{{ $t('views.tables') }}</span>
                        <small>{{ count($tables) }}</small>
                    </a>
                    @foreach ($tables as $tbl)
                        <a href="{{ $this->viewUrl($tbl['name'], in_array($this->tab, ['structure', 'indexes', 'foreign'], true) ? $this->tab : 'browse') }}" wire:navigate wire:key="side-{{ md5($tbl['name']) }}"
                                class="dm-item {{ $this->tableName === $tbl['name'] ? 'on' : '' }}"
                                x-show="!filter || {{ \Illuminate\Support\Js::from(mb_strtolower($tbl['name'])) }}.includes(filter.toLowerCase())"
                                title="{{ $tbl['name'] }}">
                            <x-filament::icon :icon="$tbl['type'] === 'VIEW' ? 'tabler-eye' : 'tabler-table'" style="width:1rem;height:1rem;opacity:.7" />
                            <span class="n">{{ $tbl['name'] }}</span>
                            @if ($tbl['type'] !== 'VIEW')
                                <small>{{ \Illuminate\Support\Number::abbreviate((int) $tbl['rows_estimate']) }}</small>
                            @endif
                        </a>
                    @endforeach
                </div>
            </aside>

            <div class="dm-main">
                {{-- Header --}}
                <div class="dm-head">
                    <div class="dm-crumb">
                        <x-filament::icon icon="tabler-database" style="width:1.15rem;height:1.15rem;color:var(--primary-500)" />
                        <a href="{{ $this->viewUrl(null, 'tables') }}" wire:navigate style="font-weight:600">{{ $database?->database }}</a>
                        @if ($this->tableName)
                            <x-filament::icon icon="tabler-chevron-right" style="width:.9rem;height:.9rem;opacity:.5" />
                            <span style="font-weight:600">{{ $this->tableName }}</span>
                        @endif
                    </div>
                    <div class="dm-row">
                        <span class="dm-chip"><x-filament::icon icon="tabler-server-2" style="width:.8rem;height:.8rem" /> {{ $database?->host?->name }}</span>
                        <span class="dm-chip"><x-filament::icon icon="tabler-user" style="width:.8rem;height:.8rem" /> {{ $database?->username }}</span>
                        <span class="dm-chip" style="{{ $write ? '' : 'border-color:rgba(234,179,8,.5);color:rgb(234,179,8)' }}">
                            <x-filament::icon :icon="$write ? 'tabler-pencil' : 'tabler-lock'" style="width:.8rem;height:.8rem" />
                            {{ $write ? $t('read_write') : $t('read_only') }}
                        </span>
                    </div>
                </div>

                @if ($this->connectionError)
                    <div class="dm-alert">
                        <x-filament::icon icon="tabler-plug-connected-x" style="width:1.5rem;height:1.5rem;color:rgb(239 68 68);flex:none" />
                        <div>
                            <div style="font-weight:600;margin-bottom:.25rem">{{ $t('errors.connection') }}</div>
                            <div>{{ $this->connectionError }}</div>
                            <div style="margin-top:.5rem"><x-filament::button size="xs" color="gray" wire:click="selectDatabase({{ (int) $this->databaseId }})" icon="tabler-refresh">{{ $t('retry') }}</x-filament::button></div>
                        </div>
                    </div>
                @else
                    <nav class="dm-tabs">
                        @foreach ($tabs as $key => [$icon, $label])
                            @if (in_array($key, ['tables', 'browse', 'structure', 'indexes', 'foreign'], true))
                                <a href="{{ $this->viewUrl($key === 'tables' ? null : $this->tableName, $key) }}" wire:navigate class="dm-tab {{ $this->tab === $key ? 'on' : '' }}">
                                    <x-filament::icon :icon="$icon" style="width:1rem;height:1rem" /> {{ $t($label) }}
                                </a>
                            @else
                                <button type="button" class="dm-tab {{ $this->tab === $key ? 'on' : '' }}" wire:click="show('{{ $key }}')">
                                    <x-filament::icon :icon="$icon" style="width:1rem;height:1rem" /> {{ $t($label) }}
                                </button>
                            @endif
                        @endforeach
                        @if ($this->tableName)
                            <a href="{{ $this->viewUrl(null, 'tables') }}" wire:navigate class="dm-tab" style="margin-left:auto">
                                <x-filament::icon icon="tabler-arrow-left" style="width:1rem;height:1rem" /> {{ $t('all_tables') }}
                            </a>
                        @endif
                    </nav>

                    @if ($this->isTableView())
                        <div wire:key="table-{{ $this->tab }}-{{ md5((string) $this->tableName) }}-{{ $this->databaseId }}">
                            {{ $this->table }}
                        </div>

                    @elseif ($this->tab === 'sql')
                        <div class="dm-sql-layout">
                            <div style="display:flex;flex-direction:column;gap:.75rem;min-width:0">
                                <div class="dm-card" x-data x-on:keydown.ctrl.enter.prevent="$wire.runSql()" x-on:keydown.meta.enter.prevent="$wire.runSql()">
                                    <div class="dm-row" style="justify-content:space-between">
                                        <div class="dm-row">
                                            @foreach (['select', 'insert', 'update', 'delete', 'count', 'create'] as $snippet)
                                                <x-filament::button size="xs" color="gray" outlined wire:click="useSnippet('{{ $snippet }}')">{{ strtoupper($snippet === 'create' ? 'create' : $snippet) }}</x-filament::button>
                                            @endforeach
                                        </div>
                                        @unless ($write)
                                            <span class="dm-chip"><x-filament::icon icon="tabler-lock" style="width:.8rem;height:.8rem" /> {{ $t('sql.read_only_hint') }}</span>
                                        @endunless
                                    </div>
                                    {{ $this->sqlForm }}
                                    <div class="dm-row" style="justify-content:space-between">
                                        <span class="dm-muted">{{ $t('sql.hint') }}</span>
                                        <x-filament::button wire:click="runSql" icon="tabler-player-play" wire:loading.attr="disabled" wire:target="runSql">
                                            <span wire:loading.remove wire:target="runSql">{{ $t('sql.run') }}</span>
                                            <span wire:loading wire:target="runSql">{{ $t('sql.running') }}</span>
                                        </x-filament::button>
                                    </div>
                                </div>

                                @if ($this->sqlSummary)
                                    <div class="dm-muted">{{ $this->sqlSummary }}</div>
                                @endif

                                @foreach ($this->sqlResults as $i => $result)
                                    <div class="dm-result" wire:key="res-{{ $i }}-{{ md5(json_encode($result['sql'] ?? '')) }}">
                                        @if (($result['type'] ?? '') !== 'note')
                                            <div class="dm-result-head">
                                                <code title="{{ $result['sql'] }}">{{ \Illuminate\Support\Str::limit(preg_replace('/\s+/', ' ', $result['sql']), 160) }}</code>
                                                <span class="dm-muted" style="font-size:.7rem">
                                                    @if (($result['type'] ?? '') === 'rows') {{ $tc('sql.rows', $result['count']) }}{{ $result['truncated'] ? ' · ' . $t('sql.truncated') : '' }} · @endif
                                                    {{ $result['time_ms'] ?? 0 }} ms
                                                </span>
                                            </div>
                                        @endif
                                        @switch($result['type'] ?? '')
                                            @case('rows')
                                                @if ($result['rows'])
                                                    <div class="dm-scroll">
                                                        <table class="dm-grid-table">
                                                            <thead><tr>@foreach ($result['columns'] as $col)<th>{{ $col }}</th>@endforeach</tr></thead>
                                                            <tbody>
                                                                @foreach ($result['rows'] as $row)
                                                                    <tr>@foreach ($row as $cell)<td title="{{ is_string($cell) ? \Illuminate\Support\Str::limit($cell, 500) : $cell }}">@if ($cell === null)<span class="dm-null">NULL</span>@else{{ \Illuminate\Support\Str::limit((string) $cell, 200) }}@endif</td>@endforeach</tr>
                                                                @endforeach
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                @else
                                                    <div class="dm-ok" style="color:var(--dm-muted)">{{ $t('sql.no_rows') }}</div>
                                                @endif
                                                @break
                                            @case('affected')
                                                <div class="dm-ok">✓ {{ $tc('sql.affected', (int) $result['affected']) }}@if ($result['insert_id'] && $result['insert_id'] !== '0') · {{ $t('sql.insert_id', ['id' => $result['insert_id']]) }}@endif</div>
                                                @break
                                            @case('note')
                                                <div class="dm-muted" style="padding:.625rem .75rem">{{ $result['message'] }}</div>
                                                @break
                                            @default
                                                <div class="dm-err">{{ $result['error'] ?? '' }}</div>
                                        @endswitch
                                    </div>
                                @endforeach
                            </div>

                            <div class="dm-card">
                                <div class="dm-row" style="justify-content:space-between">
                                    <h3>{{ $t('sql.history') }}</h3>
                                    @if ($this->history())
                                        <x-filament::link size="xs" color="gray" tag="button" wire:click="clearHistory">{{ $t('sql.clear') }}</x-filament::link>
                                    @endif
                                </div>
                                <div class="dm-history">
                                    @forelse ($this->history() as $i => $entry)
                                        <button type="button" wire:click="useHistory({{ $i }})" title="{{ $entry['at'] }} — {{ \Illuminate\Support\Str::limit($entry['sql'], 400) }}">
                                            <span style="color:{{ $entry['ok'] ? 'rgb(34 197 94)' : 'rgb(239 68 68)' }}">●</span> {{ \Illuminate\Support\Str::limit(preg_replace('/\s+/', ' ', $entry['sql']), 80) }}
                                        </button>
                                    @empty
                                        <p class="dm-muted">{{ $t('sql.no_history') }}</p>
                                    @endforelse
                                </div>
                            </div>
                        </div>

                    @elseif ($this->tab === 'import')
                        <div class="dm-card">
                            <h3>{{ $t('import.title') }}</h3>
                            @unless ($write)
                                <p class="dm-muted">{{ $t('errors.no_write') }}</p>
                            @else
                                <p class="dm-muted">{{ $t('import.desc', ['size' => min((int) config('database-manager.max_import_mb', 64), $this->uploadLimitMb())]) }}</p>
                                <div class="dm-grid">
                                    <label class="dm-field">
                                        <span>{{ $t('import.file') }}</span>
                                        <input type="file" wire:model="importFile" accept=".sql,.gz,.csv,.txt" class="dm-input">
                                        <div wire:loading wire:target="importFile" class="dm-muted">{{ $t('import.uploading') }}</div>
                                        @error('importFile') <span style="color:rgb(239 68 68);font-size:.75rem">{{ $message }}</span> @enderror
                                    </label>
                                    <label class="dm-field">
                                        <span>{{ $t('import.format') }}</span>
                                        <select class="dm-select" wire:model.live="importFormat">
                                            <option value="sql">SQL (.sql, .sql.gz)</option>
                                            <option value="csv">CSV</option>
                                        </select>
                                    </label>
                                </div>
                                @if ($this->importFormat === 'csv')
                                    <div class="dm-grid">
                                        <label class="dm-field">
                                            <span>{{ $t('import.table') }}</span>
                                            <select class="dm-select" wire:model="importTable">
                                                <option value="">—</option>
                                                @foreach ($tables as $tbl)
                                                    @if ($tbl['type'] !== 'VIEW')<option value="{{ $tbl['name'] }}">{{ $tbl['name'] }}</option>@endif
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="dm-field">
                                            <span>{{ $t('export.separator') }}</span>
                                            <select class="dm-select" wire:model="importSeparator">
                                                <option value="auto">{{ $t('import.auto') }}</option>
                                                <option value="comma">,</option>
                                                <option value="semicolon">;</option>
                                                <option value="tab">Tab</option>
                                            </select>
                                        </label>
                                    </div>
                                    <label class="dm-check"><input type="checkbox" wire:model="importHeader"> {{ $t('import.header') }}</label>
                                @else
                                    <label class="dm-check"><input type="checkbox" wire:model="importNoForeignChecks"> {{ $t('import.no_fk') }}</label>
                                @endif
                                <label class="dm-check"><input type="checkbox" wire:model="importStopOnError"> {{ $t('import.stop_on_error') }}</label>
                                <div>
                                    <x-filament::button wire:click="runImport" icon="tabler-upload" wire:loading.attr="disabled" wire:target="runImport,importFile">
                                        <span wire:loading.remove wire:target="runImport">{{ $t('import.run') }}</span>
                                        <span wire:loading wire:target="runImport">{{ $t('import.running') }}</span>
                                    </x-filament::button>
                                </div>
                            @endunless
                        </div>

                        @if ($this->importReport)
                            <div class="dm-card">
                                <h3>{{ $t('import.report') }}</h3>
                                <div class="dm-stats">
                                    <div class="dm-stat"><small>{{ !empty($this->importReport['rows']) ? $t('import.rows_done') : $t('import.statements_done') }}</small><div style="color:rgb(34 197 94)">{{ number_format($this->importReport['executed']) }}</div></div>
                                    <div class="dm-stat"><small>{{ $t('import.errors') }}</small><div style="{{ $this->importReport['failed'] ? 'color:rgb(239 68 68)' : '' }}">{{ $this->importReport['failed'] }}</div></div>
                                    <div class="dm-stat"><small>{{ $t('import.duration') }}</small><div>{{ number_format($this->importReport['time_ms'] / 1000, 2) }} s</div></div>
                                </div>
                                @foreach ($this->importReport['errors'] as $error)
                                    <div class="dm-err" style="padding:0">{{ $error }}</div>
                                @endforeach
                            </div>
                        @endif

                    @elseif ($this->tab === 'export')
                        <div class="dm-card">
                            <h3>{{ $t('export.title') }}</h3>
                            <div class="dm-row">
                                @foreach (['sql' => 'SQL', 'csv' => 'CSV', 'json' => 'JSON'] as $format => $label)
                                    <x-filament::button size="sm" :color="$this->exportFormat === $format ? 'primary' : 'gray'" :outlined="$this->exportFormat !== $format" wire:click="$set('exportFormat', '{{ $format }}')">{{ $label }}</x-filament::button>
                                @endforeach
                            </div>

                            @if ($this->exportFormat === 'sql')
                                <div class="dm-field">
                                    <div class="dm-row" style="justify-content:space-between">
                                        <span style="font-weight:500">{{ $t('export.tables') }}</span>
                                        <span class="dm-row">
                                            <x-filament::link size="xs" tag="button" wire:click="$set('exportTables', {{ \Illuminate\Support\Js::from(array_column($tables, 'name')) }})">{{ $t('export.all') }}</x-filament::link>
                                            <x-filament::link size="xs" color="gray" tag="button" wire:click="$set('exportTables', [])">{{ $t('export.none') }}</x-filament::link>
                                        </span>
                                    </div>
                                    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(13rem,1fr));gap:.35rem;max-height:14rem;overflow-y:auto;border:1px solid var(--dm-border);border-radius:.5rem;padding:.5rem">
                                        @foreach ($tables as $tbl)
                                            <label class="dm-check" wire:key="ex-{{ md5($tbl['name']) }}"><input type="checkbox" wire:model="exportTables" value="{{ $tbl['name'] }}"> {{ $tbl['name'] }}</label>
                                        @endforeach
                                    </div>
                                    <span class="dm-muted">{{ $t('export.tables_hint') }}</span>
                                </div>
                                <div class="dm-row" style="gap:1.25rem">
                                    <label class="dm-check"><input type="checkbox" wire:model="exportStructure"> {{ $t('export.structure') }}</label>
                                    <label class="dm-check"><input type="checkbox" wire:model="exportData"> {{ $t('export.data') }}</label>
                                    <label class="dm-check"><input type="checkbox" wire:model="exportDrop"> DROP TABLE IF EXISTS</label>
                                    <label class="dm-check"><input type="checkbox" wire:model="exportGzip"> {{ $t('export.gzip') }}</label>
                                </div>
                            @else
                                <div class="dm-grid">
                                    <label class="dm-field">
                                        <span>{{ $t('import.table') }}</span>
                                        <select class="dm-select" wire:model="exportTable">
                                            <option value="">—</option>
                                            @foreach ($tables as $tbl)<option value="{{ $tbl['name'] }}">{{ $tbl['name'] }}</option>@endforeach
                                        </select>
                                    </label>
                                    @if ($this->exportFormat === 'csv')
                                        <label class="dm-field">
                                            <span>{{ $t('export.separator') }}</span>
                                            <select class="dm-select" wire:model="exportSeparator">
                                                <option value="comma">, ({{ $t('export.comma') }})</option>
                                                <option value="semicolon">; (Excel FR)</option>
                                                <option value="tab">Tab</option>
                                            </select>
                                        </label>
                                    @endif
                                </div>
                                <label class="dm-check"><input type="checkbox" wire:model="exportGzip"> {{ $t('export.gzip') }}</label>
                            @endif
                            <div>
                                <x-filament::button wire:click="startExport" icon="tabler-download">{{ $t('export.run') }}</x-filament::button>
                            </div>
                        </div>

                    @elseif ($this->tab === 'info')
                        @php $info = $this->info(); @endphp
                        @if (isset($info['error']))
                            <div class="dm-alert">{{ $info['error'] }}</div>
                        @else
                            <div class="dm-stats">
                                <div class="dm-stat"><small>{{ $t('info.server') }}</small><div style="font-size:.9rem">{{ $info['version'] }}</div></div>
                                <div class="dm-stat"><small>{{ $t('views.tables') }}</small><div>{{ $info['tables'] }}</div></div>
                                <div class="dm-stat"><small>{{ $t('info.data') }}</small><div>{{ $size($info['data_size']) }}</div></div>
                                <div class="dm-stat"><small>{{ $t('info.indexes') }}</small><div>{{ $size($info['index_size']) }}</div></div>
                                <div class="dm-stat"><small>{{ $t('tables.collation') }}</small><div style="font-size:.85rem">{{ $info['collation'] }}</div></div>
                            </div>
                            <div class="dm-grid">
                                <div class="dm-card">
                                    <h3>{{ $t('info.connection') }}</h3>
                                    <table class="dm-grid-table" style="font-size:.78rem">
                                        <tr><td>{{ $t('info.host') }}</td><td>{{ $database->host?->host }}:{{ $database->host?->port }}</td></tr>
                                        <tr><td>{{ $t('database') }}</td><td>{{ $database->database }}</td></tr>
                                        <tr><td>{{ $t('info.user') }}</td><td>{{ $database->username }}</td></tr>
                                        <tr><td>{{ $t('info.remote') }}</td><td>{{ $database->remote }}</td></tr>
                                        <tr><td>{{ $t('info.max_connections') }}</td><td>{{ $database->max_connections ?: '∞' }}</td></tr>
                                    </table>
                                </div>
                                <div class="dm-card">
                                    <h3>{{ $t('info.grants') }}</h3>
                                    @foreach ($info['grants'] as $grant)<div class="dm-pre">{{ $grant }}</div>@endforeach
                                </div>
                            </div>
                            <div class="dm-grid">
                                <div class="dm-card">
                                    <h3>{{ $t('info.triggers') }} ({{ count($info['triggers']) }})</h3>
                                    @forelse ($info['triggers'] as $trigger)
                                        <div><b style="font-size:.8rem">{{ $trigger['name'] }}</b> <span class="dm-chip">{{ $trigger['timing'] }} {{ $trigger['event'] }}</span> <span class="dm-muted">{{ $trigger['table_name'] }}</span></div>
                                    @empty
                                        <p class="dm-muted">—</p>
                                    @endforelse
                                </div>
                                <div class="dm-card">
                                    <h3>{{ $t('info.routines') }} ({{ count($info['routines']) }})</h3>
                                    @forelse ($info['routines'] as $routine)
                                        <div><b style="font-size:.8rem">{{ $routine['name'] }}</b> <span class="dm-chip">{{ $routine['type'] }}</span></div>
                                    @empty
                                        <p class="dm-muted">—</p>
                                    @endforelse
                                </div>
                            </div>
                            @if ($info['processes'])
                                <div class="dm-card">
                                    <h3>{{ $t('info.processes') }}</h3>
                                    <div class="dm-scroll">
                                        <table class="dm-grid-table">
                                            <thead><tr>@foreach (array_keys($info['processes'][0]) as $col)<th>{{ $col }}</th>@endforeach</tr></thead>
                                            <tbody>@foreach ($info['processes'] as $p)<tr>@foreach ($p as $v)<td>{{ \Illuminate\Support\Str::limit((string) $v, 120) }}</td>@endforeach</tr>@endforeach</tbody>
                                        </table>
                                    </div>
                                </div>
                            @endif
                        @endif
                    @endif
                @endif
            </div>
        </div>
    @endif

</x-filament-panels::page>
