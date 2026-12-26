<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * COAlyst — the company's certificate-of-analysis program — handed to the
 * people who need it without anybody installing anything.
 *
 * It ships as one self-contained HTML file: no external scripts, no network
 * calls of its own. Served from here rather than from the public folder so it
 * sits behind the same login as the rest of the system, and the installers are
 * offered beside it for anyone who would rather have the desktop version.
 */
class CoalystController extends Controller
{
    /** The downloads on offer, and what each one is. */
    private const FILES = [
        'windows' => ['COAlyst-Setup-3.0.0.exe', 'application/vnd.microsoft.portable-executable'],
        'mac'     => ['COAlyst-Mac-Installer.zip', 'application/zip'],
        'readme'  => ['README.txt', 'text/plain'],
    ];

    public static function canUse(?User $user): bool
    {
        return (bool) $user?->can('coalyst.use');
    }

    public function index(Request $request): Response
    {
        abort_unless(self::canUse($request->user()), 403);

        return Inertia::render('erp/coalyst/index', [
            'pageTitle' => 'COAlyst',
            'version'   => '3.0.0',
        ]);
    }

    /**
     * The program itself.
     *
     * Sent as a whole page rather than through Inertia: it is a complete
     * document with its own markup, and it opens in a tab of its own so that
     * printing a certificate behaves the way printing should.
     */
    public function app(Request $request): HttpResponse
    {
        abort_unless(self::canUse($request->user()), 403);

        return response(file_get_contents($this->path('coalyst-3.0.0.html')))
            ->header('Content-Type', 'text/html; charset=utf-8')
            // Its own storage is per browser, so there is nothing to keep
            // fresh but the program itself.
            ->header('Cache-Control', 'private, max-age=3600');
    }

    public function download(Request $request, string $which): BinaryFileResponse
    {
        abort_unless(self::canUse($request->user()), 403);

        validator(['which' => $which], ['which' => ['required', Rule::in(array_keys(self::FILES))]])->validate();

        [$name, $type] = self::FILES[$which];

        return response()->download($this->path($name), $name, ['Content-Type' => $type]);
    }

    private function path(string $name): string
    {
        $path = resource_path('tools/coalyst/'.$name);

        abort_unless(is_file($path), 404);

        return $path;
    }
}
