<?php

namespace Xolli\DatabaseManager\Http\Controllers;

use App\Facades\Activity;
use App\Models\Database;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Xolli\DatabaseManager\Filament\Server\Pages\DatabaseManager;
use Xolli\DatabaseManager\Services\DbSession;
use Xolli\DatabaseManager\Services\Dumper;

/**
 * Streams an export. Reached through a short-lived signed link made by the page,
 * and checks the permissions again: a link only works for the user it was made for.
 */
class ExportController extends Controller
{
    public function __invoke(Request $request, Database $database): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user && (int) $request->query('u') === $user->id, 403);
        abort_unless(DatabaseManager::canExportDatabase($user, $database), 403);

        @set_time_limit(0);

        $session = new DbSession($database);
        $dumper = new Dumper($session);
        $format = (string) $request->query('format', 'sql');
        $gzip = $request->boolean('gzip');
        $existing = $session->tableNames();
        $tables = [];
        $table = '';

        if ($format === 'sql') {
            $tables = array_values(array_intersect(array_filter(explode(',', (string) $request->query('tables', ''))), $existing)) ?: $existing;
            $base = $database->database . (count($tables) === 1 ? '-' . $tables[0] : '');
            $extension = 'sql';
        } else {
            $table = (string) $request->query('table', '');
            abort_unless(in_array($table, $existing, true), 404);
            $base = $database->database . '-' . $table;
            $extension = $format === 'json' ? 'json' : 'csv';
        }

        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $base) . '-' . now()->format('Ymd-His') . '.' . $extension . ($gzip ? '.gz' : '');

        Activity::event('server:database-manager.export')
            ->subject($database->server)
            ->property(['database' => $database->database, 'format' => $format . ($gzip ? '.gz' : '')])
            ->log();

        return response()->streamDownload(function () use ($dumper, $format, $request, $gzip, $tables, $table) {
            $deflate = $gzip ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]) : null;
            $write = function (string $chunk) use ($deflate) {
                echo $deflate ? deflate_add($deflate, $chunk, ZLIB_NO_FLUSH) : $chunk;
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };

            match ($format) {
                'csv' => $dumper->csv($table, $request->query('sep') === 'semicolon' ? ';' : ($request->query('sep') === 'tab' ? "\t" : ','), $request->boolean('header', true), $write),
                'json' => $dumper->json($table, $write),
                default => $dumper->sql($tables, $request->boolean('structure', true), $request->boolean('data', true), $request->boolean('drop', true), $write),
            };

            if ($deflate) {
                echo deflate_add($deflate, '', ZLIB_FINISH);
            }
        }, $filename, [
            'Content-Type' => $gzip ? 'application/gzip' : match ($format) { 'csv' => 'text/csv; charset=UTF-8', 'json' => 'application/json', default => 'application/sql' },
            'X-Accel-Buffering' => 'no',
            'Cache-Control' => 'no-store',
        ]);
    }
}
