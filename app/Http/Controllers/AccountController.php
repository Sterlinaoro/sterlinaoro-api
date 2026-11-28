<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AccountController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'email' => $user->email,
            'creato_il' => $user->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    public function destroy(Request $request): Response
    {
        $user = $request->user();

        DB::transaction(function () use ($user) {
            // personal_access_tokens non ha chiave esterna verso users; quote_requests va a cascata.
            $user->tokens()->delete();
            $user->delete();
        });

        return response()->noContent();
    }
}
