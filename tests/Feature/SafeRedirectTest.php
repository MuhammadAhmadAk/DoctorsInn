<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SafeRedirect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class SafeRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function request(): Request
    {
        return Request::create('http://localhost/login', 'GET');
    }

    public function test_safe_redirect_only_allows_local_and_same_origin_targets(): void
    {
        $request = $this->request();

        foreach ([
            '/courses',
            '/courses?tab=live#top',
            'http://localhost/courses',
            'http://localhost:80/courses',
        ] as $allowed) {
            $this->assertSame($allowed, SafeRedirect::resolve($allowed, $request, '/home'), $allowed);
        }

        foreach ([
            'https://evil.example/courses',
            '//evil.example/courses',
            '/\\evil.example',
            '\\\\evil.example',
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'ftp://localhost/courses',
            'http://user:pass@localhost/courses',
            'http://localhost:8080/courses',
            'http://localhost//evil.example',
            "%2f%2fevil.example",
            "%252f%252fevil.example",
            "/cou\rses",
            'courses',
            '',
        ] as $rejected) {
            $this->assertSame('/home', SafeRedirect::resolve($rejected, $request, '/home'), $rejected);
        }

        $this->assertSame('/home', SafeRedirect::resolve(null, $request, '/home'));

        $secureRequest = Request::create('https://localhost/login', 'GET');
        $this->assertSame('https://localhost/courses?x=1', SafeRedirect::resolve('https://localhost/courses?x=1', $secureRequest, '/home'));
        $this->assertSame('/home', SafeRedirect::resolve('http://localhost/courses', $secureRequest, '/home'));
    }

    public function test_login_and_register_ignore_external_redirect_targets(): void
    {
        $student = User::factory()->create([
            'role' => 'student',
            'is_active' => true,
            'password' => Hash::make('secret123'),
        ]);

        $this->post(route('login.submit'), [
            'email' => $student->email,
            'password' => 'secret123',
            'redirect' => 'https://evil.example/phish',
        ])->assertRedirect(route('home'));

        $this->post(route('login.submit'), [
            'email' => $student->email,
            'password' => 'secret123',
            'redirect' => '/student/classroom/demo',
        ])->assertRedirect('/student/classroom/demo');

        $this->post(route('register.submit'), [
            'name' => 'New Student',
            'email' => 'new.student@example.com',
            'phone' => '03001234567',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'redirect' => '//evil.example/steal',
        ])->assertRedirect(route('home'));

        $this->post(route('register.submit'), [
            'name' => 'Second Student',
            'email' => 'second.student@example.com',
            'phone' => '03007654321',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'redirect' => '/courses',
        ])->assertRedirect('/courses');
    }

    public function test_authenticated_login_page_uses_safe_redirect(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true]);

        $this->actingAs($student)
            ->get(route('login', ['redirect' => 'https://evil.example']))
            ->assertRedirect(route('home'));

        $this->actingAs($student)
            ->get(route('login', ['redirect' => '/courses']))
            ->assertRedirect('/courses');
    }

    public function test_google_oauth_redirect_flow_rejects_unsafe_targets(): void
    {
        config(['services.google.client_id' => null, 'services.google.client_secret' => null]);

        $this->get(route('auth.google', ['redirect' => 'https://evil.example']))
            ->assertRedirect(route('login'));
        $this->assertNull(session('auth_redirect'));

        $this->get(route('auth.google', ['redirect' => '/courses']))
            ->assertRedirect(route('login'));
        $this->assertSame('/courses', session('auth_redirect'));
    }

    public function test_google_oauth_callback_falls_back_for_unsafe_session_target(): void
    {
        $student = User::factory()->create([
            'role' => 'student',
            'is_active' => true,
            'email' => 'oauth.student@example.com',
        ]);

        $googleUser = new class {
            public function getId() { return 'google-123'; }
            public function getEmail() { return 'oauth.student@example.com'; }
            public function getName() { return 'OAuth Student'; }
            public function getAvatar() { return null; }
        };

        $driver = Mockery::mock();
        $driver->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $this->withSession(['auth_redirect' => 'https://evil.example'])
            ->get(route('auth.google.callback'))
            ->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($student->fresh());

        auth()->logout();

        $this->withSession(['auth_redirect' => '/courses'])
            ->get(route('auth.google.callback'))
            ->assertRedirect('/courses');
    }
}
