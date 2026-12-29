<?php

namespace Tests\Feature;

use App\Models\Testimonial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class CmsTestimonialTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_admin_can_create_and_update_testimonial_without_rating_field(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'cms.testimonial@example.com']);

        $this->adminSession($admin)
            ->post(route('admin.cms.testimonials.save'), [
                'headline' => 'Best MDCAT Platform',
                'quote' => 'Great experience with the mock tests.',
                'student_name' => 'Sara Khan',
                'student_batch' => 'MDCAT 2026',
            ])
            ->assertRedirect(route('admin.cms', ['tab' => 'testimonials']))
            ->assertSessionHas('success');

        $testimonial = Testimonial::where('headline', 'Best MDCAT Platform')->first();
        $this->assertNotNull($testimonial);
        $this->assertSame('5.0', $testimonial->rating);
        $this->assertSame('Sara Khan', $testimonial->student_name);
        $this->assertSame('MDCAT 2026', $testimonial->student_batch);

        $this->adminSession($admin)
            ->post(route('admin.cms.testimonials.save'), [
                'id' => $testimonial->id,
                'headline' => 'Updated Headline',
                'quote' => 'Updated quote text.',
                'student_name' => 'Sara Khan',
                'student_batch' => 'MDCAT 2025',
            ])
            ->assertRedirect(route('admin.cms', ['tab' => 'testimonials']))
            ->assertSessionHas('success');

        $testimonial->refresh();
        $this->assertSame('Updated Headline', $testimonial->headline);
        $this->assertSame('Updated quote text.', $testimonial->quote);
        $this->assertSame('MDCAT 2025', $testimonial->student_batch);
        $this->assertSame('5.0', $testimonial->rating);
    }

    public function test_admin_can_keep_custom_rating_on_testimonial(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'cms.testimonial.rating@example.com']);

        $this->adminSession($admin)
            ->post(route('admin.cms.testimonials.save'), [
                'headline' => 'Rated Testimonial',
                'quote' => 'Very helpful.',
                'student_name' => 'Ali Raza',
                'student_batch' => 'NUMS',
                'rating' => '4.5',
            ])
            ->assertRedirect(route('admin.cms', ['tab' => 'testimonials']));

        $this->assertSame('4.5', Testimonial::where('headline', 'Rated Testimonial')->value('rating'));
    }
}
