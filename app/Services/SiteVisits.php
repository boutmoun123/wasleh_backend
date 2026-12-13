<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SiteVisits
{
    public function record(Request $request): void
    {
        if (config('features.admin_dashboard') !== true) {
            return;
        }

        $visitor = hash_hmac('sha256', today()->toDateString().'|'.$request->ip().'|'.mb_substr($request->userAgent() ?? '', 0, 500), config('app.key'));
        DB::table('site_visits')->insertOrIgnore([
            'visitor_hash' => $visitor, 'visited_on' => today()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
