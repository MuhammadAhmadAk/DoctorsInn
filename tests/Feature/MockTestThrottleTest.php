<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\TestAttempt;
use App\Models\User;
use App\Services\SiteContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class MockTestThrottleTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_mock_test_submission_is_rate_limited_without_blocking_unrelated_routes(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'throttle-admin@example.com']);
        $course = $this->makeCourse('throttle-course', $admin->id);
        $test = $this->makeMockTest('throttle-test', $admin->id, ['title' => 'Throttle Test']);

        $questions = collect(['A', 'B', 'C', 'D'])->map(function ($correct, $index) use ($test) {
            return $test->questionBank()->create([
                'subject' => 'Biology',
                'question' => "Throttle Question {$index}?",
                'options' => ['A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd'],
                'correct_option' => $correct,
                'sort_order' => $index,
                'is_active' => true,
            ]);
        });

        $test->update(['total_questions' => $questions->count()]);
        SiteContentService::flushCache();

        $student = User::factory()->create([
            'role' => 'student',
            'is_active' => true,
        ]);

        $expiredStudent = User::factory()->create([
            'role' => 'student',
            'is_active' => true,
        ]);
        Enrollment::create([
            'user_id' => $expiredStudent->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_REVOKED,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        $this->actingAs($expiredStudent)
            ->post(route('test.submit', $test->slug), ['answers' => []])
            ->assertForbidden();
        $this->assertSame(0, TestAttempt::where('user_id', $expiredStudent->id)->count());

        $answers = $questions->mapWithKeys(fn ($question) => [$question->id => 'A'])->all();

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $response = $this->actingAs($student)->post(route('test.submit', $test->slug), [
                'answers' => $answers,
                'time_spent_seconds' => 60,
            ]);

            $response->assertStatus(302);
        }

        $this->assertSame(10, TestAttempt::where('user_id', $student->id)->count());

        $this->actingAs($student)
            ->post(route('test.submit', $test->slug), [
                'answers' => $answers,
                'time_spent_seconds' => 60,
            ])
            ->assertStatus(429);

        $this->assertSame(10, TestAttempt::where('user_id', $student->id)->count());
        $this->actingAs($student)->get(route('tests'))->assertOk();
        $this->actingAs($student)->get(route('course'))->assertOk();
    }
}
