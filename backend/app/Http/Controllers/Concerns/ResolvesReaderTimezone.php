<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * The time zone a response is written in: ?timezone= (an IANA name such as Asia/Riyadh), else
 * the signed-in user's, else the app's, else UTC. Names PHP does not know are skipped.
 */
trait ResolvesReaderTimezone
{
    protected function timezone(Request $request): string
    {
        $candidates = [$request->query('timezone'), data_get($request->user(), 'timezone'), config('app.timezone')];

        foreach ($candidates as $timezone) {
            if (is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                return $timezone;
            }
        }

        return 'UTC';
    }
}
