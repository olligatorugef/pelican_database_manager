<?php

namespace Xolli\DatabaseManager\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Database;
use App\Models\Server;
use App\Models\User;
use App\Traits\Filament\BlockAccessInConflict;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Number;
use Livewire\Attributes\Url as QueryString;
use Livewire\WithFileUploads;
use PDOException;
use RuntimeException;
use Throwable;
use Xolli\DatabaseManager\Support\Permissions;
use Xolli\DatabaseManager\Services\DbSession;
use Xolli\DatabaseManager\Services\SqlRunner;
use Xolli\DatabaseManager\Support\SqlSplitter;

/**
 * One page, several views: tables, data, structure, indexes, foreign keys, SQL, import, export, info.
 * Every query runs with the database's own MySQL user, so it can never leave that database.
 */
class DatabaseManager extends Page implements HasTable
{
    use BlockAccessInConflict {
        canAccess as canAccessWhenNotInConflict;
    }
    use InteractsWithTable;
    use WithFileUploads;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-table';

    protected static ?string $slug = 'database-manager';

    protected static ?int $navigationSort = 7;

    protected string $view = 'database-manager::page';

    /** Views shown with the Filament table. */
    private const TABLE_VIEWS = ['tables', 'browse', 'structure', 'indexes', 'foreign'];

    #[QueryString(as: 'db')]
    public ?int $databaseId = null;

    #[QueryString(as: 'table')]
    public ?string $tableName = null;

    #[QueryString(as: 'view')]
    public string $tab = 'tables';

    /** SQL console */
    public ?array $sqlData = ['code' => ''];

    public array $sqlResults = [];

    public ?string $sqlSummary = null;

    /** Import */
    public $importFile = null;

    public bool $importStopOnError = true;

    public bool $importNoForeignChecks = true;

    public string $importFormat = 'sql';

    public ?string $importTable = null;

    public string $importSeparator = 'auto';

    public bool $importHeader = true;

    public ?array $importReport = null;

    /** Export */
    public array $exportTables = [];

    public string $exportFormat = 'sql';

    public bool $exportStructure = true;

    public bool $exportData = true;

    public bool $exportDrop = true;

    public bool $exportGzip = false;

    public ?string $exportTable = null;

    public string $exportSeparator = 'comma';

    public ?string $connectionError = null;

    private ?DbSession $session = null;

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $columnCache = [];

    // ------------------------------------------------------------------ access

    public static function canAccess(): bool
    {
        $server = Filament::getTenant();

        return static::canAccessWhenNotInConflict()
            && $server instanceof Server
            && user() !== null
            && Permissions::canView(user(), $server);
    }

    /** The menu entry only shows once the server has a database: before that it leads nowhere. */
    public static function shouldRegisterNavigation(): bool
    {
        $server = Filament::getTenant();

        return static::canAccess() && $server instanceof Server && $server->databases()->exists();
    }

    /** Whoever can see a database's password could open it with any client: same rule here. */
    public static function canOpen(User $user, Database $database): bool
    {
        $server = $database->server;

        return $server && Permissions::canView($user, $server);
    }

    public static function canExportDatabase(User $user, Database $database): bool
    {
        return $database->server && Permissions::canExport($user, $database->server);
    }

    public function canWrite(): bool
    {
        return user() !== null && Permissions::canEdit(user(), $this->getServer());
    }

    public function canSql(): bool
    {
        return user() !== null && Permissions::canSql(user(), $this->getServer());
    }

    public function canImport(): bool
    {
        return user() !== null && Permissions::canImport(user(), $this->getServer());
    }

    public function canExport(): bool
    {
        return user() !== null && Permissions::canExport(user(), $this->getServer());
    }

    private function authorizeWrite(): void
    {
        if (!$this->canWrite()) {
            throw new RuntimeException(trans('database-manager::strings.errors.no_write'));
        }
    }

    public static function getNavigationLabel(): string
    {
        return trans('database-manager::strings.navigation');
    }

    public function getTitle(): string
    {
        return trans('database-manager::strings.title');
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function getServer(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    // ------------------------------------------------------------------ state

    public function mount(): void
    {
        $databases = $this->databases();
        if ($this->databaseId === null || !$databases->contains('id', $this->databaseId)) {
            $this->databaseId = $databases->first()?->id;
        }
        if (!in_array($this->tab, [...self::TABLE_VIEWS, 'sql', 'import', 'export', 'info'], true)
            || ($this->tab === 'sql' && !$this->canSql())
            || ($this->tab === 'import' && !$this->canImport())
            || ($this->tab === 'export' && !$this->canExport())) {
            $this->tab = 'tables';
        }
        if ($this->tableName === null && in_array($this->tab, ['browse', 'structure', 'indexes', 'foreign'], true)) {
            $this->tab = 'tables';
        }
        $this->checkConnection();
        $this->sqlData = ['code' => $this->tableName ? 'SELECT * FROM ' . DbSession::quoteName($this->tableName) . ' LIMIT 100;' : ''];
    }

    /** @return Collection<int, Database> */
    public function databases(): Collection
    {
        return $this->getServer()->databases()->with('host')->orderBy('database')->get();
    }

    public function database(): ?Database
    {
        return $this->databaseId ? $this->databases()->firstWhere('id', $this->databaseId) : null;
    }

    public function session(): DbSession
    {
        $database = $this->database();
        if (!$database) {
            throw new RuntimeException(trans('database-manager::strings.errors.no_database'));
        }

        return $this->session ??= new DbSession($database);
    }

    private function checkConnection(): void
    {
        $this->connectionError = null;
        if (!$this->database()) {
            return;
        }
        try {
            $this->session()->connection();
        } catch (Throwable $e) {
            $this->connectionError = $e->getMessage();
        }
    }

    /**
     * Views built on the Filament table are reached by navigating (SPA): the table is
     * built when the page boots, so a fresh request is the reliable way to switch it.
     */
    private function go(?string $table, string $tab, ?int $databaseId = null): void
    {
        $this->redirect($this->viewUrl($table, $tab, $databaseId), navigate: true);
    }

    public function viewUrl(?string $table, string $tab, ?int $databaseId = null): string
    {
        return static::getUrl(array_filter([
            'db' => $databaseId ?? $this->databaseId,
            'table' => $table,
            'view' => $tab === 'tables' ? null : $tab,
        ], fn ($v) => $v !== null), tenant: $this->getServer());
    }

    public function selectDatabase(int|string $id): void
    {
        $this->go(null, 'tables', (int) $id);
    }

    public function openTable(string $table, string $tab = 'browse'): void
    {
        $this->go($table, $tab);
    }

    public function show(string $tab): void
    {
        if (in_array($tab, ['browse', 'structure', 'indexes', 'foreign'], true) && !$this->tableName) {
            $tab = 'tables';
        }
        if (in_array($tab, self::TABLE_VIEWS, true)) {
            $this->go($tab === 'tables' ? null : $this->tableName, $tab);

            return;
        }
        if ($tab === 'sql' && trim($this->sqlData['code'] ?? '') === '' && $this->tableName) {
            $this->sqlData['code'] = 'SELECT * FROM ' . DbSession::quoteName($this->tableName) . ' LIMIT 100;';
        }
        if ($tab === 'export' && $this->exportTables === [] && !$this->connectionError) {
            $this->exportTables = $this->tableName ? [$this->tableName] : [];
            $this->exportTable = $this->tableName;
        }
        $this->tab = $tab;
    }

    public function isTableView(): bool
    {
        return in_array($this->tab, self::TABLE_VIEWS, true) && !$this->connectionError && $this->database();
    }

    /** @return array<int, array<string, mixed>> */
    private function columns(string $table): array
    {
        return $this->columnCache[$table] ??= $this->session()->columns($table);
    }

    private function log(string $event, array $properties = []): void
    {
        Activity::event('server:database-manager.' . $event)
            ->subject($this->getServer())
            ->property(array_merge(['database' => $this->database()?->database], $properties))
            ->log();
    }

    private function notifyError(Throwable $e): void
    {
        $message = $e instanceof PDOException ? SqlRunner::cleanError($e) : $e->getMessage();
        Notification::make()->title(trans('database-manager::strings.errors.failed'))->body($message)->danger()->persistent()->send();
    }

    /** Run a statement that changes something, log it, report errors. */
    private function change(string $sql, string $event, array $properties = [], ?string $success = null): bool
    {
        try {
            $this->authorizeWrite();
            $this->session()->connection()->unprepared($sql);
            $this->log($event, $properties + ['sql' => mb_strimwidth($sql, 0, 300, '…')]);
            $this->columnCache = [];
            if ($success) {
                Notification::make()->title($success)->success()->send();
            }

            return true;
        } catch (Throwable $e) {
            $this->notifyError($e);

            return false;
        }
    }

    // ------------------------------------------------------------------ table

    public function table(Table $table): Table
    {
        if (!$this->isTableView()) {
            return $table->records(fn () => [])->columns([TextColumn::make('none')])->paginated(false);
        }

        try {
            return match ($this->tab) {
                'browse' => $this->browseTable($table),
                'structure' => $this->structureTable($table),
                'indexes' => $this->indexesTable($table),
                'foreign' => $this->foreignTable($table),
                default => $this->tablesTable($table),
            };
        } catch (Throwable $e) {
            $this->connectionError = $e instanceof PDOException ? SqlRunner::cleanError($e) : $e->getMessage();

            return $table->records(fn () => [])->columns([TextColumn::make('none')])->paginated(false);
        }
    }

    private function t(string $key, array $replace = []): string
    {
        return trans('database-manager::strings.' . $key, $replace);
    }

    // ---- tables list ----

    private function tablesTable(Table $table): Table
    {
        $write = $this->canWrite();

        return $table
            ->records(function (?string $search, ?string $sortColumn, ?string $sortDirection): Collection {
                $rows = collect($this->session()->tables())->mapWithKeys(fn ($t) => [$t['name'] => [
                    'name' => $t['name'],
                    'type' => $t['type'] === 'VIEW' ? 'view' : 'table',
                    'engine' => $t['engine'],
                    'rows' => $t['type'] === 'VIEW' ? null : (int) $t['rows_estimate'],
                    'size' => (int) $t['data_size'] + (int) $t['index_size'],
                    'collation' => $t['collation'],
                    'auto_increment' => $t['auto_increment'],
                    // MySQL fills the comment of views with the word VIEW.
                    'comment' => $t['type'] === 'VIEW' ? null : $t['comment'],
                    // Epoch seconds: MySQL and the panel may not share a time zone.
                    'updated' => ($ts = $t['updated'] ?? $t['created']) ? \Illuminate\Support\Carbon::createFromTimestamp((int) $ts) : null,
                ]]);
                if (filled($search)) {
                    $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['name']), mb_strtolower($search)));
                }
                if (filled($sortColumn)) {
                    $rows = $rows->sortBy($sortColumn, SORT_NATURAL, $sortDirection === 'desc');
                }

                return $rows;
            })
            ->columns([
                TextColumn::make('name')->label($this->t('tables.name'))->weight('bold')->sortable()->searchable()
                    ->icon(fn (array $record) => $record['type'] === 'view' ? 'tabler-eye' : 'tabler-table')
                    ->description(fn (array $record) => $record['comment'] ?: null)
                    ->action(fn (array $record) => $this->openTable($record['name'])),
                TextColumn::make('rows')->label($this->t('tables.rows'))->numeric()->sortable()->placeholder('—')
                    ->tooltip($this->t('tables.rows_estimate')),
                TextColumn::make('size')->label($this->t('tables.size'))->sortable()
                    ->formatStateUsing(fn ($state) => Number::fileSize((int) $state, precision: 1)),
                TextColumn::make('engine')->label($this->t('tables.engine'))->badge()->color('gray')->placeholder('—')->sortable(),
                TextColumn::make('collation')->label($this->t('tables.collation'))->color('gray')->placeholder('—')->toggleable(),
                TextColumn::make('auto_increment')->label('Auto-increment')->numeric()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated')->label($this->t('tables.updated'))->since()->placeholder('—')->sortable()->toggleable(),
            ])
            ->searchable()
            ->paginated(false)
            ->emptyStateHeading($this->t('tables.empty'))
            ->emptyStateDescription($this->t('tables.empty_desc'))
            ->emptyStateIcon('tabler-table-off')
            ->headerActions([
                $this->createTableAction()->visible($write),
            ])
            ->recordActions([
                Action::make('browse')->label($this->t('views.browse'))->icon('tabler-table')->iconButton()
                    ->action(fn (array $record) => $this->openTable($record['name'])),
                Action::make('structure')->label($this->t('views.structure'))->icon('tabler-columns')->iconButton()
                    ->action(fn (array $record) => $this->openTable($record['name'], 'structure')),
                ActionGroup::make([
                    Action::make('show_create')->label($this->t('tables.show_create'))->icon('tabler-code')
                        ->modalHeading(fn (array $record) => 'SHOW CREATE ' . $record['name'])
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel($this->t('close'))
                        ->schema(fn (array $record) => [
                            CodeEditor::make('create')->hiddenLabel()->language(Language::Sql)->disabled()
                                ->default($this->session()->createStatement($record['name'])),
                        ]),
                    Action::make('rename')->label($this->t('tables.rename'))->icon('tabler-pencil')->visible($write)
                        ->schema([TextInput::make('name')->label($this->t('tables.new_name'))->required()->maxLength(64)])
                        ->fillForm(fn (array $record) => ['name' => $record['name']])
                        ->action(fn (array $record, array $data) => $this->change(
                            'RENAME TABLE ' . DbSession::quoteName($record['name']) . ' TO ' . DbSession::quoteName($data['name']),
                            'table.rename', ['table' => $record['name'], 'to' => $data['name']], $this->t('done'))),
                    Action::make('duplicate')->label($this->t('tables.duplicate'))->icon('tabler-copy')->visible(fn (array $record) => $write && $record['type'] === 'table')
                        ->schema([
                            TextInput::make('name')->label($this->t('tables.new_name'))->required()->maxLength(64),
                            Toggle::make('data')->label($this->t('tables.with_data'))->default(true),
                        ])
                        ->fillForm(fn (array $record) => ['name' => $record['name'] . '_copy', 'data' => true])
                        ->action(function (array $record, array $data) {
                            $new = DbSession::quoteName($data['name']);
                            $old = DbSession::quoteName($record['name']);
                            if ($this->change("CREATE TABLE $new LIKE $old", 'table.duplicate', ['table' => $record['name'], 'to' => $data['name']]) && $data['data']) {
                                $this->change("INSERT INTO $new SELECT * FROM $old", 'table.duplicate', ['table' => $record['name'], 'to' => $data['name']]);
                            }
                            Notification::make()->title($this->t('done'))->success()->send();
                        }),
                    Action::make('optimize')->label($this->t('tables.optimize'))->icon('tabler-sparkles')->visible(fn (array $record) => $write && $record['type'] === 'table')
                        ->action(fn (array $record) => $this->maintenance('OPTIMIZE', [$record['name']])),
                    Action::make('truncate')->label($this->t('tables.truncate'))->icon('tabler-eraser')->color('warning')->visible(fn (array $record) => $write && $record['type'] === 'table')
                        ->requiresConfirmation()
                        ->modalDescription(fn (array $record) => $this->t('tables.truncate_confirm', ['table' => $record['name']]))
                        ->action(fn (array $record) => $this->change('TRUNCATE TABLE ' . DbSession::quoteName($record['name']), 'table.truncate', ['table' => $record['name']], $this->t('done'))),
                    Action::make('drop')->label($this->t('tables.drop'))->icon('tabler-trash')->color('danger')->visible($write)
                        ->requiresConfirmation()
                        ->modalDescription(fn (array $record) => $this->t('tables.drop_confirm', ['table' => $record['name']]))
                        ->schema(fn (array $record) => [TextInput::make('confirm')->label($this->t('type_to_confirm', ['name' => $record['name']]))->required()->in([$record['name']])])
                        ->action(fn (array $record) => $this->change(($record['type'] === 'view' ? 'DROP VIEW ' : 'DROP TABLE ') . DbSession::quoteName($record['name']), 'table.drop', ['table' => $record['name']], $this->t('done'))),
                ]),
            ])
            ->toolbarActions([
                BulkAction::make('bulk_optimize')->label($this->t('tables.optimize'))->icon('tabler-sparkles')->visible($write)
                    ->action(fn (Collection $records) => $this->maintenance('OPTIMIZE', $records->pluck('name')->all())),
                BulkAction::make('bulk_check')->label($this->t('tables.check'))->icon('tabler-checkup-list')
                    ->action(fn (Collection $records) => $this->maintenance('CHECK', $records->pluck('name')->all())),
                BulkAction::make('bulk_export')->label($this->t('views.export'))->icon('tabler-download')
                    ->action(function (Collection $records) {
                        $this->exportTables = $records->pluck('name')->all();
                        $this->show('export');
                    }),
                BulkAction::make('bulk_truncate')->label($this->t('tables.truncate'))->icon('tabler-eraser')->color('warning')->visible($write)
                    ->requiresConfirmation()
                    ->action(function (Collection $records) {
                        foreach ($records->where('type', 'table') as $record) {
                            $this->change('TRUNCATE TABLE ' . DbSession::quoteName($record['name']), 'table.truncate', ['table' => $record['name']]);
                        }
                        Notification::make()->title($this->t('done'))->success()->send();
                    }),
                BulkAction::make('bulk_drop')->label($this->t('tables.drop'))->icon('tabler-trash')->color('danger')->visible($write)
                    ->requiresConfirmation()
                    ->modalDescription(fn (Collection $records) => $this->t('tables.drop_many_confirm', ['count' => $records->count()]))
                    ->action(function (Collection $records) {
                        $names = $records->pluck('name')->map(fn ($n) => DbSession::quoteName($n))->implode(', ');
                        $this->change("SET FOREIGN_KEY_CHECKS = 0; DROP TABLE IF EXISTS $names; SET FOREIGN_KEY_CHECKS = 1;", 'table.drop', ['table' => $records->pluck('name')->implode(', ')], $this->t('done'));
                    }),
            ]);
    }

    private function maintenance(string $operation, array $tables): void
    {
        if ($operation !== 'CHECK') {
            try {
                $this->authorizeWrite();
            } catch (Throwable $e) {
                $this->notifyError($e);

                return;
            }
        }
        try {
            $list = implode(', ', array_map(fn ($t) => DbSession::quoteName($t), $tables));
            $rows = $this->session()->connection()->select("$operation TABLE $list");
            $lines = collect($rows)->map(fn ($r) => (array) $r)->filter(fn ($r) => in_array($r['Msg_type'] ?? '', ['status', 'error', 'warning'], true))
                ->map(fn ($r) => preg_replace('/^[^.]+\./', '', (string) $r['Table']) . ': ' . $r['Msg_text'])->unique()->take(15)->implode("\n");
            Notification::make()->title($operation . ' TABLE')->body($lines)->success()->send();
        } catch (Throwable $e) {
            $this->notifyError($e);
        }
    }

    private function createTableAction(): Action
    {
        return Action::make('create_table')
            ->button()
            ->label($this->t('tables.create'))
            ->icon('tabler-table-plus')
            ->modalWidth(Width::SevenExtraLarge)
            ->schema([
                Grid::make(4)->schema([
                    TextInput::make('name')->label($this->t('tables.name'))->required()->maxLength(64)->columnSpan(2),
                    Select::make('engine')->label($this->t('tables.engine'))->options(['InnoDB' => 'InnoDB', 'MyISAM' => 'MyISAM', 'Aria' => 'Aria', 'MEMORY' => 'MEMORY'])->default('InnoDB')->selectablePlaceholder(false),
                    Select::make('collation')->label($this->t('tables.collation'))->options(fn () => array_combine($c = $this->session()->collations(), $c))->default('utf8mb4_unicode_ci')->searchable(),
                ]),
                TextInput::make('comment')->label($this->t('structure.comment'))->maxLength(2048),
                Repeater::make('columns')->label($this->t('structure.columns'))
                    ->schema([
                        Grid::make(12)->schema([
                            TextInput::make('name')->label($this->t('structure.name'))->required()->maxLength(64)->columnSpan(3),
                            Select::make('type')->label($this->t('structure.type'))->options(self::typeOptions())->searchable()->required()->default('VARCHAR')->columnSpan(2),
                            TextInput::make('length')->label($this->t('structure.length'))->columnSpan(2),
                            TextInput::make('default')->label($this->t('structure.default'))->placeholder($this->t('structure.no_default'))->columnSpan(2),
                            Toggle::make('nullable')->label('NULL')->inline(false)->columnSpan(1),
                            Toggle::make('ai')->label('A_I')->inline(false)->columnSpan(1),
                            Toggle::make('primary')->label('PK')->inline(false)->columnSpan(1),
                        ]),
                    ])
                    ->default([
                        ['name' => 'id', 'type' => 'INT', 'length' => '', 'default' => null, 'nullable' => false, 'ai' => true, 'primary' => true],
                        ['name' => 'name', 'type' => 'VARCHAR', 'length' => '255', 'default' => null, 'nullable' => false, 'ai' => false, 'primary' => false],
                    ])
                    ->minItems(1)->reorderable()->addActionLabel($this->t('structure.add_column'))->collapsible(false),
            ])
            ->action(function (array $data) {
                $defs = [];
                $primary = [];
                foreach ($data['columns'] as $col) {
                    $defs[] = DbSession::quoteName($col['name']) . ' ' . $this->columnDefinition([
                        'type' => $col['type'], 'length' => $col['length'] ?? '', 'unsigned' => false, 'nullable' => (bool) $col['nullable'],
                        'default_mode' => ($col['default'] ?? '') === '' ? 'none' : (strtoupper((string) $col['default']) === 'NULL' ? 'null' : (strtoupper((string) $col['default']) === 'CURRENT_TIMESTAMP' ? 'current' : 'value')),
                        'default' => $col['default'] ?? '', 'ai' => (bool) $col['ai'], 'comment' => '',
                    ]);
                    if ($col['primary'] || $col['ai']) {
                        $primary[] = DbSession::quoteName($col['name']);
                    }
                }
                if ($primary) {
                    $defs[] = 'PRIMARY KEY (' . implode(', ', array_unique($primary)) . ')';
                }
                $sql = 'CREATE TABLE ' . DbSession::quoteName($data['name']) . " (\n  " . implode(",\n  ", $defs) . "\n) ENGINE=" . preg_replace('/\W/', '', $data['engine'])
                    . ' DEFAULT CHARSET=' . explode('_', $data['collation'] ?: 'utf8mb4_unicode_ci')[0] . ' COLLATE=' . preg_replace('/\W/', '', $data['collation'] ?: 'utf8mb4_unicode_ci')
                    . ($data['comment'] ? ' COMMENT=' . $this->session()->quote($data['comment']) : '');
                if ($this->change($sql, 'table.create', ['table' => $data['name']], $this->t('done'))) {
                    $this->openTable($data['name'], 'structure');
                }
            });
    }

    // ---- data browser ----

    private function browseTable(Table $table): Table
    {
        $name = $this->tableName;
        $columns = $this->columns($name);
        $write = $this->canWrite();
        $isView = !in_array($name, $this->session()->tableNames(false), true);
        $key = $this->session()->rowKey($name, $columns);
        $keyColumns = $key ?? array_column(array_filter($columns, fn ($c) => !DbSession::isBinary($c) && !DbSession::isLongText($c)), 'name') ?: array_column($columns, 'name');
        $preview = (int) config('database-manager.cell_preview_chars', 120);

        $tableColumns = [];
        foreach ($columns as $i => $col) {
            $text = TextColumn::make("c$i")
                ->label($col['name'])
                ->sortable()
                ->placeholder('NULL')
                ->tooltip(fn (array $record) => is_string($record["c$i"] ?? null) && mb_strlen($record["c$i"]) > $preview ? mb_substr($record["c$i"], 0, 1000) : null)
                ->formatStateUsing(fn ($state) => is_string($state) && mb_strlen($state) > $preview ? mb_substr($state, 0, $preview) . '…' : $state)
                ->toggleable()
                ->fontFamily(DbSession::isNumeric($col) || DbSession::isBinary($col) ? 'mono' : null);
            if (in_array($col['name'], $key ?? [], true)) {
                $text->weight('bold')->icon('tabler-key')->iconColor('warning');
            }
            if (DbSession::isNumeric($col)) {
                $text->alignEnd();
            }
            $tableColumns[] = $text;
        }

        return $table
            ->records(function (?string $search, ?string $sortColumn, ?string $sortDirection, int|string|null $page, int|string|null $recordsPerPage, ?array $filters = null) use ($name, $columns, $keyColumns): LengthAwarePaginator {
                // Coming from a view without pagination, Livewire has no page size yet.
                $page = max(1, (int) $page);
                $recordsPerPage = (int) $recordsPerPage > 0 ? min(1000, (int) $recordsPerPage) : 50;
                $filters ??= [];
                $session = $this->session();
                $q = DbSession::quoteName($name);
                $select = [];
                foreach ($columns as $i => $col) {
                    $c = DbSession::quoteName($col['name']);
                    $select[] = match (true) {
                        DbSession::isBinary($col) => "IF($c IS NULL, NULL, CONCAT('0x', HEX(SUBSTRING($c, 1, 16)), IF(LENGTH($c) > 16, CONCAT('… (', LENGTH($c), ' bytes)'), ''))) AS `c$i`",
                        DbSession::isLongText($col) => "SUBSTRING($c, 1, 1000) AS `c$i`",
                        default => "$c AS `c$i`",
                    };
                }
                foreach ($keyColumns as $j => $kc) {
                    $select[] = DbSession::quoteName($kc) . " AS `k$j`";
                }

                $where = [];
                $clause = trim((string) ($filters['where']['clause'] ?? ''));
                if ($clause !== '') {
                    $where[] = "($clause)";
                }
                if (filled($search)) {
                    $like = $session->quote('%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search) . '%');
                    $parts = [];
                    foreach ($columns as $col) {
                        if (!DbSession::isBinary($col)) {
                            $parts[] = 'CAST(' . DbSession::quoteName($col['name']) . " AS CHAR) LIKE $like";
                        }
                    }
                    if ($parts) {
                        $where[] = '(' . implode(' OR ', $parts) . ')';
                    }
                }
                $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

                $order = '';
                if ($sortColumn && preg_match('/^c(\d+)$/', $sortColumn, $m) && isset($columns[(int) $m[1]])) {
                    $order = ' ORDER BY ' . DbSession::quoteName($columns[(int) $m[1]]['name']) . ($sortDirection === 'desc' ? ' DESC' : ' ASC');
                }

                $total = (int) ($session->connection()->selectOne("SELECT COUNT(*) AS n FROM $q$whereSql")->n ?? 0);
                $offset = max(0, ($page - 1) * $recordsPerPage);
                $rows = $session->connection()->select('SELECT ' . implode(', ', $select) . " FROM $q$whereSql$order LIMIT $recordsPerPage OFFSET $offset");

                $records = [];
                foreach ($rows as $index => $row) {
                    $row = (array) $row;
                    $keyValues = [];
                    foreach ($keyColumns as $j => $kc) {
                        $keyValues[$kc] = SqlRunner::display($row["k$j"], 100000);
                        unset($row["k$j"]);
                    }
                    foreach ($row as $k => $v) {
                        $row[$k] = SqlRunner::display($v);
                    }
                    $recordKey = rtrim(strtr(base64_encode(json_encode($keyValues, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), '+/', '-_'), '=');
                    $records[$recordKey . '.' . ($offset + $index)] = $row + ['_key' => $keyValues];
                }

                return new LengthAwarePaginator($records, $total, $recordsPerPage, $page);
            })
            ->columns($tableColumns)
            ->searchable()
            ->paginated(config('database-manager.page_sizes', [25, 50, 100, 250]))
            ->defaultPaginationPageOption(50)
            ->striped()
            // Rows can be wider than the screen: keep edit and delete in reach.
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->filters([
                Filter::make('where')
                    ->schema([
                        Textarea::make('clause')->label('WHERE')->rows(2)->placeholder("id > 10 AND name LIKE 'a%'")->extraInputAttributes(['style' => 'font-family:monospace']),
                    ])
                    ->indicateUsing(fn (array $data) => filled($data['clause'] ?? null) ? 'WHERE ' . mb_strimwidth($data['clause'], 0, 40, '…') : null),
            ])
            ->emptyStateHeading($this->t('browse.empty'))
            ->emptyStateIcon('tabler-database-off')
            ->headerActions([
                $this->rowAction('insert', $name, $columns, null)->visible($write && !$isView),
            ])
            ->recordActions([
                $this->rowAction('edit', $name, $columns, $key)->visible($write && !$isView),
                ActionGroup::make([
                    Action::make('view_row')->label($this->t('browse.view'))->icon('tabler-eye')
                        ->modalSubmitAction(false)->modalCancelActionLabel($this->t('close'))->modalWidth(Width::FourExtraLarge)
                        ->schema(fn (array $record) => collect($this->fetchRow($name, $record['_key'], $key))->map(fn ($v, $k) => Textarea::make('v_' . md5($k))->label($k)->default($v === null ? 'NULL' : (string) $v)->disabled()->autosize()->rows(1))->values()->all()),
                    $this->rowAction('duplicate', $name, $columns, $key)->visible($write && !$isView),
                    Action::make('delete_row')->label($this->t('browse.delete'))->icon('tabler-trash')->color('danger')->visible($write && !$isView)
                        ->requiresConfirmation()
                        ->action(fn (array $record) => $this->change(
                            'DELETE FROM ' . DbSession::quoteName($name) . ' WHERE ' . $this->session()->whereRow($record['_key']) . ' LIMIT 1',
                            'row.delete', ['table' => $name], trans_choice('database-manager::strings.browse.deleted', 1, ['count' => 1]))),
                ]),
            ])
            ->toolbarActions([
                BulkAction::make('bulk_delete')->label($this->t('browse.delete'))->icon('tabler-trash')->color('danger')->visible($write && !$isView)
                    ->requiresConfirmation()
                    ->action(function (Collection $records) use ($name) {
                        $conditions = $records->map(fn ($r) => '(' . $this->session()->whereRow($r['_key']) . ')')->implode(' OR ');
                        $this->change('DELETE FROM ' . DbSession::quoteName($name) . " WHERE $conditions LIMIT " . $records->count(), 'row.delete', ['table' => $name, 'count' => $records->count()], trans_choice('database-manager::strings.browse.deleted', $records->count(), ['count' => $records->count()]));
                    }),
            ]);
    }

    /** @return array<string, mixed> */
    private function fetchRow(string $table, array $keyValues, ?array $key): array
    {
        $row = $this->session()->connection()->selectOne('SELECT * FROM ' . DbSession::quoteName($table) . ' WHERE ' . $this->session()->whereRow($keyValues) . ' LIMIT 1');
        if (!$row) {
            throw new RuntimeException($this->t('browse.row_gone'));
        }

        return array_map(fn ($v) => SqlRunner::display($v, 1000000), (array) $row);
    }

    /** Insert, edit or duplicate a row with a form built from the column types. */
    private function rowAction(string $mode, string $table, array $columns, ?array $key): Action
    {
        $fields = function () use ($columns, $mode) {
            $out = [];
            foreach ($columns as $i => $col) {
                $generated = str_contains(strtoupper((string) $col['extra']), 'GENERATED');
                $ai = str_contains(strtolower((string) $col['extra']), 'auto_increment');
                $label = $col['name'] . '  ·  ' . $col['type'];
                $helper = $mode !== 'edit' && ($ai || $col['default_value'] !== null) ? $this->t('browse.empty_default', ['default' => $ai ? 'AUTO_INCREMENT' : $col['default_value']]) : ($col['comment'] ?: null);

                if (DbSession::isBinary($col) || $generated) {
                    $out[] = TextInput::make("f$i")->label($label)->disabled()->placeholder($generated ? 'GENERATED' : $this->t('browse.binary_kept'))->dehydrated(false)->columnSpanFull();
                    continue;
                }

                $type = strtolower($col['data_type']);
                if (in_array($type, ['enum', 'set'], true)) {
                    preg_match_all("/'((?:[^']|'')*)'/", $col['type'], $m);
                    $options = array_combine($opts = array_map(fn ($v) => str_replace("''", "'", $v), $m[1]), $opts);
                    $field = $type === 'set'
                        ? Select::make("f$i")->multiple()->options($options)
                        : Select::make("f$i")->options($options)->placeholder('—');
                } elseif (DbSession::isLongText($col)) {
                    $field = Textarea::make("f$i")->rows(4)->autosize()->extraInputAttributes($type === 'json' ? ['style' => 'font-family:monospace'] : []);
                } else {
                    $field = TextInput::make("f$i")
                        ->placeholder(match (true) {
                            $type === 'date' => 'YYYY-MM-DD',
                            in_array($type, ['datetime', 'timestamp'], true) => 'YYYY-MM-DD HH:MM:SS',
                            $type === 'time' => 'HH:MM:SS',
                            default => null,
                        })
                        ->extraInputAttributes(DbSession::isNumeric($col) ? ['style' => 'font-family:monospace'] : []);
                    if ($col['max_length'] && !DbSession::isNumeric($col)) {
                        $field->maxLength((int) $col['max_length']);
                    }
                }

                $field->label($label)->helperText($helper)->columnSpan(fn () => DbSession::isLongText($col) ? 'full' : 1);
                $out[] = Grid::make(1)->schema(array_filter([
                    $field,
                    // No live round trip: a typed value wins, NULL applies when the field is left empty.
                    $col['nullable'] ? Checkbox::make("n$i")->label($this->t('browse.null_if_empty')) : null,
                ]))->columnSpan(DbSession::isLongText($col) ? 'full' : 1);
            }

            return [Grid::make(2)->schema($out)];
        };

        $action = Action::make($mode . '_row')
            ->modalWidth(Width::FiveExtraLarge)
            ->schema($fields)
            ->action(function (array $data, ?array $record = null) use ($mode, $table, $columns, $key) {
                $assign = [];
                foreach ($columns as $i => $col) {
                    if (DbSession::isBinary($col) || str_contains(strtoupper((string) $col['extra']), 'GENERATED')) {
                        continue;
                    }
                    $value = $data["f$i"] ?? null;
                    if (is_array($value)) {
                        $value = implode(',', $value);
                    }
                    $isNull = $col['nullable'] && !empty($data["n$i"]) && ($value === null || $value === '');
                    if ($mode !== 'edit' && !$isNull && ($value === null || $value === '')) {
                        continue; // use the column default
                    }
                    $assign[$col['name']] = $isNull ? null : (string) ($value ?? '');
                }

                $q = DbSession::quoteName($table);
                $session = $this->session();
                if ($mode === 'edit') {
                    $set = implode(', ', array_map(fn ($c, $v) => DbSession::quoteName($c) . ' = ' . $session->quote($v), array_keys($assign), $assign));
                    $sql = "UPDATE $q SET $set WHERE " . $session->whereRow($record['_key']) . ' LIMIT 1';
                } else {
                    $sql = $assign === []
                        ? "INSERT INTO $q () VALUES ()"
                        : "INSERT INTO $q (" . implode(', ', array_map(fn ($c) => DbSession::quoteName($c), array_keys($assign))) . ') VALUES (' . implode(', ', array_map(fn ($v) => $session->quote($v), $assign)) . ')';
                }

                $this->change($sql, $mode === 'edit' ? 'row.update' : 'row.insert', ['table' => $table], $this->t($mode === 'edit' ? 'browse.saved' : 'browse.inserted'));
            });

        if ($mode === 'insert') {
            return $action->button()->label($this->t('browse.insert'))->icon('tabler-row-insert-bottom');
        }

        return $action
            ->label($this->t($mode === 'edit' ? 'browse.edit' : 'browse.duplicate'))
            ->icon($mode === 'edit' ? 'tabler-pencil' : 'tabler-copy')
            ->iconButton($mode === 'edit')
            ->fillForm(function (array $record) use ($table, $columns, $key, $mode) {
                $row = $this->fetchRow($table, $record['_key'], $key);
                $fill = [];
                foreach ($columns as $i => $col) {
                    $value = $row[$col['name']] ?? null;
                    $ai = str_contains(strtolower((string) $col['extra']), 'auto_increment');
                    if ($mode === 'duplicate' && ($ai || in_array($col['name'], $key ?? [], true))) {
                        $value = null;
                        $fill["f$i"] = null;
                        $fill["n$i"] = false;
                        continue;
                    }
                    $fill["n$i"] = $value === null && $col['nullable'];
                    $fill["f$i"] = strtolower($col['data_type']) === 'set' ? array_filter(explode(',', (string) $value)) : $value;
                }

                return $fill;
            });
    }

    // ---- structure ----

    private function structureTable(Table $table): Table
    {
        $name = $this->tableName;
        $write = $this->canWrite();
        $isView = !in_array($name, $this->session()->tableNames(false), true);

        return $table
            ->records(fn () => collect($this->columns($name))->mapWithKeys(fn ($c) => [$c['name'] => $c + ['key_label' => match ($c['column_key']) { 'PRI' => 'PRIMARY', 'UNI' => 'UNIQUE', 'MUL' => 'INDEX', default => null }]]))
            ->columns([
                TextColumn::make('position')->label('#')->color('gray'),
                TextColumn::make('name')->label($this->t('structure.name'))->weight('bold')
                    ->icon(fn (array $record) => $record['column_key'] === 'PRI' ? 'tabler-key' : null)->iconColor('warning'),
                TextColumn::make('type')->label($this->t('structure.type'))->fontFamily('mono'),
                TextColumn::make('nullable')->label('NULL')->formatStateUsing(fn ($state) => $state ? $this->t('yes') : $this->t('no'))->badge()->color(fn ($state) => $state ? 'info' : 'gray'),
                TextColumn::make('default_value')->label($this->t('structure.default'))->placeholder('—')->fontFamily('mono'),
                TextColumn::make('extra')->label($this->t('structure.extra'))->placeholder('—')->color('gray'),
                TextColumn::make('key_label')->label($this->t('structure.key'))->badge()->placeholder('—')
                    ->color(fn ($state) => match ($state) { 'PRIMARY' => 'warning', 'UNIQUE' => 'success', default => 'gray' }),
                TextColumn::make('collation')->label($this->t('tables.collation'))->placeholder('—')->color('gray')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('comment')->label($this->t('structure.comment'))->placeholder('—')->wrap()->toggleable(),
            ])
            ->paginated(false)
            ->headerActions([
                $this->columnAction('add_column', $name)->visible($write && !$isView),
            ])
            ->recordActions([
                $this->columnAction('edit_column', $name)->visible($write && !$isView),
                ActionGroup::make([
                    Action::make('index_col')->label($this->t('structure.add_index'))->icon('tabler-list-search')->visible($write && !$isView)
                        ->action(fn (array $record) => $this->change('ALTER TABLE ' . DbSession::quoteName($name) . ' ADD INDEX (' . DbSession::quoteName($record['name']) . ')', 'structure', ['table' => $name], $this->t('done'))),
                    Action::make('unique_col')->label($this->t('structure.add_unique'))->icon('tabler-fingerprint')->visible($write && !$isView)
                        ->action(fn (array $record) => $this->change('ALTER TABLE ' . DbSession::quoteName($name) . ' ADD UNIQUE (' . DbSession::quoteName($record['name']) . ')', 'structure', ['table' => $name], $this->t('done'))),
                    Action::make('drop_column')->label($this->t('structure.drop_column'))->icon('tabler-trash')->color('danger')->visible($write && !$isView)
                        ->requiresConfirmation()
                        ->modalDescription(fn (array $record) => $this->t('structure.drop_column_confirm', ['column' => $record['name']]))
                        ->action(fn (array $record) => $this->change('ALTER TABLE ' . DbSession::quoteName($name) . ' DROP COLUMN ' . DbSession::quoteName($record['name']), 'structure', ['table' => $name], $this->t('done'))),
                ]),
            ]);
    }

    /** Add or edit a column. */
    private function columnAction(string $mode, string $table): Action
    {
        $isEdit = $mode === 'edit_column';

        return Action::make($mode)
            ->label($this->t($isEdit ? 'structure.edit_column' : 'structure.add_column'))
            ->icon($isEdit ? 'tabler-pencil' : 'tabler-column-insert-right')
            ->when($isEdit, fn (Action $a) => $a->iconButton(), fn (Action $a) => $a->button())
            ->modalWidth(Width::ThreeExtraLarge)
            ->schema(fn () => [
                Grid::make(2)->schema([
                    TextInput::make('name')->label($this->t('structure.name'))->required()->maxLength(64),
                    Select::make('type')->label($this->t('structure.type'))->options(self::typeOptions())->searchable()->required()->live(),
                    TextInput::make('length')->label($this->t('structure.length'))->helperText($this->t('structure.length_help')),
                    Select::make('default_mode')->label($this->t('structure.default'))->live()->selectablePlaceholder(false)->options([
                        'none' => $this->t('structure.no_default'), 'null' => 'NULL', 'value' => $this->t('structure.default_value'), 'current' => 'CURRENT_TIMESTAMP',
                    ]),
                    TextInput::make('default')->label($this->t('structure.default_value'))->visible(fn (Get $get) => $get('default_mode') === 'value'),
                    Select::make('after')->label($this->t('structure.position'))->options(fn () => ['__keep' => $this->t('structure.keep_position'), '__first' => $this->t('structure.first')]
                        + collect($this->columns($table))->mapWithKeys(fn ($c) => [$c['name'] => $this->t('structure.after', ['column' => $c['name']])])->all())
                        ->default('__keep')->selectablePlaceholder(false),
                ]),
                Grid::make(3)->schema([
                    Toggle::make('nullable')->label($this->t('structure.nullable')),
                    Toggle::make('unsigned')->label('UNSIGNED'),
                    Toggle::make('ai')->label('AUTO_INCREMENT'),
                ]),
                TextInput::make('comment')->label($this->t('structure.comment'))->maxLength(1024),
            ])
            ->fillForm(function (?array $record) use ($isEdit) {
                if (!$isEdit || !$record) {
                    return ['type' => 'VARCHAR', 'length' => '255', 'default_mode' => 'none', 'nullable' => true, 'after' => '__keep'];
                }
                preg_match('/^(\w+)(?:\((.*)\))?/', $record['type'], $m);
                $default = $record['default_value'];

                return [
                    'name' => $record['name'],
                    'type' => strtoupper($m[1] ?? 'VARCHAR'),
                    'length' => $m[2] ?? '',
                    'unsigned' => str_contains($record['type'], 'unsigned'),
                    'nullable' => $record['nullable'],
                    'ai' => str_contains(strtolower($record['extra']), 'auto_increment'),
                    'default_mode' => $default === null ? ($record['nullable'] ? 'null' : 'none') : (in_array(strtoupper($default), ['CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP()'], true) ? 'current' : 'value'),
                    'default' => $default,
                    'comment' => $record['comment'],
                    'after' => '__keep',
                ];
            })
            ->action(function (array $data, ?array $record = null) use ($isEdit, $table) {
                $def = DbSession::quoteName($data['name']) . ' ' . $this->columnDefinition($data);
                $position = match ($data['after'] ?? '__keep') {
                    '', '__keep' => '',
                    '__first' => ' FIRST',
                    default => ' AFTER ' . DbSession::quoteName($data['after']),
                };
                $sql = 'ALTER TABLE ' . DbSession::quoteName($table) . ($isEdit ? ' CHANGE ' . DbSession::quoteName($record['name']) . ' ' : ' ADD ') . $def . $position;
                if ($data['ai'] && !$isEdit && !collect($this->columns($table))->contains('column_key', 'PRI')) {
                    $sql .= ', ADD PRIMARY KEY (' . DbSession::quoteName($data['name']) . ')';
                }
                $this->change($sql, 'structure', ['table' => $table], $this->t('done'));
            });
    }

    /** Column type and options in SQL, from the column form. */
    private function columnDefinition(array $data): string
    {
        $type = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $data['type']));
        $length = trim((string) ($data['length'] ?? ''));
        $sql = $type;
        if ($length !== '') {
            // Lengths are numbers, or quoted ENUM/SET values.
            if (in_array($type, ['ENUM', 'SET'], true)) {
                $values = str_getcsv($length, ',', "'");
                $sql .= '(' . implode(',', array_map(fn ($v) => $this->session()->quote(trim($v)), $values)) . ')';
            } elseif (preg_match('/^\d+(\s*,\s*\d+)?$/', $length)) {
                $sql .= '(' . preg_replace('/\s/', '', $length) . ')';
            }
        } elseif (in_array($type, ['VARCHAR', 'VARBINARY'], true)) {
            $sql .= '(255)';
        }
        if (!empty($data['unsigned']) && in_array($type, ['TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'BIGINT', 'DECIMAL', 'FLOAT', 'DOUBLE'], true)) {
            $sql .= ' UNSIGNED';
        }
        $sql .= !empty($data['nullable']) ? ' NULL' : ' NOT NULL';
        $sql .= match ($data['default_mode'] ?? 'none') {
            'null' => !empty($data['nullable']) ? ' DEFAULT NULL' : '',
            'current' => ' DEFAULT CURRENT_TIMESTAMP',
            'value' => ' DEFAULT ' . $this->session()->quote((string) ($data['default'] ?? '')),
            default => '',
        };
        if (!empty($data['ai'])) {
            $sql .= ' AUTO_INCREMENT';
        }
        if (!empty($data['comment'])) {
            $sql .= ' COMMENT ' . $this->session()->quote($data['comment']);
        }

        return $sql;
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        $types = ['INT', 'BIGINT', 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'DECIMAL', 'FLOAT', 'DOUBLE', 'BIT', 'BOOLEAN',
            'VARCHAR', 'CHAR', 'TEXT', 'TINYTEXT', 'MEDIUMTEXT', 'LONGTEXT', 'JSON', 'ENUM', 'SET',
            'DATE', 'DATETIME', 'TIMESTAMP', 'TIME', 'YEAR',
            'BINARY', 'VARBINARY', 'BLOB', 'TINYBLOB', 'MEDIUMBLOB', 'LONGBLOB', 'UUID'];

        return array_combine($types, $types);
    }

    // ---- indexes ----

    private function indexesTable(Table $table): Table
    {
        $name = $this->tableName;
        $write = $this->canWrite();

        return $table
            ->records(fn () => collect($this->session()->indexes($name))->mapWithKeys(fn ($i) => [$i['name'] => $i + ['columns_label' => implode(', ', $i['columns'])]]))
            ->columns([
                TextColumn::make('name')->label($this->t('structure.name'))->weight('bold'),
                TextColumn::make('type')->label($this->t('structure.type'))->badge()
                    ->color(fn ($state) => match ($state) { 'PRIMARY' => 'warning', 'UNIQUE' => 'success', 'FULLTEXT' => 'info', default => 'gray' }),
                TextColumn::make('columns_label')->label($this->t('structure.columns'))->fontFamily('mono'),
            ])
            ->paginated(false)
            ->emptyStateHeading($this->t('indexes.empty'))
            ->headerActions([
                Action::make('add_index')->button()->label($this->t('structure.add_index'))->icon('tabler-list-search')->visible($write)
                    ->schema(fn () => [
                        Grid::make(2)->schema([
                            Select::make('type')->label($this->t('structure.type'))->options(['INDEX' => 'INDEX', 'UNIQUE' => 'UNIQUE', 'FULLTEXT' => 'FULLTEXT', 'PRIMARY' => 'PRIMARY KEY'])->default('INDEX')->selectablePlaceholder(false)->live(),
                            TextInput::make('name')->label($this->t('structure.name'))->placeholder($this->t('indexes.auto_name'))->maxLength(64)->visible(fn (Get $get) => $get('type') !== 'PRIMARY'),
                        ]),
                        Select::make('columns')->label($this->t('structure.columns'))->multiple()->required()
                            ->options(collect($this->columns($name))->pluck('name', 'name')->all()),
                    ])
                    ->action(function (array $data) use ($name) {
                        $cols = implode(', ', array_map(fn ($c) => DbSession::quoteName($c), $data['columns']));
                        $indexName = filled($data['name'] ?? null) ? DbSession::quoteName($data['name']) . ' ' : '';
                        $sql = 'ALTER TABLE ' . DbSession::quoteName($name) . ' ADD ' . match ($data['type']) {
                            'PRIMARY' => "PRIMARY KEY ($cols)",
                            'UNIQUE' => "UNIQUE {$indexName}($cols)",
                            'FULLTEXT' => "FULLTEXT {$indexName}($cols)",
                            default => "INDEX {$indexName}($cols)",
                        };
                        $this->change($sql, 'structure', ['table' => $name], $this->t('done'));
                    }),
            ])
            ->recordActions([
                Action::make('drop_index')->label($this->t('indexes.drop'))->icon('tabler-trash')->color('danger')->iconButton()->visible($write)
                    ->requiresConfirmation()
                    ->action(fn (array $record) => $this->change('ALTER TABLE ' . DbSession::quoteName($name) . ($record['name'] === 'PRIMARY' ? ' DROP PRIMARY KEY' : ' DROP INDEX ' . DbSession::quoteName($record['name'])), 'structure', ['table' => $name], $this->t('done'))),
            ]);
    }

    // ---- foreign keys ----

    private function foreignTable(Table $table): Table
    {
        $name = $this->tableName;
        $write = $this->canWrite();
        $rules = ['RESTRICT' => 'RESTRICT', 'CASCADE' => 'CASCADE', 'SET NULL' => 'SET NULL', 'NO ACTION' => 'NO ACTION'];

        return $table
            ->records(fn () => collect($this->session()->foreignKeys($name))->mapWithKeys(fn ($f) => [$f['name'] => $f + [
                'columns_label' => implode(', ', $f['columns']),
                'target' => $f['ref_table'] . ' (' . implode(', ', $f['ref_columns']) . ')',
            ]]))
            ->columns([
                TextColumn::make('name')->label($this->t('structure.name'))->weight('bold'),
                TextColumn::make('columns_label')->label($this->t('structure.columns'))->fontFamily('mono'),
                TextColumn::make('target')->label($this->t('foreign.target'))->fontFamily('mono')
                    ->action(fn (array $record) => $this->openTable($record['ref_table'])),
                TextColumn::make('on_delete')->label('ON DELETE')->badge()->color('gray'),
                TextColumn::make('on_update')->label('ON UPDATE')->badge()->color('gray'),
            ])
            ->paginated(false)
            ->emptyStateHeading($this->t('foreign.empty'))
            ->headerActions([
                Action::make('add_fk')->button()->label($this->t('foreign.add'))->icon('tabler-link-plus')->visible($write)
                    ->schema(fn () => [
                        Select::make('columns')->label($this->t('foreign.source'))->multiple()->required()
                            ->options(collect($this->columns($name))->pluck('name', 'name')->all()),
                        Grid::make(2)->schema([
                            Select::make('ref_table')->label($this->t('foreign.target_table'))->required()->live()->searchable()
                                ->options(array_combine($t = $this->session()->tableNames(false), $t)),
                            Select::make('ref_columns')->label($this->t('foreign.target_columns'))->multiple()->required()
                                ->options(fn (Get $get) => $get('ref_table') ? collect($this->session()->columns($get('ref_table')))->pluck('name', 'name')->all() : []),
                            Select::make('on_delete')->label('ON DELETE')->options($rules)->default('RESTRICT')->selectablePlaceholder(false),
                            Select::make('on_update')->label('ON UPDATE')->options($rules)->default('RESTRICT')->selectablePlaceholder(false),
                        ]),
                    ])
                    ->action(function (array $data) use ($name, $rules) {
                        $cols = implode(', ', array_map(fn ($c) => DbSession::quoteName($c), $data['columns']));
                        $refs = implode(', ', array_map(fn ($c) => DbSession::quoteName($c), $data['ref_columns']));
                        $sql = 'ALTER TABLE ' . DbSession::quoteName($name) . " ADD FOREIGN KEY ($cols) REFERENCES " . DbSession::quoteName($data['ref_table']) . " ($refs)"
                            . ' ON DELETE ' . ($rules[$data['on_delete']] ?? 'RESTRICT') . ' ON UPDATE ' . ($rules[$data['on_update']] ?? 'RESTRICT');
                        $this->change($sql, 'structure', ['table' => $name], $this->t('done'));
                    }),
            ])
            ->recordActions([
                Action::make('drop_fk')->label($this->t('foreign.drop'))->icon('tabler-trash')->color('danger')->iconButton()->visible($write)
                    ->requiresConfirmation()
                    ->action(fn (array $record) => $this->change('ALTER TABLE ' . DbSession::quoteName($name) . ' DROP FOREIGN KEY ' . DbSession::quoteName($record['name']), 'structure', ['table' => $name], $this->t('done'))),
            ]);
    }

    // ------------------------------------------------------------------ SQL console

    public function sqlForm(Schema $schema): Schema
    {
        return $schema->statePath('sqlData')->components([
            CodeEditor::make('code')->hiddenLabel()->language(Language::Sql)
                ->extraAttributes(['style' => 'min-height:12rem']),
        ]);
    }

    public function runSql(): void
    {
        $code = trim((string) ($this->sqlData['code'] ?? ''));
        if ($code === '' || !$this->canSql()) {
            return;
        }

        try {
            $readOnly = !$this->canWrite();
            $report = (new SqlRunner($this->session()))->run($code, $readOnly);
        } catch (Throwable $e) {
            $this->sqlResults = [['sql' => $code, 'type' => 'error', 'error' => $e instanceof PDOException ? SqlRunner::cleanError($e) : $e->getMessage()]];
            $this->sqlSummary = null;

            return;
        }

        $this->sqlResults = $report['results'];
        $this->sqlSummary = $this->t('sql.summary', ['executed' => $report['executed'], 'total' => $report['total'], 'time' => $report['time_ms']]);
        $this->columnCache = [];

        $history = session()->get($this->historyKey(), []);
        array_unshift($history, ['sql' => mb_substr($code, 0, 5000), 'at' => now()->toDateTimeString(), 'ok' => $report['failed'] === 0]);
        session()->put($this->historyKey(), array_slice(array_values(array_unique($history, SORT_REGULAR)), 0, (int) config('database-manager.history_size', 30)));

        $changes = collect(SqlSplitter::split($code))->reject(fn ($s) => SqlSplitter::isReadOnly($s));
        if ($changes->isNotEmpty() && $report['executed'] > 0) {
            $this->log('query', ['sql' => mb_strimwidth($changes->implode('; '), 0, 300, '…'), 'count' => $changes->count()]);
        }
    }

    public function useSnippet(string $kind): void
    {
        $t = $this->tableName ? DbSession::quoteName($this->tableName) : '`table`';
        $cols = $this->tableName ? collect($this->columns($this->tableName))->pluck('name')->map(fn ($c) => DbSession::quoteName($c)) : collect(['`column`']);
        $this->sqlData['code'] = match ($kind) {
            'select' => "SELECT * FROM $t\nWHERE 1\nLIMIT 100;",
            'insert' => "INSERT INTO $t (" . $cols->implode(', ') . ")\nVALUES (" . $cols->map(fn () => '?')->implode(', ') . ');',
            'update' => "UPDATE $t\nSET " . $cols->first() . " = ''\nWHERE 1\nLIMIT 1;",
            'delete' => "DELETE FROM $t\nWHERE 1\nLIMIT 1;",
            'count' => "SELECT COUNT(*) FROM $t;",
            'create' => $this->tableName ? $this->session()->createStatement($this->tableName) . ';' : "CREATE TABLE `new_table` (\n  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,\n  `name` VARCHAR(255) NOT NULL\n);",
            default => $this->sqlData['code'],
        };
    }

    public function useHistory(int $index): void
    {
        $history = session()->get($this->historyKey(), []);
        if (isset($history[$index])) {
            $this->sqlData['code'] = $history[$index]['sql'];
        }
    }

    public function clearHistory(): void
    {
        session()->forget($this->historyKey());
    }

    public function history(): array
    {
        return session()->get($this->historyKey(), []);
    }

    private function historyKey(): string
    {
        return 'database-manager.history.' . $this->databaseId;
    }

    // ------------------------------------------------------------------ import

    public function runImport(): void
    {
        $this->importReport = null;

        try {
            if (!$this->canImport()) {
                throw new RuntimeException(trans('database-manager::strings.errors.no_write'));
            }
            $maxKb = (int) config('database-manager.max_import_mb', 64) * 1024;
            $this->validate(['importFile' => "required|file|max:$maxKb"]);

            $content = $this->importFile->get();
            $filename = strtolower($this->importFile->getClientOriginalName());
            if (str_ends_with($filename, '.gz')) {
                $content = gzdecode($content);
                if ($content === false) {
                    throw new RuntimeException($this->t('import.bad_gzip'));
                }
                $filename = substr($filename, 0, -3);
            }
            if (str_starts_with($content, "\xEF\xBB\xBF")) {
                $content = substr($content, 3);
            }
            @set_time_limit(0);

            $this->importReport = $this->importFormat === 'csv' || str_ends_with($filename, '.csv')
                ? $this->importCsv($content)
                : $this->importSql($content);

            $this->log('import', ['file' => $this->importFile->getClientOriginalName(), 'executed' => $this->importReport['executed']]);
            $this->columnCache = [];
            $this->importFile = null;
        } catch (Throwable $e) {
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                throw $e;
            }
            $this->importReport = ['executed' => 0, 'failed' => 1, 'errors' => [$e instanceof PDOException ? SqlRunner::cleanError($e) : $e->getMessage()], 'time_ms' => 0];
        }
    }

    private function importSql(string $content): array
    {
        $connection = $this->session()->connection();
        $started = microtime(true);
        $executed = 0;
        $errors = [];

        if ($this->importNoForeignChecks) {
            $connection->unprepared('SET FOREIGN_KEY_CHECKS = 0');
        }
        try {
            foreach (SqlSplitter::split($content) as $statement) {
                // A dump may try to switch database: stay in this one.
                if (in_array(SqlSplitter::verb($statement), ['USE'], true) || preg_match('/^CREATE\s+DATABASE/i', $statement)) {
                    continue;
                }
                try {
                    $connection->unprepared($statement);
                    $executed++;
                } catch (PDOException $e) {
                    $errors[] = SqlRunner::cleanError($e) . ' — ' . mb_strimwidth(preg_replace('/\s+/', ' ', $statement), 0, 160, '…');
                    if ($this->importStopOnError) {
                        break;
                    }
                }
            }
        } finally {
            if ($this->importNoForeignChecks) {
                $connection->unprepared('SET FOREIGN_KEY_CHECKS = 1');
            }
        }

        return ['executed' => $executed, 'failed' => count($errors), 'errors' => array_slice($errors, 0, 20), 'time_ms' => round((microtime(true) - $started) * 1000)];
    }

    private function importCsv(string $content): array
    {
        $table = $this->importTable;
        if (!$table || !in_array($table, $this->session()->tableNames(false), true)) {
            throw new RuntimeException($this->t('import.choose_table'));
        }

        $lines = preg_split('/\r\n|\n|\r/', rtrim($content, "\r\n"));
        $separator = match ($this->importSeparator) {
            'comma' => ',', 'semicolon' => ';', 'tab' => "\t",
            default => collect([',', ';', "\t"])->sortByDesc(fn ($s) => substr_count($lines[0] ?? '', $s))->first(),
        };

        $rows = array_map(fn ($line) => str_getcsv($line, $separator, '"', ''), array_filter($lines, fn ($l) => $l !== ''));
        $columns = array_column($this->columns($table), 'name');
        $header = $this->importHeader ? array_map('trim', array_shift($rows) ?? []) : array_slice($columns, 0, count($rows[0] ?? []));
        $unknown = array_diff($header, $columns);
        if ($unknown) {
            throw new RuntimeException($this->t('import.unknown_columns', ['columns' => implode(', ', $unknown)]));
        }

        $session = $this->session();
        $connection = $session->connection();
        $q = DbSession::quoteName($table);
        $names = implode(', ', array_map(fn ($c) => DbSession::quoteName($c), $header));
        $started = microtime(true);
        $executed = 0;
        $errors = [];

        foreach (array_chunk($rows, 200) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $row = array_pad(array_slice($row, 0, count($header)), count($header), null);
                $values[] = '(' . implode(', ', array_map(fn ($v) => $v === null || $v === '\N' ? 'NULL' : $session->quote($v), $row)) . ')';
            }
            try {
                $connection->unprepared("INSERT INTO $q ($names) VALUES " . implode(', ', $values));
                $executed += count($chunk);
            } catch (PDOException $e) {
                $errors[] = SqlRunner::cleanError($e);
                if ($this->importStopOnError) {
                    break;
                }
            }
        }

        return ['executed' => $executed, 'failed' => count($errors), 'errors' => array_slice($errors, 0, 20), 'time_ms' => round((microtime(true) - $started) * 1000), 'rows' => true];
    }

    // ------------------------------------------------------------------ export

    public function startExport(): void
    {
        $database = $this->database();
        if (!$database || !$this->canExport()) {
            return;
        }

        $params = ['database' => $database->id, 'u' => user()->id, 'format' => $this->exportFormat, 'gzip' => $this->exportGzip ? 1 : 0];
        if ($this->exportFormat === 'sql') {
            $params += ['tables' => implode(',', $this->exportTables), 'structure' => $this->exportStructure ? 1 : 0, 'data' => $this->exportData ? 1 : 0, 'drop' => $this->exportDrop ? 1 : 0];
        } else {
            if (!$this->exportTable) {
                Notification::make()->title($this->t('export.choose_table'))->warning()->send();

                return;
            }
            $params += ['table' => $this->exportTable, 'sep' => $this->exportSeparator];
        }

        $url = URL::temporarySignedRoute('database-manager.export', now()->addMinutes(5), $params);
        $this->js('window.location.href = ' . json_encode($url));
    }

    // ------------------------------------------------------------------ view data

    /** Largest upload PHP and Livewire accept, in megabytes. */
    public function uploadLimitMb(): int
    {
        $toMb = function (string $value): int {
            $value = trim($value);
            $number = (float) $value;

            return (int) match (strtolower(substr($value, -1))) {
                'g' => $number * 1024,
                'k' => $number / 1024,
                'm' => $number,
                default => $number / 1048576,
            };
        };
        $limits = array_filter([$toMb((string) ini_get('upload_max_filesize')), $toMb((string) ini_get('post_max_size'))]);
        $rules = config('livewire.temporary_file_upload.rules');
        foreach ((array) (is_string($rules) ? explode('|', $rules) : $rules) as $rule) {
            if (is_string($rule) && preg_match('/^max:(\d+)$/', $rule, $m)) {
                $limits[] = (int) floor($m[1] / 1024);
            }
        }

        return $limits ? max(1, min($limits)) : 64;
    }

    public function tableList(): array
    {
        if ($this->connectionError || !$this->database()) {
            return [];
        }
        try {
            return $this->session()->tables();
        } catch (Throwable) {
            return [];
        }
    }

    public function info(): array
    {
        try {
            $info = $this->session()->info();
            $info['triggers'] = $this->session()->triggers();
            $info['routines'] = $this->session()->routines();

            return $info;
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
