<?php

namespace Tests\Feature;

use App\Services\ImageOptimizerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class UploadSvgSecurityTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_svg_uploads_and_svg_content_disguised_as_raster_are_rejected_without_writing_files(): void
    {
        $dir = public_path('uploads/cms');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $before = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));

        $payloads = [
            'vector.svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script></svg>',
            'disguised-png.png' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(3)</script></svg>',
            'disguised-jpg.jpg' => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(4)</script></svg>',
        ];

        foreach ($payloads as $name => $content) {
            $file = UploadedFile::fake()->createWithContent($name, $content)->mimeType('image/png');
            $this->assertNull(
                ImageOptimizerService::storeOptimized($file, 'cms'),
                'Active SVG content must be rejected for ' . $name
            );
        }

        $after = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        $this->assertSame($before, $after, 'Rejected SVG uploads must not leave files in public uploads');
    }

    public function test_cms_image_upload_rejects_svg_uploads(): void
    {
        $admin = $this->makeSuperAdmin();

        $response = $this->adminSession($admin)
            ->from(route('admin.cms'))
            ->post(route('admin.cms.section.update'), [
                'section' => 'hero',
                'images' => [
                    'hero_image' => UploadedFile::fake()->createWithContent(
                        'banner.svg',
                        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
                    )->mimeType('image/svg+xml'),
                ],
            ]);

        $response->assertSessionHasErrors('images.hero_image');
    }

    public function test_raster_png_with_xmp_xml_metadata_is_accepted(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=')
            . '<?xml version="1.0"?><x:xmpmeta>svg-safe-metadata</x:xmpmeta>';

        $file = UploadedFile::fake()->createWithContent('photo-with-xmp.png', $png)->mimeType('image/png');
        $stored = ImageOptimizerService::storeOptimized($file, 'cms');

        $this->assertNotNull($stored);
        $this->assertStringStartsWith('uploads/cms/', $stored);

        $abs = public_path($stored);
        if (is_file($abs)) {
            @unlink($abs);
        }
    }

    public function test_jpeg_png_and_webp_uploads_still_store_as_optimized_images(): void
    {
        $created = [];
        $raster = [
            'photo.jpg' => '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=',
            'photo.png' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            'photo.webp' => 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA=',
        ];

        try {
            foreach ($raster as $name => $bytes) {
                $file = UploadedFile::fake()->createWithContent($name, base64_decode($bytes));
                $path = ImageOptimizerService::storeOptimized($file, 'cms');

                $this->assertNotNull($path, 'Expected raster upload to succeed for ' . $name);
                $this->assertStringStartsWith('uploads/cms/', $path);
                $this->assertFileExists(public_path($path));
                $created[] = $path;
            }
        } finally {
            foreach ($created as $path) {
                $absolute = public_path($path);
                if (is_file($absolute)) {
                    @unlink($absolute);
                }
            }
        }
    }
}
