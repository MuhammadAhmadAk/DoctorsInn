<?php

namespace Tests\Feature;

use App\Models\SiteContent;
use App\Services\SiteContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class CmsHeroImageTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_admin_can_view_and_update_hero_image_from_website_cms_and_home_renders_it(): void
    {
        SiteContentService::flushCache();
        $admin = $this->makeSuperAdmin(['email' => 'cms.hero@example.com']);

        $this->adminSession($admin)
            ->get(route('admin.cms', ['tab' => 'hero']))
            ->assertOk()
            ->assertSee('Hero Banner Image')
            ->assertSee('name="images[hero_image]"', false);

        $image = UploadedFile::fake()->createWithContent(
            'hero-banner.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=')
        );

        $this->adminSession($admin)
            ->post(route('admin.cms.section.update'), [
                'section' => 'hero',
                'values' => [
                    'hero_image' => 'frontend/img/bg/hero-bg1.webp',
                ],
                'images' => [
                    'hero_image' => $image,
                ],
            ])
            ->assertRedirect();

        $savedPath = SiteContent::where('key', 'hero_image')->value('value');
        $this->assertNotNull($savedPath);
        $this->assertStringStartsWith('uploads/cms/', $savedPath);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('hero-clean', false)
            ->assertSee('hero-btn-primary', false)
            ->assertSee($savedPath, false);

        $uploadedFile = public_path($savedPath);
        if (is_file($uploadedFile)) {
            @unlink($uploadedFile);
        }
    }
}
