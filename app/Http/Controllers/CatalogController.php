<?php

namespace App\Http\Controllers;

use App\Catalog\WordPressCatalogClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class CatalogController extends Controller
{
    public function show(WordPressCatalogClient $client): JsonResponse
    {
        $payload = Cache::get('catalogo.attuale');

        if ($payload === null) {
            $payload = $client->fetch();
            if ($payload !== null) {
                Cache::put('catalogo.attuale', $payload, 3600);
                Cache::forever('catalogo.ultimo', $payload);
            } else {
                $payload = Cache::get('catalogo.ultimo');
            }
        }

        if ($payload === null) {
            return response()->json(['error' => 'catalogo_non_disponibile'], 503);
        }

        return response()->json($payload);
    }
}
