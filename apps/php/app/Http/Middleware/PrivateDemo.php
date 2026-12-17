<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrivateDemo
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('app.cloud_demo') && app()->environment(['local', 'testing'])) {
            return $next($request);
        }

        $expected = (string) config('app.demo_password_hash');
        if ($expected === '' || $request->getUser() !== 'rosetta'
            || ! hash_equals($expected, hash('sha256', (string) $request->getPassword()))) {
            return response('Authentication required.', 401, [
                'WWW-Authenticate' => 'Basic realm="Rosetta"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
