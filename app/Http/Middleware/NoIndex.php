<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NoIndex
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === 404 || $this->shouldNoIndex($request)) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    protected function shouldNoIndex(Request $request): bool
    {
        $routeName = $request->route()?->getName();
        if ($routeName !== null && (
            str_starts_with($routeName, 'admin.')
            || str_starts_with($routeName, 'student.')
            || str_starts_with($routeName, 'agent.')
            || str_starts_with($routeName, 'test.')
            || in_array($routeName, ['login', 'register', 'logout', 'forgot-password', 'verify-code', 'reset-password', 'profile', 'notifications', 'search', 'error', 'certificates.verify'], true)
        )) {
            return true;
        }

        $path = trim($request->path(), '/');
        foreach ([
            'admin', 'student', 'agent', 'settings', 'profile', 'notifications',
            'checkout', 'cart', 'search', 'login', 'register', 'logout',
            'forgot-password', 'verify-code', 'reset-password', 'auth', 'dashboard',
            'my-courses', 'test', 'media', 'orders', 'payment', 'error', 'verify-certificate', 'certificates',
        ] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
