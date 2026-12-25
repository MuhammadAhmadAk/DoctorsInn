<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\Course;
use App\Models\Faq;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $q = trim((string) ($validated['q'] ?? ''));
        $q = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $q) ?? $q;
        $q = trim(preg_replace('/\s+/u', ' ', $q) ?? $q);
        if (mb_strlen($q) > 100) {
            $q = mb_substr($q, 0, 100);
        }

        $results = [];
        if ($q !== '') {
            $results = $this->searchContent($q);
        }

        $perPage = 10;
        $page = max(1, (int) ($validated['page'] ?? $request->query('page', 1)));
        $total = count($results);
        $items = array_slice($results, ($page - 1) * $perPage, $perPage);

        $paginator = new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => route('search'),
            'query' => $request->only('q'),
        ]);

        return view('frontend.pages.search', [
            'q' => $q,
            'results' => $items,
            'paginator' => $paginator->withQueryString(),
            'total' => $total,
        ]);
    }

    protected function searchContent(string $term): array
    {
        $results = [];
        $lowerTerm = $this->lower($term);

        foreach ($this->searchBlogs($lowerTerm) as $blog) {
            $results[] = $blog;
        }

        foreach ($this->searchCourses($lowerTerm) as $course) {
            $results[] = $course;
        }

        foreach ($this->searchFaqs($lowerTerm) as $faq) {
            $results[] = $faq;
        }

        foreach ($this->searchPages($lowerTerm) as $page) {
            $results[] = $page;
        }

        usort($results, function (array $a, array $b) {
            return [$a['_score'], $a['_order'], $a['title']]
                <=> [$b['_score'], $b['_order'], $b['title']];
        });

        return array_map(function (array $item) {
            unset($item['_score'], $item['_order']);
            return $item;
        }, $results);
    }

    protected function searchBlogs(string $lowerTerm): array
    {
        $like = $this->likePattern($lowerTerm);

        $blogs = Blog::query()
            ->publiclyVisible()
            ->where(function ($query) use ($like) {
                foreach (['title', 'short_description', 'content', 'category', 'tags'] as $column) {
                    $query->orWhereRaw("LOWER(COALESCE({$column}, '')) LIKE ? ESCAPE '!'", [$like]);
                }
            })
            ->orderBy('sort_order')
            ->orderByDesc('published_at')
            ->limit(100)
            ->get();

        $items = [];
        foreach ($blogs as $blog) {
            $data = $blog->toFrontendArray();
            $rawContent = implode(' ', array_map('strval', $data['content'] ?? []));
            $excerptSource = $data['short_description'] ?: $rawContent;
            $title = (string) $data['title'];

            $items[] = [
                'type' => 'Article',
                'type_key' => 'blog',
                'title' => $title,
                'excerpt' => $this->excerpt($excerptSource, 170),
                'url' => route('blog-details', $data['slug']),
                'meta' => trim(implode(' · ', array_filter([
                    $data['category'] ?? null,
                    $data['published_at'] ? date('M d, Y', strtotime((string) $data['published_at'])) : null,
                ]))),
                'image' => $data['image'] ? url($data['image']) : null,
                '_score' => $this->score($title, $lowerTerm, 0),
                '_order' => 1,
            ];
        }

        return $items;
    }

    protected function searchCourses(string $lowerTerm): array
    {
        $like = $this->likePattern($lowerTerm);

        $courses = Course::query()
            ->where('is_active', true)
            ->where(function ($query) use ($like) {
                foreach (['title', 'overview', 'category', 'category_name', 'instructor'] as $column) {
                    $query->orWhereRaw("LOWER(COALESCE({$column}, '')) LIKE ? ESCAPE '!'", [$like]);
                }
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'slug', 'title', 'overview', 'category', 'category_name', 'image', 'instructor']);

        $items = [];
        foreach ($courses as $course) {
            $title = (string) $course->title;
            $meta = trim(implode(' · ', array_filter([
                $course->category_name ?: $course->category,
                $course->instructor,
            ])));

            $items[] = [
                'type' => 'Course',
                'type_key' => 'course',
                'title' => $title,
                'excerpt' => $this->excerpt((string) ($course->overview ?: 'Online preparation course with expert-led lectures and practice tests.'), 170),
                'url' => route('course-details', $course->slug),
                'meta' => $meta,
                'image' => $course->image ? url($course->image) : null,
                '_score' => $this->score($title, $lowerTerm, 1),
                '_order' => 2,
            ];
        }

        return $items;
    }

    protected function searchFaqs(string $lowerTerm): array
    {
        $like = $this->likePattern($lowerTerm);

        $faqs = Faq::query()
            ->where('is_active', true)
            ->where(function ($query) use ($like) {
                foreach (['question', 'answer', 'category'] as $column) {
                    $query->orWhereRaw("LOWER(COALESCE({$column}, '')) LIKE ? ESCAPE '!'", [$like]);
                }
            })
            ->orderBy('sort_order')
            ->limit(100)
            ->get(['id', 'question', 'answer', 'category']);

        $items = [];
        foreach ($faqs as $faq) {
            $title = (string) $faq->question;
            $items[] = [
                'type' => 'FAQ',
                'type_key' => 'faq',
                'title' => $title,
                'excerpt' => $this->excerpt((string) $faq->answer, 170),
                'url' => route('faq'),
                'meta' => $faq->category ?: 'Frequently Asked Questions',
                'image' => null,
                '_score' => $this->score($title, $lowerTerm, 2),
                '_order' => 3,
            ];
        }

        return $items;
    }

    protected function searchPages(string $lowerTerm): array
    {
        $pages = [
            ['title' => 'Home', 'description' => 'DoctorsInnElite online MDCAT, NUMS, AMC and AFNS preparation platform.', 'keywords' => 'home doctorsinnelite mdcat preparation', 'route' => 'home'],
            ['title' => 'About Us', 'description' => 'Learn about DoctorsInnElite, our mission, vision and expert medical mentors.', 'keywords' => 'about us doctorsinnelite mission vision', 'route' => 'about'],
            ['title' => 'FAQs', 'description' => 'Frequently asked questions about courses, mock tests, accounts and support.', 'keywords' => 'faqs questions help support', 'route' => 'faq'],
            ['title' => 'Contact Us', 'description' => 'Contact the DoctorsInnElite support team for admissions and course help.', 'keywords' => 'contact support email phone help', 'route' => 'contact'],
            ['title' => 'Privacy Policy', 'description' => 'How DoctorsInnElite collects, uses and protects your personal information.', 'keywords' => 'privacy policy data protection', 'route' => 'privacy-policy'],
            ['title' => 'Terms & Conditions', 'description' => 'Terms and conditions for using DoctorsInnElite courses and student services.', 'keywords' => 'terms conditions website rules', 'route' => 'terms-conditions'],
            ['title' => 'Free E-Library', 'description' => 'Free MDCAT, NUMS and AMC study resources, notes and practice materials.', 'keywords' => 'e-library free notes resources study material', 'route' => 'e-library'],
            ['title' => 'Practice Tests', 'description' => 'Online MDCAT, NUMS and AMC style practice tests and MCQs with instant results.', 'keywords' => 'practice tests mock tests mcqs online test', 'route' => 'tests'],
            ['title' => 'Courses', 'description' => 'Browse DoctorsInnElite online preparation courses for MDCAT, NUMS, AMC and AFNS.', 'keywords' => 'courses online courses mdcat nums amc afns', 'route' => 'course'],
            ['title' => 'Blog & Study Guides', 'description' => 'Exam preparation guides, study tips, entry test updates and medical career advice.', 'keywords' => 'blog articles study guides tips news', 'route' => 'blog'],
        ];

        $items = [];
        foreach ($pages as $page) {
            $haystack = $this->lower($page['title'] . ' ' . $page['description'] . ' ' . $page['keywords']);
            if (strpos($haystack, $lowerTerm) === false) {
                continue;
            }

            $items[] = [
                'type' => 'Page',
                'type_key' => 'page',
                'title' => $page['title'],
                'excerpt' => $page['description'],
                'url' => route($page['route']),
                'meta' => 'Public page',
                'image' => null,
                '_score' => $this->score($page['title'], $lowerTerm, 3),
                '_order' => 4,
            ];
        }

        return $items;
    }

    protected function likePattern(string $lowerTerm): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $lowerTerm);
        return '%' . $escaped . '%';
    }

    protected function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    protected function score(string $title, string $lowerTerm, int $typeOrder): int
    {
        $lowerTitle = $this->lower($title);
        if ($lowerTitle === $lowerTerm) {
            return 0;
        }
        if (strpos($lowerTitle, $lowerTerm) === 0) {
            return 1;
        }
        if (strpos($lowerTitle, $lowerTerm) !== false) {
            return 2;
        }
        return 3;
    }

    protected function excerpt(string $value, int $limit): string
    {
        $value = strip_tags($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return Str::limit(trim($value), $limit);
    }
}
