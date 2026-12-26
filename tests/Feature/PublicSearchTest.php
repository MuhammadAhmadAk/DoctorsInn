<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\Course;
use App\Models\Faq;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class PublicSearchTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_home_and_search_page_render_public_search_ui(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('header-search-form', false)
            ->assertDontSee('mobile-site-search', false);

        $this->get(route('search'))
            ->assertOk()
            ->assertSee('action="' . route('search') . '"', false)
            ->assertSee('name="q"', false)
            ->assertSee('What are you looking for?')
            ->assertSee('Private student and admin areas are not searchable.');
    }

    public function test_search_matches_published_content_case_insensitively_and_links_to_public_urls(): void
    {
        $blog = $this->makeBlog('cardiology-high-yield-guide', null, [
            'title' => 'Cardiology High Yield Guide',
            'short_description' => 'Master ECG patterns for MDCAT.',
            'content' => ['Coronary circulation and arrhythmia revision notes.'],
            'status' => Blog::STATUS_PUBLISHED,
            'published_at' => now()->subDay(),
        ]);
        $course = $this->makeCourse('cardiology-foundations', null, [
            'title' => 'Cardiology Foundations Course',
            'overview' => 'Complete cardiology revision for medical entry tests.',
        ]);
        $faq = Faq::create([
            'question' => 'How many cardiology MCQs are in the mock?',
            'answer' => 'The cardiology section includes 30 high-yield MCQs.',
            'category' => 'Mock Tests',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $response = $this->get(route('search', ['q' => 'CARDIOLOGY']));

        $response->assertOk()
            ->assertSee('Cardiology High Yield Guide')
            ->assertSee(route('blog-details', $blog->slug), false)
            ->assertSee('Cardiology Foundations Course')
            ->assertSee(route('course-details', $course->slug), false)
            ->assertSee($faq->question)
            ->assertSee(route('faq'), false)
            ->assertSee('value="CARDIOLOGY"', false)
            ->assertSee('Search results for', false);

        $this->get(route('search', ['q' => 'coronary circulation']))
            ->assertOk()
            ->assertSee('Cardiology High Yield Guide');
    }

    public function test_search_excludes_drafts_archived_future_scheduled_inactive_and_private_records(): void
    {
        $term = 'zebrafishmiracle';
        $published = $this->makeBlog('published-' . $term, null, [
            'title' => 'Published ' . $term,
            'status' => Blog::STATUS_PUBLISHED,
            'is_published' => true,
            'published_at' => now()->subHour(),
        ]);
        $draft = $this->makeBlog('draft-' . $term, null, [
            'title' => 'Draft ' . $term,
            'status' => Blog::STATUS_DRAFT,
            'is_published' => false,
            'published_at' => null,
        ]);
        $archived = $this->makeBlog('archived-' . $term, null, [
            'title' => 'Archived ' . $term,
            'status' => Blog::STATUS_ARCHIVED,
            'is_published' => false,
            'archived_at' => now(),
        ]);
        $future = $this->makeBlog('future-' . $term, null, [
            'title' => 'Future ' . $term,
            'status' => Blog::STATUS_SCHEDULED,
            'is_published' => true,
            'published_at' => now()->addDay(),
        ]);
        $inactiveCourse = $this->makeCourse('inactive-' . $term, null, [
            'title' => 'Inactive ' . $term,
            'overview' => $term,
            'is_active' => false,
        ]);
        $activeCourse = $this->makeCourse('active-' . $term, null, [
            'title' => 'Active ' . $term,
            'overview' => $term,
            'is_active' => true,
        ]);
        $inactiveFaq = Faq::create([
            'question' => 'Hidden ' . $term,
            'answer' => $term,
            'is_active' => false,
        ]);
        $activeFaq = Faq::create([
            'question' => 'Visible ' . $term,
            'answer' => $term,
            'is_active' => true,
        ]);

        $response = $this->get(route('search', ['q' => $term]));

        $response->assertOk()
            ->assertSee($published->title)
            ->assertSee($activeCourse->title)
            ->assertSee($activeFaq->question)
            ->assertDontSee($draft->title)
            ->assertDontSee($archived->title)
            ->assertDontSee($future->title)
            ->assertDontSee($inactiveCourse->title)
            ->assertDontSee($inactiveFaq->question);

        $this->get(route('search', ['q' => 'secret@student.example']))
            ->assertOk()
            ->assertSee('No results found');
    }

    public function test_search_paginates_and_preserves_query(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->makeBlog('paginationterm-' . $i, null, [
                'title' => sprintf('Paginationterm Article %02d', $i),
                'status' => Blog::STATUS_PUBLISHED,
                'is_published' => true,
                'published_at' => now()->subMinutes($i),
                'sort_order' => $i,
            ]);
        }

        $pageOne = $this->get(route('search', ['q' => 'paginationterm', 'page' => 1]));
        $pageOne->assertOk()->assertSee('results for')
            ->assertViewHas('results', fn ($results) => count($results) === 10)
            ->assertViewHas('paginator', fn ($paginator) => $paginator->total() === 12 && $paginator->hasPages())
            ->assertSee('page=2', false);

        $pageTwo = $this->get(route('search', ['q' => 'paginationterm', 'page' => 2]));
        $pageTwo->assertOk()
            ->assertViewHas('results', fn ($results) => count($results) === 2)
            ->assertViewHas('paginator', fn ($paginator) => $paginator->currentPage() === 2)
            ->assertSee('Paginationterm Article', false);
    }

    public function test_search_validates_query_and_handles_wildcards_and_xss_safely(): void
    {
        $blog = $this->makeBlog('wildcard-safe-post', null, [
            'title' => 'Normal Published Post',
            'status' => Blog::STATUS_PUBLISHED,
            'is_published' => true,
            'published_at' => now()->subHour(),
        ]);

        $this->get(route('search', ['q' => '%']))
            ->assertOk()
            ->assertViewHas('results', fn ($results) => count($results) === 0)
            ->assertDontSee($blog->title);

        $this->get(route('search', ['q' => '_']))
            ->assertOk()
            ->assertViewHas('results', fn ($results) => count($results) === 0);

        $xss = '<script>alert(1)</script>';
        $this->get(route('search', ['q' => $xss]))
            ->assertOk()
            ->assertDontSee($xss, false)
            ->assertSee('No results found');

        $this->get(route('search', ['q' => "' OR 1=1 --"]))
            ->assertOk()
            ->assertDontSee($blog->title);

        $this->get(route('search', ['q' => str_repeat('a', 101)]))
            ->assertSessionHasErrors('q');

        $this->get(route('search', ['q' => 'valid', 'page' => 0]))
            ->assertSessionHasErrors('page');
    }
}
