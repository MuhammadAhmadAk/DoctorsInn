<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\Course;
use App\Services\SeoService;
use App\Services\SiteContentService;
use Illuminate\Support\Facades\Cache;

class SeoController extends Controller
{
    public function sitemap()
    {
        $version = (int) Cache::get(SiteContentService::CACHE_SITEMAP_VERSION, 1);
        $cacheKey = 'seo_sitemap_xml_v1_' . $version . '_' . now()->format('YmdHi');

        $xml = Cache::remember($cacheKey, 300, function () {
            return $this->buildSitemapXml();
        });

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    public function robots()
    {
        $base = SeoService::baseUrl();
        $lines = [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /student',
            'Disallow: /agent',
            'Disallow: /settings',
            'Disallow: /profile',
            'Disallow: /notifications',
            'Disallow: /checkout',
            'Disallow: /cart',
            'Disallow: /my-courses',
            'Disallow: /search',
            'Disallow: /login',
            'Disallow: /register',
            'Disallow: /logout',
            'Disallow: /forgot-password',
            'Disallow: /verify-code',
            'Disallow: /reset-password',
            'Disallow: /auth',
            'Disallow: /dashboard',
            'Disallow: /test',
            'Disallow: /media',
            'Disallow: /orders',
            'Disallow: /error',
            '',
            'Sitemap: ' . $base . '/sitemap.xml',
            '',
        ];

        return response(implode("\n", $lines), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    protected function buildSitemapXml(): string
    {
        $urls = [];

        $staticRoutes = [
            'home',
            'about',
            'faq',
            'contact',
            'privacy-policy',
            'terms-conditions',
            'e-library',
            'tests',
            'course',
            'blog',
        ];

        foreach ($staticRoutes as $routeName) {
            $loc = SeoService::canonicalFromRoute($routeName);
            $urls[$loc] = ['loc' => $loc, 'lastmod' => null];
        }

        try {
            $courses = Course::query()
                ->where('is_active', true)
                ->select(['slug', 'updated_at'])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            foreach ($courses as $course) {
                if (! $course->slug) {
                    continue;
                }
                $loc = SeoService::canonicalFromRoute('course-details', ['slug' => $course->slug]);
                $urls[$loc] = [
                    'loc' => $loc,
                    'lastmod' => $course->updated_at?->toAtomString(),
                ];
            }
        } catch (\Throwable $e) {
            // Keep static URLs if the courses table is unavailable.
        }

        try {
            $blogs = Blog::query()
                ->publiclyVisible()
                ->select(['slug', 'updated_at', 'published_at'])
                ->orderBy('sort_order')
                ->orderByDesc('published_at')
                ->get();

            foreach ($blogs as $blog) {
                if (! $blog->slug) {
                    continue;
                }
                $loc = SeoService::canonicalFromRoute('blog-details', ['slug' => $blog->slug]);
                $urls[$loc] = [
                    'loc' => $loc,
                    'lastmod' => ($blog->updated_at ?? $blog->published_at)?->toAtomString(),
                ];
            }
        } catch (\Throwable $e) {
            // Keep static and course URLs if the blogs table is unavailable.
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $entry) {
            $xml .= "  <url>\n";
            $xml .= '    <loc>' . $this->xmlEscape($entry['loc']) . "</loc>\n";
            if (! empty($entry['lastmod'])) {
                $xml .= '    <lastmod>' . $this->xmlEscape($entry['lastmod']) . "</lastmod>\n";
            }
            $xml .= "  </url>\n";
        }
        $xml .= '</urlset>' . "\n";

        return $xml;
    }

    protected function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
