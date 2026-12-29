<?php

namespace App\Services;

use App\Models\Blog;
use Illuminate\Support\Str;

class SeoService
{
    public static function baseUrl(): string
    {
        $configured = (string) config('seo.canonical_base_url', '');
        if ($configured === '') {
            $configured = (string) config('app.url', 'http://localhost');
        }

        return rtrim($configured, '/');
    }

    public static function absoluteUrl(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        $path = trim($path);
        if ($path === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        return self::baseUrl() . '/' . ltrim($path, '/');
    }

    public static function canonicalFromRoute(string $name, array $params = []): string
    {
        $url = route($name, $params);
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        $query = parse_url($url, PHP_URL_QUERY);
        $base = self::baseUrl();

        $canonical = $path === '/'
            ? $base . '/'
            : $base . '/' . ltrim($path, '/');

        if (is_string($query) && $query !== '') {
            $canonical .= '?' . $query;
        }

        return $canonical;
    }

    public static function encodeJsonLd(array $schema): string
    {
        return (string) json_encode(
            $schema,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }

    public static function forCurrentRequest(array $data = []): array
    {
        $routeName = request()->route()?->getName();
        $settings = SiteContentService::getSettings();
        $siteName = $settings['site_name'] ?? 'DoctorsInnElite';
        $homeUrl = self::canonicalFromRoute('home');
        $logoUrl = self::absoluteUrl($settings['site_logo'] ?? null);
        $defaultImage = self::absoluteUrl($settings['site_logo'] ?? 'frontend/img/logo/logo.svg');

        $isPrivate = self::isPrivateRoute($routeName, request()->path());

        $seo = [
            'title' => $siteName,
            'description' => 'DoctorsInnElite - Online course & Education Platform',
            'keywords' => 'DoctorsInnElite, MDCAT, online courses',
            'robots' => $isPrivate ? 'noindex, nofollow' : 'index, follow',
            'canonical' => $isPrivate ? null : $homeUrl,
            'og_type' => 'website',
            'og_title' => '',
            'og_description' => '',
            'og_image' => $defaultImage,
            'og_url' => null,
            'twitter_card' => 'summary_large_image',
            'json_ld' => [],
        ];

        $staticPages = self::staticPageContent($siteName);

        if ($isPrivate) {
            $privateTitles = [
                'login' => 'Student Login | ' . $siteName,
                'register' => 'Student Registration | ' . $siteName,
                'forgot-password' => 'Forgot Password | ' . $siteName,
                'verify-code' => 'Verify Your Account | ' . $siteName,
                'reset-password' => 'Reset Password | ' . $siteName,
                'profile' => 'My Profile | ' . $siteName,
                'notifications' => 'Notifications | ' . $siteName,
                'error' => '404 Page Not Found | ' . $siteName,
            ];
            $seo['title'] = $privateTitles[$routeName] ?? $siteName;
            $seo['description'] = 'Private account area of ' . $siteName . '.';
            $seo['canonical'] = null;
            $seo['og_url'] = null;
            return self::finalize($seo, $siteName);
        }

        switch ($routeName) {
            case 'home':
                $seo['title'] = $siteName . ' | Pakistan #1 MDCAT Preparation Platform';
                $seo['description'] = 'DoctorsInnElite provides structured MDCAT, NUMS, AMC and AFNS preparation with expert-led online courses, full-length mock tests and personalized mentorship across Pakistan.';
                $seo['keywords'] = 'DoctorsInnElite, MDCAT preparation, NUMS, AMC, AFNS, online courses Pakistan, mock tests';
                $seo['canonical'] = $homeUrl;
                $seo['og_url'] = $homeUrl;
                $seo['json_ld'] = [
                    [
                        '@context' => 'https://schema.org',
                        '@type' => 'Organization',
                        'name' => $siteName,
                        'url' => $homeUrl,
                    ] + ($logoUrl ? ['logo' => ['@type' => 'ImageObject', 'url' => $logoUrl]] : []),
                    [
                        '@context' => 'https://schema.org',
                        '@type' => 'WebSite',
                        'name' => $siteName,
                        'url' => $homeUrl,
                        'potentialAction' => [
                            '@type' => 'SearchAction',
                            'target' => self::canonicalFromRoute('search') . '?q={search_term_string}',
                            'query-input' => 'required name=search_term_string',
                        ],
                    ],
                ];
                break;

            case 'search':
                $query = trim((string) ($data['q'] ?? request()->query('q', '')));
                $seo['title'] = $query !== ''
                    ? 'Search results for "' . Str::limit($query, 60, '') . '" | ' . $siteName
                    : 'Search | ' . $siteName;
                $seo['description'] = 'Search published articles, courses, public pages and FAQs on ' . $siteName . '.';
                $seo['keywords'] = 'search, ' . $siteName . ', MDCAT, articles, courses';
                $seo['robots'] = 'noindex, follow';
                $seo['canonical'] = self::canonicalFromRoute('search');
                $seo['og_url'] = $seo['canonical'];
                break;

            case 'blog':
                $selectedCategory = $data['selectedCategory'] ?? request()->query('category');
                $selectedTag = $data['selectedTag'] ?? request()->query('tag');
                if ($selectedCategory) {
                    $seo['title'] = 'Category: ' . $selectedCategory . ' | Blog | ' . $siteName;
                    $seo['canonical'] = self::canonicalFromRoute('blog', ['category' => $selectedCategory]);
                } elseif ($selectedTag) {
                    $seo['title'] = 'Tag: ' . $selectedTag . ' | Blog | ' . $siteName;
                    $seo['canonical'] = self::canonicalFromRoute('blog', ['tag' => $selectedTag]);
                } else {
                    $seo['title'] = 'Blog & Study Guides | ' . $siteName;
                    $seo['canonical'] = self::canonicalFromRoute('blog');
                }
                $seo['description'] = 'Read exam preparation guides, study tips, entry test updates and medical career advice from ' . $siteName . '.';
                $seo['keywords'] = 'MDCAT blog, study guides, entry test tips, ' . $siteName;
                $seo['og_url'] = $seo['canonical'];
                $seo['json_ld'][] = self::breadcrumbSchema([
                    ['name' => 'Home', 'url' => $homeUrl],
                    ['name' => 'Blog', 'url' => self::canonicalFromRoute('blog')],
                ]);
                break;

            case 'blog-details':
                $blog = $data['blog'] ?? null;
                if (! is_array($blog) || empty($blog['title'])) {
                    return self::notFoundSeo($siteName);
                }
                $customSeoTitle = trim((string) ($blog['seo_title'] ?? ''));
                $title = $customSeoTitle ?: (string) $blog['title'];
                $pageTitle = $customSeoTitle !== ''
                    ? $customSeoTitle
                    : ($title === $siteName || str_ends_with($title, '| ' . $siteName) ? $title : $title . ' | ' . $siteName);
                $description = trim((string) ($blog['meta_description'] ?? ''));
                if ($description === '') {
                    $description = trim((string) ($blog['short_description'] ?? ''));
                }
                if ($description === '') {
                    $content = is_array($blog['content'] ?? null) ? implode(' ', $blog['content']) : (string) ($blog['content'] ?? '');
                    $description = $content;
                }
                $description = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($description))), 160);
                $fallbackCanonical = self::canonicalFromRoute('blog-details', ['slug' => $blog['slug']]);
                $canonical = self::normalizeCanonical($blog['canonical_url'] ?? null, $fallbackCanonical);
                $image = self::absoluteUrl($blog['detail_image'] ?? $blog['image'] ?? null) ?: $defaultImage;
                $authorName = trim((string) ($blog['author']['name'] ?? '')) ?: $siteName . ' Academic Team';

                $seo['title'] = $pageTitle;
                $seo['description'] = $description;
                $seo['keywords'] = implode(', ', array_filter(is_array($blog['tags'] ?? null) ? $blog['tags'] : [])) ?: $blog['category'] ?? 'MDCAT';
                $seo['canonical'] = $canonical;
                $seo['og_type'] = 'article';
                $seo['og_url'] = $canonical;
                $seo['og_image'] = $image;
                $seo['blog_published_at'] = $blog['published_at'] ?? null;
                $seo['blog_modified_at'] = $blog['updated_at'] ?? null;

                $article = [
                    '@context' => 'https://schema.org',
                    '@type' => 'BlogPosting',
                    'headline' => (string) $blog['title'],
                    'description' => $description,
                    'image' => [$image],
                    'mainEntityOfPage' => $canonical,
                    'author' => ['@type' => 'Person', 'name' => $authorName],
                    'publisher' => [
                        '@type' => 'Organization',
                        'name' => $siteName,
                    ] + ($logoUrl ? ['logo' => ['@type' => 'ImageObject', 'url' => $logoUrl]] : []),
                ];
                if (! empty($blog['published_at'])) {
                    $article['datePublished'] = $blog['published_at'];
                }
                if (! empty($blog['updated_at'])) {
                    $article['dateModified'] = $blog['updated_at'];
                }
                $seo['json_ld'][] = array_filter($article, fn ($v) => $v !== null);
                $seo['json_ld'][] = self::breadcrumbSchema([
                    ['name' => 'Home', 'url' => $homeUrl],
                    ['name' => 'Blog', 'url' => self::canonicalFromRoute('blog')],
                    ['name' => (string) $blog['title'], 'url' => $canonical],
                ]);
                break;

            case 'course-details':
                $course = $data['course'] ?? null;
                if (! is_array($course) || empty($course['title'])) {
                    return self::notFoundSeo($siteName);
                }
                $title = (string) $course['title'];
                $description = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($course['overview'] ?? ''))));
                if (mb_strlen($description) < 40) {
                    $facts = array_filter([
                        ! empty($course['lessons']) ? (string) $course['lessons'] : null,
                        ! empty($course['level']) ? $course['level'].' level' : null,
                        ! empty($course['instructor']) ? 'taught by '.$course['instructor'] : null,
                    ]);
                    $description = 'Explore '.$title.' at '.$siteName
                        .($facts ? ': '.implode(', ', $facts) : '')
                        .'. View curriculum, student reviews and fees, and enroll online today.';
                }
                $description = Str::limit($description, 160);
                $canonical = self::canonicalFromRoute('course-details', ['slug' => $course['slug'] ?? '']);
                $image = self::absoluteUrl($course['detail_image'] ?? $course['image'] ?? null) ?: $defaultImage;

                $seo['title'] = $title . ' | ' . $siteName;
                $seo['description'] = $description;
                $seo['keywords'] = implode(', ', array_filter([$course['category'] ?? null, $course['category_name'] ?? null, $title, $siteName]));
                $seo['canonical'] = $canonical;
                $seo['og_url'] = $canonical;
                $seo['og_image'] = $image;

                $courseSchema = [
                    '@context' => 'https://schema.org',
                    '@type' => 'Course',
                    'name' => $title,
                    'description' => $description,
                    'url' => $canonical,
                    'image' => $image,
                    'provider' => [
                        '@type' => 'Organization',
                        'name' => $siteName,
                        'url' => $homeUrl,
                    ],
                ];
                if (! empty($course['category_name'])) {
                    $courseSchema['educationalSubject'] = $course['category_name'];
                }
                $seo['json_ld'][] = array_filter($courseSchema, fn ($v) => $v !== null && $v !== '');
                $seo['json_ld'][] = self::breadcrumbSchema([
                    ['name' => 'Home', 'url' => $homeUrl],
                    ['name' => 'Courses', 'url' => self::canonicalFromRoute('course')],
                    ['name' => $title, 'url' => $canonical],
                ]);
                break;

            default:
                if (isset($staticPages[$routeName])) {
                    $page = $staticPages[$routeName];
                    $seo['title'] = $page['title'];
                    $seo['description'] = $page['description'];
                    $seo['keywords'] = $page['keywords'] ?? ('DoctorsInnElite, MDCAT, ' . strtolower($page['title']));
                    $canonical = self::canonicalFromRoute($routeName);
                    $seo['canonical'] = $canonical;
                    $seo['og_url'] = $canonical;
                    $seo['json_ld'][] = self::breadcrumbSchema([
                        ['name' => 'Home', 'url' => $homeUrl],
                        ['name' => $page['name'], 'url' => $canonical],
                    ]);
                    break;
                }

                if ($routeName === 'error' || $routeName === null) {
                    return self::notFoundSeo($siteName);
                }

                $seo['robots'] = 'noindex, nofollow';
                $seo['canonical'] = null;
                $seo['og_url'] = null;
                break;
        }

        return self::finalize($seo, $siteName);
    }

    public static function notFoundSeo(?string $siteName = null): array
    {
        $siteName = $siteName ?: (SiteContentService::getSettings()['site_name'] ?? 'DoctorsInnElite');
        $seo = [
            'title' => '404 Page Not Found | ' . $siteName,
            'description' => 'The page you requested could not be found on ' . $siteName . '.',
            'keywords' => $siteName,
            'robots' => 'noindex, nofollow',
            'canonical' => null,
            'og_type' => 'website',
            'og_title' => '404 Page Not Found | ' . $siteName,
            'og_description' => 'The page you requested could not be found.',
            'og_image' => self::absoluteUrl(SiteContentService::getSettings()['site_logo'] ?? 'frontend/img/logo/logo.svg'),
            'og_url' => null,
            'twitter_card' => 'summary',
            'json_ld' => [],
        ];

        return self::finalize($seo, $siteName);
    }

    protected static function finalize(array $seo, string $siteName): array
    {
        $seo['og_title'] = $seo['og_title'] ?: $seo['title'];
        $seo['og_description'] = $seo['og_description'] ?: $seo['description'];
        $seo['og_url'] = $seo['og_url'] ?? $seo['canonical'];
        $seo['og_image'] = $seo['og_image'] ?: self::absoluteUrl(SiteContentService::getSettings()['site_logo'] ?? 'frontend/img/logo/logo.svg');
        $seo['twitter_card'] = $seo['twitter_card'] ?: 'summary_large_image';
        $seo['twitter_title'] = $seo['og_title'];
        $seo['twitter_description'] = $seo['og_description'];
        $seo['twitter_image'] = $seo['og_image'];
        $seo['site_name'] = $siteName;

        return $seo;
    }

    protected static function isPrivateRoute(?string $routeName, string $path): bool
    {
        $privateRoutes = [
            'login', 'login.submit', 'register', 'register.submit', 'logout', 'logout.post',
            'forgot-password', 'forgot-password.submit', 'verify-code', 'verify-code.submit',
            'reset-password', 'reset-password.submit', 'profile', 'profile.update',
            'notifications', 'notifications.read', 'notifications.read-all',
            'error', 'checkout', 'cart', 'my-courses', 'student.settings', 'student.settings.update',
            'certificates.verify',
        ];

        if ($routeName !== null && (in_array($routeName, $privateRoutes, true) || str_starts_with($routeName, 'admin.') || str_starts_with($routeName, 'student.') || str_starts_with($routeName, 'agent.') || str_starts_with($routeName, 'test.'))) {
            return true;
        }

        $path = trim($path, '/');
        foreach (['admin', 'student', 'agent', 'settings', 'profile', 'notifications', 'checkout', 'cart', 'my-courses', 'test', 'login', 'register', 'logout', 'forgot-password', 'verify-code', 'reset-password', 'dashboard', 'error', 'verify-certificate', 'certificates'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    protected static function normalizeCanonical(?string $value, string $fallback): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return $fallback;
        }

        if (preg_match('#^https?://#i', $value)) {
            return $value;
        }

        if (str_starts_with($value, '/') && ! str_starts_with($value, '//')) {
            return self::baseUrl() . $value;
        }

        return $fallback;
    }

    protected static function breadcrumbSchema(array $items): array
    {
        $list = [];
        foreach (array_values($items) as $index => $item) {
            $list[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'item' => $item['url'],
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $list,
        ];
    }

    protected static function staticPageContent(string $siteName): array
    {
        return [
            'about' => [
                'name' => 'About Us',
                'title' => 'About Us | ' . $siteName,
                'description' => 'Learn about ' . $siteName . ', a trusted online platform for MDCAT, NUMS, AMC and AFNS entry test preparation in Pakistan.',
                'keywords' => $siteName . ', about, MDCAT preparation, medical entry test',
            ],
            'faq' => [
                'name' => 'FAQs',
                'title' => 'FAQs | ' . $siteName,
                'description' => 'Find answers to common questions about ' . $siteName . ' courses, mock tests, accounts, payments and online learning.',
                'keywords' => $siteName . ', FAQs, MDCAT questions, help',
            ],
            'contact' => [
                'name' => 'Contact Us',
                'title' => 'Contact Us | ' . $siteName,
                'description' => 'Contact the ' . $siteName . ' support team for course, account, mock test and enrollment help.',
                'keywords' => $siteName . ', contact, support, MDCAT help',
            ],
            'privacy-policy' => [
                'name' => 'Privacy Policy',
                'title' => 'Privacy Policy | ' . $siteName,
                'description' => 'Read how ' . $siteName . ' collects, uses and protects personal information for student accounts and online services.',
                'keywords' => $siteName . ', privacy policy, data protection',
            ],
            'terms-conditions' => [
                'name' => 'Terms & Conditions',
                'title' => 'Terms & Conditions | ' . $siteName,
                'description' => 'Review the terms and conditions for using ' . $siteName . ' courses, mock tests, e-library resources and student services.',
                'keywords' => $siteName . ', terms and conditions, website terms',
            ],
            'e-library' => [
                'name' => 'Free E-Library',
                'title' => 'Free E-Library — MDCAT, NUMS & AMC Study Resources | ' . $siteName,
                'description' => 'Browse free MDCAT, NUMS and AMC study resources, notes and practice materials from ' . $siteName . '.',
                'keywords' => $siteName . ', e-library, MDCAT notes, NUMS resources, AMC study material',
            ],
            'tests' => [
                'name' => 'Practice Tests',
                'title' => 'Online Practice Tests & MCQs | ' . $siteName,
                'description' => 'Practice MDCAT, NUMS and AMC style MCQs with online mock tests and instant performance feedback from ' . $siteName . '.',
                'keywords' => $siteName . ', MDCAT mock tests, online practice tests, MCQs',
            ],
            'course' => [
                'name' => 'Courses',
                'title' => 'Our Courses | ' . $siteName,
                'description' => 'Browse MDCAT, NUMS, AMC and AFNS online preparation courses from ' . $siteName . ' with expert instructors, lectures and mock tests.',
                'keywords' => $siteName . ', courses, MDCAT course, NUMS course, AMC course, AFNS course',
            ],
        ];
    }
}
