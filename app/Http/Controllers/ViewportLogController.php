<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Screen measurements from the iPhone Home screen app (owner 2026-12-09): the bottom bar floats mid-screen now and
 * then, and these show what the phone measures at that moment. Only numbers and the page path; written to
 * storage/logs/ios-viewport.log, nothing in the database. Taken out once the cause is known.
 */
class ViewportLogController extends Controller
{
    private const NUMBERS = ['inner', 'max', 'screen', 'vvh', 'vvtop', 'scale', 'y', 'doc', 'navtop', 'navbot', 'headtop', 'ghost', 'shift'];

    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', 'in:start,off,ok'],
            'path' => ['nullable', 'string', 'max:120'],
            'focus' => ['nullable', 'string', 'max:20'],
            'after' => ['nullable', 'string', 'max:20'],
        ] + array_fill_keys(self::NUMBERS, ['nullable', 'numeric', 'between:-100000,100000']));

        Log::build(['driver' => 'single', 'path' => storage_path('logs/ios-viewport.log')])
            ->info('user '.$request->user()->id, $data);

        return response()->noContent();
    }
}
