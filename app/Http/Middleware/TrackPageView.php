<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class TrackPageView
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Run tracking in a silent block so it never slows down or affects user requests
        try {
            // Only track standard GET page views (skip POST/PUT/DELETE/AJAX noise)
            if (!$request->isMethod('get')) {
                return $response;
            }

            // 1. Never track Admin actions or admin console
            if ($request->is('admin*') || $request->is('*/admin*') || session('admin_authenticated')) {
                return $response;
            }
            if (Auth::check() && Auth::user()->is_admin) {
                return $response;
            }

            // 2. Ignore assets, health-checks, API heartbeats, and internal pings
            if ($request->is('up', 'favicon.ico', 'robots.txt', 'sitemap.xml', 'sitemap', 'api/*', 'build/*', 'assets/*', '*.css', '*.js', '*.png', '*.jpg', '*.jpeg', '*.gif', '*.svg', '*.webp', '*.woff', '*.woff2', '*.ico', '*.map')) {
                return $response;
            }

            // 3. Filter out automated bots, spiders, and crawlers
            $ua = substr((string)$request->userAgent(), 0, 500);
            $lowerUa = strtolower($ua);
            if (empty($ua) || str_contains($lowerUa, 'bot') || str_contains($lowerUa, 'crawl') ||
                str_contains($lowerUa, 'spider') || str_contains($lowerUa, 'slurp') ||
                str_contains($lowerUa, 'headless') || str_contains($lowerUa, 'curl') ||
                str_contains($lowerUa, 'wget') || str_contains($lowerUa, 'python') ||
                str_contains($lowerUa, 'postman')) {
                return $response;
            }

            // 4. Detect accurate client IP (Cloudflare, OpenResty/Nginx, LiteSpeed, cPanel proxy support)
            $ip = $request->header('CF-Connecting-IP')
                ?: $request->header('X-Real-IP')
                ?: ($request->header('X-Forwarded-For') ? trim(explode(',', $request->header('X-Forwarded-For'))[0]) : null)
                ?: $request->ip();

            $cleanIp = substr(trim((string)($ip ?: '127.0.0.1')), 0, 45);
            if ($cleanIp === '::1') {
                $cleanIp = '127.0.0.1';
            }

            $url = '/' . ltrim($request->path(), '/');
            if ($url === '//') {
                $url = '/';
            }
            $url = substr($url, 0, 255);

            // 5. Short 10-second debounce per IP + URL so double-clicks don't duplicate,
            //    while real repeat visits and multi-page browsing are accurately counted.
            $cacheKey = 'pv_dedup_' . md5($cleanIp . '_' . $url);
            try {
                if (Cache::has($cacheKey)) {
                    return $response;
                }
                Cache::put($cacheKey, 1, 10);
            } catch (\Throwable $cacheEx) {
                // Continue logging even if cache backend is unavailable
            }

            // Ensure page_views table exists if running on a fresh database
            if (!Schema::hasTable('page_views')) {
                DB::statement("CREATE TABLE IF NOT EXISTS `page_views` (
                    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `ip_address` VARCHAR(45) NOT NULL,
                    `url` VARCHAR(255) NOT NULL,
                    `route_name` VARCHAR(100) DEFAULT NULL,
                    `method` VARCHAR(10) DEFAULT 'GET',
                    `user_agent` TEXT DEFAULT NULL,
                    `referer` VARCHAR(255) DEFAULT NULL,
                    `user_id` INT(11) DEFAULT NULL,
                    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_pv_ip` (`ip_address`),
                    KEY `idx_pv_url` (`url`),
                    KEY `idx_pv_created` (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }

            $routeName = $request->route() ? substr((string)$request->route()->getName(), 0, 100) : null;
            $method = substr($request->method(), 0, 10);
            $referer = substr((string)$request->header('referer'), 0, 255);
            $userId = Auth::id() ?: null;
            $now = now()->toDateTimeString();

            DB::table('page_views')->insert([
                'ip_address' => $cleanIp,
                'url'        => $url,
                'route_name' => $routeName,
                'method'     => $method,
                'user_agent' => $ua,
                'referer'    => $referer ?: null,
                'user_id'    => $userId,
                'created_at' => $now,
            ]);
        } catch (\Throwable $e) {
            // Silently ignore so user experience is never interrupted
        }

        return $response;
    }
}
