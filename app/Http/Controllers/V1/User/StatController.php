<?php

namespace App\Http\Controllers\V1\User;

use App\Support\TrafficCalendar;
use App\Http\Controllers\Controller;
use App\Http\Resources\TrafficLogResource;
use App\Services\TrafficUsage;
use Illuminate\Http\Request;

class StatController extends Controller
{
    public function getTrafficLog(Request $request)
    {
        $startDate = TrafficCalendar::now()->startOfMonth()->timestamp;
        $records = TrafficUsage::logs($request->user()->id, $startDate)->get()->map(TrafficUsage::format(...));
        return $this->success(TrafficLogResource::collection($records));
    }
}
