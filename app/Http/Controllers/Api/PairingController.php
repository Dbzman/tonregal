<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DevicePairing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Kopplung eines Rechners ohne Abtippen von Tokens: Der Agent holt einen
 * kurzen Code, der Mensch bestätigt ihn im Browser, der Agent holt sich
 * danach das Token ab.
 */
class PairingController extends Controller
{
    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'platform' => ['nullable', 'string', 'max:50'],
        ]);

        $pairing = DevicePairing::create([
            'code' => DevicePairing::newCode(),
            'name' => $data['name'],
            'platform' => $data['platform'] ?? null,
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'pairing_id' => $pairing->id,
            'code' => $pairing->code,
            'url' => url('/admin/pair?code='.urlencode($pairing->code)),
            'expires_at' => $pairing->expires_at->toIso8601String(),
        ], 201);
    }

    public function poll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pairing_id' => ['required', 'integer'],
        ]);

        $pairing = DevicePairing::find($data['pairing_id']);

        if ($pairing === null) {
            return response()->json(['status' => 'unbekannt'], 404);
        }

        if ($pairing->isExpired() && $pairing->approved_at === null) {
            return response()->json(['status' => 'abgelaufen'], 410);
        }

        if ($pairing->approved_at === null) {
            return response()->json(['status' => 'wartet'], 202);
        }

        if ($pairing->token === null) {
            return response()->json(['status' => 'bereits abgeholt'], 409);
        }

        $token = $pairing->token;

        // Das Token wird genau einmal herausgegeben.
        $pairing->forceFill(['token' => null])->save();

        return response()->json([
            'status' => 'verbunden',
            'token' => $token,
            'device' => $pairing->device?->name,
            'user' => $pairing->user?->name,
        ]);
    }
}
