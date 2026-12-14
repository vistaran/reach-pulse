<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyAgentApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = (string) config('agent.api_key', '');
        if ($configured === '') {
            return response()->json([
                'message' => 'Agent API key is not configured.',
            ], 503);
        }

        $provided = (string) ($request->header('X-Api-Key') ?: '');
        if ($provided === '' && $request->bearerToken()) {
            $provided = (string) $request->bearerToken();
        }

        if ($provided === '' || !hash_equals($configured, $provided)) {
            return response()->json([
                'message' => 'Invalid API key.',
            ], 401);
        }

        return $next($request);
    }
}
