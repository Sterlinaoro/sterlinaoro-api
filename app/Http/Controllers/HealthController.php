<?php

namespace App\Http\Controllers;

use App\Models\Price;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $last = Price::query()->orderByDesc('recorded_at')->value('recorded_at');

        return response()->json([
            'ok' => true,
            'prezzo_aggiornato' => $last !== null && $last >= now()->subMinutes(15),
        ]);
    }
}
