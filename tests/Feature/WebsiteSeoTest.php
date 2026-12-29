<?php

namespace Tests\Feature;

use App\Models\Blog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class WebsiteSeoTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['seo.canonical_base_url' => 'https://example.test']);
    }

    protected function headTitle(string $html): ?string
    {
        return preg_match('#<title>(.*?)</title>#s', $html, $m) ? html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5) : null;
    }

    protected function metaContent(string $html, string $attribute, string $value): ?string
    {
        $pattern = '#<meta\s+[^>]*' . preg_quote($attribute, '#') . '="' . preg_quote($value, '#') . '"[^>]*content="([^"]*)"#i';
        if (preg_match($pattern, $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
        }
        $patternReversed = '#<meta\s+[^>]*content="([^"]*)"[^>]*' . preg_quote($attribute, '#') . '="' . preg_quote($value, '#') . '"#i';
        return preg_match($patternReversed, $html, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5) : null;
    }

    /** @return array<int, array<string, mixed>> */
    protected function jsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);
        $schemas = [];
        foreach ($matches[1] as $json) {
            $decoded = json_decode(html_entity_decode($json, ENT_QUOTES | ENT_HTML5), true);
            $this->assertIsArray($decoded, 'JSON-LD must be valid JSON');
            $this->assertArrayHasKey('@context', $decoded);
            $schemas[] = $decoded;
        }
        return $schemas;
    }

    protected function canonicalCount(string $html): int
    {
        return substr_count($html, '<link rel="canonical"');
    }

    protected function canonicalHref(string $html): ?string
    {
        return preg_match('#<link rel="canonical" href="([^"]*)"#i', $html, $m) ? $m[1] : null;
    }

    public function test_home_has_unique_grounded_metadata_canonical_og_and_structured_data(): void
    {
        $response = $this->get(route('home'));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertSame('DoctorsInnElite | Pakistan #1 MDCAT Preparation Platform', $this->headTitle($html));
        $this->assertNotEmpty($this->metaContent($html, 'name', 'description'));
        $this->assertSame('index, follow', $this->metaContent($html, 'name', 'robots'));
        $this->assertSame('https://example.test/', $this->canonicalHref($html));
        $this->assertSame(1, $this->canonicalCount($html));
        $this->assertSame('https://example.test/', $this->metaContent($html, 'property', 'og:url'));
        $this->assertSame('website', $this->metaContent($html, 'property', 'og:type'));
        $this->assertNotEmpty($this->metaContent($html, 'property', 'og:title'));
        $this->assertNotEmpty($this->metaContent($html, 'property', 'og:image'));
        $this->assertNotEmpty($this->metaContent($html, 'name', 'twitter:title'));
        $this->assertStringContainsString('lang="en"', $html);

        $schemas = $this->jsonLd($html);
        $types = array_column($schemas, '@type');
        $this->assertContains('Organization', $types);
        $this->assertContains('WebSite', $types);
        $website = collect($schemas)->firstWhere('@type', 'WebSite');
        $this->assertSame('https://example.test/search?q={search_term_string}', $website['potentialAction']['target']);
        $this->assertArrayNotHasKey('aggregateRating', $website);
    }

    public function test_static_pages_have_distinct_titles_canonicals_breadcrumbs_and_no_duplicate_meta(): void
    {
        $titles = [];
        foreach (['about', 'faq', 'contact', 'privacy-policy', 'terms-conditions', 'e-library', 'tests', 'course', 'blog'] as $routeName) {
            $response = $this->get(route($routeName));
            $response->assertOk();
            $html = $response->getContent();

            $title = $this->headTitle($html);
            $this->assertNotEmpty($title, $routeName . ' title missing');
            $titles[$routeName] = $title;
            $this->assertNotEmpty($this->metaContent($html, 'name', 'description'), $routeName . ' description missing');
            $this->assertSame(1, $this->canonicalCount($html), $routeName . ' canonical count');
            $this->assertStringStartsWith('https://example.test/', (string) $this->canonicalHref($html));
            $this->assertSame('index, follow', $this->metaContent($html, 'name', 'robots'));

            $schemas = $this->jsonLd($html);
            $this->assertContains('BreadcrumbList', array_column($schemas, '@type'), $routeName . ' breadcrumb missing');
            $this->assertSame(1, substr_count($html, 'property="og:title"'), $routeName . ' duplicate og:title');
        }

        $this->assertCount(count($titles), array_unique($titles));
    }

    public function test_blog_detail_uses_custom_seo_fields_article_metadata_and_grounded_schema(): void
    {
        $blog = $this->makeBlog('seo-custom-blog', null, [
            'title' => 'How to Prepare for MDCAT Biology',
            'short_description' => 'Biology preparation guide for MDCAT students.',
            'content' => ['Cells and genetics are high-yield topics for MDCAT Biology.'],
            'status' => Blog::STATUS_PUBLISHED,
            'is_published' => true,
            'published_at' => now()->subDays(3)->startOfSecond(),
            'author' => [
                'name' => 'Dr. Ayesha Malik',
                'designation' => 'Biology Mentor',
                'image' => 'frontend/img/blog/blog-author.jpg',
                'bio' => 'Medical educator.',
            ],
            'tags' => ['MDCAT', 'Biology'],
            'seo_title' => 'Custom MDCAT Biology SEO Title',
            'meta_description' => 'Custom meta description for MDCAT Biology preparation.',
            'canonical_url' => 'https://example.test/blog/custom-canonical-path',
        ]);

        $response = $this->get(route('blog-details', $blog->slug));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertSame('Custom MDCAT Biology SEO Title', $this->headTitle($html));
        $this->assertSame('Custom meta description for MDCAT Biology preparation.', $this->metaContent($html, 'name', 'description'));
        $this->assertSame('https://example.test/blog/custom-canonical-path', $this->canonicalHref($html));
        $this->assertSame(1, $this->canonicalCount($html));
        $this->assertSame('article', $this->metaContent($html, 'property', 'og:type'));
        $this->assertSame('Custom MDCAT Biology SEO Title', $this->metaContent($html, 'property', 'og:title'));
        $this->assertSame('Custom MDCAT Biology SEO Title', $this->metaContent($html, 'name', 'twitter:title'));
        $this->assertSame('Custom meta description for MDCAT Biology preparation.', $this->metaContent($html, 'property', 'og:description'));
        $this->assertNotEmpty($this->metaContent($html, 'property', 'article:published_time'));
        $this->assertNotEmpty($this->metaContent($html, 'property', 'article:modified_time'));
        $this->assertSame('index, follow', $this->metaContent($html, 'name', 'robots'));

        $schemas = $this->jsonLd($html);
        $article = collect($schemas)->firstWhere('@type', 'BlogPosting');
        $this->assertNotNull($article);
        $this->assertSame('How to Prepare for MDCAT Biology', $article['headline']);
        $this->assertSame('Dr. Ayesha Malik', $article['author']['name']);
        $this->assertSame('https://example.test/blog/custom-canonical-path', $article['mainEntityOfPage']);
        $this->assertNotEmpty($article['datePublished']);
        $this->assertArrayNotHasKey('aggregateRating', $article);
        $this->assertArrayNotHasKey('offers', $article);
        $this->assertContains('BreadcrumbList', array_column($schemas, '@type'));
    }

    public function test_course_detail_has_grounded_course_schema_and_unknown_course_is_404(): void
    {
        $course = $this->makeCourse('seo-course', null, [
            'title' => 'MDCAT Complete Course',
            'overview' => 'Full MDCAT preparation with live lectures and mock tests.',
            'category_name' => 'MDCAT',
        ]);

        $response = $this->get(route('course-details', $course->slug));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertSame('MDCAT Complete Course | DoctorsInnElite', $this->headTitle($html));
        $this->assertNotEmpty($this->metaContent($html, 'name', 'description'));
        $this->assertSame('https://example.test/courses/' . $course->slug, $this->canonicalHref($html));
        $this->assertSame(1, $this->canonicalCount($html));

        $schemas = $this->jsonLd($html);
        $courseSchema = collect($schemas)->firstWhere('@type', 'Course');
        $this->assertNotNull($courseSchema);
        $this->assertSame('MDCAT Complete Course', $courseSchema['name']);
        $this->assertSame('Organization', $courseSchema['provider']['@type']);
        $this->assertArrayNotHasKey('offers', $courseSchema);
        $this->assertArrayNotHasKey('aggregateRating', $courseSchema);

        $missing = $this->get(route('course-details', 'missing-course-slug'));
        $missing->assertNotFound();
        $missingHtml = $missing->getContent();
        $this->assertSame('noindex, nofollow', $this->metaContent($missingHtml, 'name', 'robots'));
        $this->assertStringNotContainsString('rel="canonical"', $missingHtml);
        $this->assertStringContainsString('Page Not Found', $missingHtml);
    }

    public function test_course_detail_junk_overview_falls_back_to_grounded_summary(): void
    {
        $course = $this->makeCourse('seo-junk-overview', null, [
            'title' => 'MDCAT',
            'overview' => 'afsagadsg',
            'lessons' => '6 Lectures',
            'instructor' => 'DoctorInn',
        ]);

        $response = $this->get(route('course-details', $course->slug));
        $response->assertOk();
        $description = $this->metaContent($response->getContent(), 'name', 'description');

        $this->assertStringContainsString('MDCAT', $description);
        $this->assertStringContainsString('6 Lectures', $description);
        $this->assertStringContainsString('DoctorInn', $description);
        $this->assertStringNotContainsString('afsagadsg', $description);
    }

    public function test_404_page_handling_is_noindex_and_reuses_public_layout(): void
    {
        $response = $this->get('/this-route-does-not-exist-anywhere');
        $response->assertNotFound();
        $html = $response->getContent();

        $this->assertSame('404 Page Not Found | DoctorsInnElite', $this->headTitle($html));
        $this->assertSame('noindex, nofollow', $this->metaContent($html, 'name', 'robots'));
        $this->assertStringNotContainsString('rel="canonical"', $html);
        $this->assertStringContainsString('Back to Home', $html);
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
    }

    public function test_sitemap_is_valid_xml_contains_only_eligible_public_urls_and_invalidates_cache(): void
    {
        $activeCourse = $this->makeCourse('public-seo-course', null, ['title' => 'Public SEO Course', 'is_active' => true]);
        $inactiveCourse = $this->makeCourse('hidden-seo-course', null, ['title' => 'Hidden SEO Course', 'is_active' => false]);
        $published = $this->makeBlog('sitemap-published-blog', null, [
            'title' => 'Sitemap Published Blog',
            'status' => Blog::STATUS_PUBLISHED,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);
        $draft = $this->makeBlog('sitemap-draft-blog', null, [
            'title' => 'Sitemap Draft Blog',
            'status' => Blog::STATUS_DRAFT,
            'is_published' => false,
        ]);
        $archived = $this->makeBlog('sitemap-archived-blog', null, [
            'title' => 'Sitemap Archived Blog',
            'status' => Blog::STATUS_ARCHIVED,
            'is_published' => false,
            'archived_at' => now(),
        ]);
        $future = $this->makeBlog('sitemap-future-blog', null, [
            'title' => 'Sitemap Future Blog',
            'status' => Blog::STATUS_SCHEDULED,
            'is_published' => true,
            'published_at' => now()->addDay(),
        ]);

        $response = $this->get(route('sitemap'));
        $response->assertOk();
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('content-type'));

        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml, 'Sitemap must be valid XML');
        $xml->registerXPathNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $locs = array_map('strval', $xml->xpath('//sm:url/sm:loc'));
        $this->assertNotEmpty($locs);
        $this->assertSame(count($locs), count(array_unique($locs)), 'Sitemap must not contain duplicates');
        $this->assertContains('https://example.test/', $locs);
        $this->assertContains('https://example.test/blog', $locs);
        $this->assertContains('https://example.test/courses/' . $activeCourse->slug, $locs);
        $this->assertContains('https://example.test/blog/' . $published->slug, $locs);
        $this->assertNotContains('https://example.test/courses/' . $inactiveCourse->slug, $locs);
        $this->assertNotContains('https://example.test/blog/' . $draft->slug, $locs);
        $this->assertNotContains('https://example.test/blog/' . $archived->slug, $locs);
        $this->assertNotContains('https://example.test/blog/' . $future->slug, $locs);
        $xmlString = $response->getContent();
        $this->assertStringNotContainsString('/admin', $xmlString);
        $this->assertStringNotContainsString('/student', $xmlString);
        $this->assertStringNotContainsString('/search', $xmlString);

        $newPublished = $this->makeBlog('sitemap-newly-published', null, [
            'title' => 'Newly Published After Cache',
            'status' => Blog::STATUS_PUBLISHED,
            'is_published' => true,
            'published_at' => now(),
        ]);
        $newDraft = $this->makeBlog('sitemap-new-draft', null, [
            'title' => 'New Draft Must Stay Hidden',
            'status' => Blog::STATUS_DRAFT,
            'is_published' => false,
        ]);

        $fresh = $this->get(route('sitemap'));
        $fresh->assertOk();
        $freshXml = simplexml_load_string($fresh->getContent());
        $freshXml->registerXPathNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $freshLocs = array_map('strval', $freshXml->xpath('//sm:url/sm:loc'));
        $this->assertContains('https://example.test/blog/' . $newPublished->slug, $freshLocs);
        $this->assertNotContains('https://example.test/blog/' . $newDraft->slug, $freshLocs);
    }

    public function test_robots_txt_and_private_routes_are_noindex(): void
    {
        $this->assertFileDoesNotExist(public_path('robots.txt'));

        $robots = $this->get(route('robots'));
        $robots->assertOk();
        $this->assertStringContainsString('text/plain', (string) $robots->headers->get('content-type'));
        $body = $robots->getContent();
        $this->assertStringContainsString('User-agent: *', $body);
        $this->assertStringContainsString('Allow: /', $body);
        foreach (['/admin', '/student', '/agent', '/settings', '/profile', '/checkout', '/cart', '/my-courses', '/search', '/login', '/register', '/logout', '/test', '/orders'] as $path) {
            $this->assertStringContainsString('Disallow: ' . $path . "\n", $body . "\n", 'Missing robots disallow ' . $path);
        }
        $this->assertStringContainsString('Sitemap: https://example.test/sitemap.xml', $body);

        $login = $this->get(route('login'));
        $login->assertOk();
        $this->assertSame('noindex, nofollow', $this->metaContent($login->getContent(), 'name', 'robots'));
        $this->assertStringContainsString('noindex', (string) $login->headers->get('X-Robots-Tag'));
        $this->assertStringNotContainsString('rel="canonical"', $login->getContent());

        $search = $this->get(route('search', ['q' => 'mdcat']));
        $search->assertOk();
        $this->assertSame('noindex, follow', $this->metaContent($search->getContent(), 'name', 'robots'));
        $this->assertStringContainsString('noindex', (string) $search->headers->get('X-Robots-Tag'));

        $admin = $this->makeSuperAdmin(['email' => 'seo-admin@example.com']);
        $adminResponse = $this->adminSession($admin)->get(route('admin.blogs'));
        $adminResponse->assertOk();
        $this->assertStringContainsString('noindex', (string) $adminResponse->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $adminResponse->getContent());

        $student = $this->makeStaff('student', ['email' => 'seo-student@example.com', 'role' => 'student']);
        $studentResponse = $this->actingAs($student)->get(route('student.settings'));
        $studentResponse->assertOk();
        $this->assertStringContainsString('noindex', (string) $studentResponse->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $studentResponse->getContent());
    }

    public function test_published_blog_listing_paginates_and_category_filter_works(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->makeBlog('listing-blog-' . $i, null, [
                'title' => sprintf('Listing Blog %02d', $i),
                'category' => $i <= 6 ? 'MDCAT Preparation' : 'NUMS Preparation',
                'status' => Blog::STATUS_PUBLISHED,
                'is_published' => true,
                'published_at' => now()->subMinutes($i),
                'sort_order' => $i,
            ]);
        }

        $pageOne = $this->get(route('blog'));
        $pageOne->assertOk()
            ->assertSee('Listing Blog 01')
            ->assertSee('page=2', false);

        $pageTwo = $this->get(route('blog', ['page' => 2]));
        $pageTwo->assertOk()->assertSee('Listing Blog');

        $category = $this->get(route('blog', ['category' => 'NUMS Preparation']));
        $category->assertOk()
            ->assertSee('Listing Blog 07')
            ->assertDontSee('Listing Blog 01');
        $this->assertSame('https://example.test/blog?category=NUMS%20Preparation', $this->canonicalHref($category->getContent()));
        $this->assertStringContainsString('Category: NUMS Preparation | Blog | DoctorsInnElite', $category->getContent());
    }
}
