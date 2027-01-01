<?php

namespace YSiteKit\Logs;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Media\MediaFile;

/**
 * Systém > Záznamy (the logs admin area, AdminAreas) - the end of a log in
 * storage/logs (laravel.log, slow-requests.log, slow-queries.log) without
 * FTP, and the whole file as a download (LogFiles).
 */
class LogsController
{
    public const RESOURCE = 'admin.logs';

    public const LINE_OPTIONS = [200, 500, 2000];

    public function index(Request $request): mixed
    {
        $files = LogFiles::all();
        $file = $files->contains('name', $request->query('file'))
            ? $request->query('file')
            : ($files->contains('name', 'laravel.log') ? 'laravel.log' : $files->first()['name'] ?? null);
        $lines = in_array((int) $request->query('lines'), self::LINE_OPTIONS, true)
            ? (int) $request->query('lines')
            : self::LINE_OPTIONS[0];

        return AdminAreas::pages()->render(self::RESOURCE, 'index', [
            'files' => $files->map(fn (array $log) => [
                'name' => $log['name'],
                'size' => MediaFile::formatBytes($log['size']),
                'modifiedAt' => $log['modifiedAt']->format('d.m.Y H:i'),
                'downloadUrl' => route('admin.logs.download', $log['name']),
            ]),
            'file' => $file,
            'lines' => $lines,
            'lineOptions' => self::LINE_OPTIONS,
            'log' => fn () => $file ? LogFiles::tail(LogFiles::path($file), $lines) : null,
        ]);
    }

    public function download(string $file): BinaryFileResponse
    {
        $path = LogFiles::path($file) ?? abort(404);

        return response()->download($path, $file, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
