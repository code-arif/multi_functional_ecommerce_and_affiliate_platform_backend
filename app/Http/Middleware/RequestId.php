<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * P7 — one correlation id per request.
 *
 * A caller-supplied `X-Request-Id` is honoured when it is well formed (so a
 * gateway or mobile client can join its logs to ours); anything else is
 * replaced with a fresh ULID. The id is put into the log context and echoed on
 * the response, which is what makes a 5xx report traceable from the alert to
 * the exact log lines.
 */
class RequestId
{
    private const PATTERN = '/^[A-Za-z0-9._-]{8,64}$/';

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = $request->header('X-Request-Id');

        $requestId = is_string($incoming) && preg_match(self::PATTERN, $incoming)
            ? $incoming
            : (string) Str::ulid();

        $request->attributes->set('request_id', $requestId);

        Log::withContext([
            'request_id' => $requestId,
            'path' => $request->path(),
            'method' => $request->method(),
        ]);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }
}
