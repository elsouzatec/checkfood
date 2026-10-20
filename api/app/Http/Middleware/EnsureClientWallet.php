<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureClientWallet
{
    /**
     * Rotas da conta do cliente (/client/*) só valem com a carteira digital
     * ligada no restaurante. Desligada, o app esconde a conta e o cliente
     * entra na mesa só pelo telefone. Uso: middleware('client.wallet').
     */
    public function handle(Request $request, Closure $next): Response
    {
        $restaurant = $request->user()?->restaurant;

        if (!$restaurant || !$restaurant->walletEnabled()) {
            return response()->json([
                'message'         => 'Este restaurante não oferece a conta de cliente no momento.',
                'wallet_disabled' => true,
            ], 403);
        }

        return $next($request);
    }
}
