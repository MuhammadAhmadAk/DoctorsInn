<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Faq;
use App\Models\Instructor;
use App\Models\SiteContent;
use App\Models\Testimonial;
use App\Services\AuditLogger;
use App\Services\SiteContentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CmsController extends Controller
{
    public function __construct(protected AuditLogger $audit)
    {
    }

    /**
     * Website Content & Images Manager (Sections, Texts, Branding, Media)
     */
    public function index(Request $request)
    {
        SiteContent::firstOrCreate(
            ['key' => 'hero_image'],
            [
                'section' => 'hero',
                'label' => 'Hero Banner Image',
                'value' => 'frontend/img/bg/hero-bg1.webp',
                'type' => 'image',
                'sort_order' => 7,
            ]
        );

        $activeTab = $request->query('tab', 'hero');
        $items = SiteContent::query()
            ->orderBy('section')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('section');

        $sectionsMeta = [
            'hero' => ['label' => 'Hero Banner', 'icon' => 'fa-solid fa-wand-magic-sparkles'],
            'about' => ['label' => 'About & Mission', 'icon' => 'fa-solid fa-circle-info'],
            'features' => ['label' => 'Feature Strip', 'icon' => 'fa-solid fa-bolt'],
            'process' => ['label' => 'How It Works', 'icon' => 'fa-solid fa-diagram-project'],
            'promo' => ['label' => 'Promo CTA Cards', 'icon' => 'fa-solid fa-bullhorn'],
            'sections' => ['label' => 'FAQ & Team Media', 'icon' => 'fa-solid fa-images'],
            'general' => ['label' => 'Logos & Branding', 'icon' => 'fa-solid fa-palette'],
            'contact' => ['label' => 'Contact & Social', 'icon' => 'fa-solid fa-address-book'],
            'footer' => ['label' => 'Footer & Copyright', 'icon' => 'fa-solid fa-shoe-prints'],
        ];

        $instructors = Instructor::orderBy('sort_order')->get();
        $testimonials = Testimonial::orderBy('sort_order')->get();
        $faqs = Faq::orderBy('sort_order')->get();

        return view('backend.cms.index', compact(
            'activeTab',
            'items',
            'sectionsMeta',
            'instructors',
            'testimonials',
            'faqs'
        ));
    }

    /**
     * Bulk save texts and image uploads for a CMS section
     */
    public function updateSection(Request $request)
    {
        $section = $request->input('section', 'hero');
        $values = $request->input('values', []);
        $files = $request->file('images', []);

        if (! is_array($values)) {
            $values = [];
        }
        if (! is_array($files)) {
            $files = [];
        }

        $validatedFiles = [];
        foreach ($files as $key => $file) {
            if (! $file) {
                continue;
            }
            if (! $file->isValid()) {
                throw ValidationException::withMessages([
                    "images.{$key}" => $file->getErrorMessage() ?: 'Image upload failed before reaching the server. Please try a smaller file.',
                ]);
            }
            $request->validate([
                "images.{$key}" => 'image|mimes:jpeg,png,jpg,webp,avif,gif|max:8192',
            ]);
            $validatedFiles[$key] = $file;
        }

        $changedKeys = array_values(array_unique(array_merge(
            array_keys($values),
            array_keys($validatedFiles)
        )));

        $uploadedPaths = [];

        try {
            DB::transaction(function () use ($values, $validatedFiles, $section, $changedKeys, &$uploadedPaths) {
                if ($section === 'hero' && in_array('hero_image', $changedKeys, true)) {
                    SiteContent::firstOrCreate(
                        ['key' => 'hero_image'],
                        [
                            'section' => 'hero',
                            'label' => 'Hero Banner Image',
                            'value' => 'frontend/img/bg/hero-bg1.webp',
                            'type' => 'image',
                            'sort_order' => 7,
                        ]
                    );
                }

                $existing = SiteContent::query()->whereIn('key', $changedKeys)->get()->keyBy('key');
                $before = [];
                $after = [];

                foreach ($values as $key => $val) {
                    $record = $existing->get($key);
                    if (! $record) {
                        continue;
                    }
                    $before[$key] = $record->value;
                    $clean = is_string($val) ? trim($val) : $val;
                    $record->update(['value' => $clean]);
                    $after[$key] = $clean;
                }

                foreach ($validatedFiles as $key => $file) {
                    $record = $existing->get($key);
                    if (! $record) {
                        continue;
                    }
                    $uploadedPath = SiteContentService::uploadImage($file, 'cms');
                    if (! $uploadedPath) {
                        throw ValidationException::withMessages([
                            "images.{$key}" => 'Unable to process the uploaded image. Please upload a valid JPG, PNG, or WebP image.',
                        ]);
                    }
                    $uploadedPaths[] = $uploadedPath;
                    $before[$key] = $before[$key] ?? $record->value;
                    $record->update(['value' => $uploadedPath]);
                    $after[$key] = $uploadedPath;
                }

                if ($before !== [] || $after !== []) {
                    $this->audit->record('cms.section_updated', 'CmsSection', $before, $after, [
                        'section' => (string) $section,
                        'keys' => array_keys($after),
                    ]);
                }
            });
        } catch (\Throwable $e) {
            foreach ($uploadedPaths as $path) {
                SiteContentService::deleteImage($path);
            }
            throw $e;
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.cms', ['tab' => $section])
            ->with('success', 'Website section updated and published live instantaneously!');
    }

    /**
     * Save or update a Faculty / Instructor card
     */
    public function saveInstructor(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer',
            'name' => 'required|string|max:120',
            'designation' => 'required|string|max:120',
            'rating' => 'nullable|string|max:12',
            'facebook_url' => 'nullable|string|max:255',
            'twitter_url' => 'nullable|string|max:255',
            'linkedin_url' => 'nullable|string|max:255',
            'instagram_url' => 'nullable|string|max:255',
            'image_file' => 'nullable|image|mimes:jpeg,png,jpg,webp,avif,gif|max:8192',
            'image' => 'nullable|string|max:255',
        ]);

        $uploadedPath = null;
        if ($request->hasFile('image_file')) {
            $data['image'] = $uploadedPath = SiteContentService::uploadImage($request->file('image_file'), 'instructors');
        }

        $payload = [
            'name' => $data['name'],
            'designation' => $data['designation'],
            'rating' => ($data['rating'] ?? null) ?: '4.9',
            'facebook_url' => $data['facebook_url'] ?? 'https://facebook.com/',
            'twitter_url' => $data['twitter_url'] ?? 'https://twitter.com/',
            'linkedin_url' => $data['linkedin_url'] ?? 'https://linkedin.com/',
            'instagram_url' => $data['instagram_url'] ?? 'https://instagram.com/',
            'is_active' => true,
        ];
        if (! empty($data['image'])) {
            $payload['image'] = $data['image'];
        }

        try {
            if (! empty($data['id'])) {
                $instructor = Instructor::findOrFail($data['id']);
                $before = $this->instructorSnapshot($instructor);
                DB::transaction(function () use ($instructor, $payload, $before) {
                    $instructor->update($payload);
                    $this->audit->record('instructor.updated', $instructor, $before, $this->instructorSnapshot($instructor));
                });
                SiteContentService::flushCache();
                return back()->with('success', 'Instructor updated successfully!');
            }

            $payload['image'] = $payload['image'] ?? 'frontend/img/team/team_2_1.jpg';
            $payload['sort_order'] = (Instructor::max('sort_order') ?? 0) + 1;
            DB::transaction(function () use ($payload) {
                $instructor = Instructor::create($payload);
                $this->audit->record('instructor.created', $instructor, [], $this->instructorSnapshot($instructor));
            });
        } catch (\Throwable $e) {
            if ($uploadedPath) {
                SiteContentService::deleteImage($uploadedPath);
            }
            throw $e;
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.cms', ['tab' => 'instructors'])
            ->with('success', 'New instructor added to Faculty section!');
    }

    public function deleteInstructor($id)
    {
        $instructor = Instructor::find($id);
        if ($instructor) {
            $before = $this->instructorSnapshot($instructor);
            $target = ['type' => 'Instructor', 'id' => (int) $instructor->id];
            DB::transaction(function () use ($instructor, $before, $target) {
                $instructor->delete();
                $this->audit->record('instructor.deleted', $target, $before, []);
            });
            SiteContentService::flushCache();
        }

        return redirect()->route('admin.cms', ['tab' => 'instructors'])
            ->with('success', 'Instructor removed.');
    }

    /**
     * Save or update a Student Testimonial
     */
    public function saveTestimonial(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer',
            'headline' => 'required|string|max:255',
            'quote' => 'required|string',
            'student_name' => 'required|string|max:120',
            'student_batch' => 'nullable|string|max:150',
            'rating' => 'nullable|string|max:10',
            'avatar_file' => 'nullable|image|mimes:jpeg,png,jpg,webp,avif,gif|max:8192',
            'avatar' => 'nullable|string|max:255',
        ]);

        $uploadedPath = null;
        if ($request->hasFile('avatar_file')) {
            $data['avatar'] = $uploadedPath = SiteContentService::uploadImage($request->file('avatar_file'), 'testimonials');
        }

        $payload = [
            'headline' => $data['headline'],
            'quote' => $data['quote'],
            'student_name' => $data['student_name'],
            'student_batch' => $data['student_batch'] ?? 'MDCAT Student',
            'rating' => ($data['rating'] ?? null) ?: '5.0',
            'is_active' => true,
        ];
        if (! empty($data['avatar'])) {
            $payload['avatar'] = $data['avatar'];
        }

        try {
            if (! empty($data['id'])) {
                $testimonial = Testimonial::findOrFail($data['id']);
                $before = $this->testimonialSnapshot($testimonial);
                DB::transaction(function () use ($testimonial, $payload, $before) {
                    $testimonial->update($payload);
                    $this->audit->record('testimonial.updated', $testimonial, $before, $this->testimonialSnapshot($testimonial));
                });
                SiteContentService::flushCache();
                return redirect()->route('admin.cms', ['tab' => 'testimonials'])
                    ->with('success', 'Testimonial updated!');
            }

            $payload['avatar'] = $payload['avatar'] ?? 'frontend/img/testimonial/testi_2_1.png';
            $payload['sort_order'] = (Testimonial::max('sort_order') ?? 0) + 1;
            DB::transaction(function () use ($payload) {
                $testimonial = Testimonial::create($payload);
                $this->audit->record('testimonial.created', $testimonial, [], $this->testimonialSnapshot($testimonial));
            });
        } catch (\Throwable $e) {
            if ($uploadedPath) {
                SiteContentService::deleteImage($uploadedPath);
            }
            throw $e;
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.cms', ['tab' => 'testimonials'])
            ->with('success', 'New student testimonial published!');
    }

    public function deleteTestimonial($id)
    {
        $testimonial = Testimonial::find($id);
        if ($testimonial) {
            $before = $this->testimonialSnapshot($testimonial);
            $target = ['type' => 'Testimonial', 'id' => (int) $testimonial->id];
            DB::transaction(function () use ($testimonial, $before, $target) {
                $testimonial->delete();
                $this->audit->record('testimonial.deleted', $target, $before, []);
            });
            SiteContentService::flushCache();
        }

        return redirect()->route('admin.cms', ['tab' => 'testimonials'])
            ->with('success', 'Testimonial removed.');
    }

    /**
     * Save or update FAQ
     */
    public function saveFaq(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer',
            'question' => 'required|string|max:255',
            'answer' => 'required|string',
            'category' => 'nullable|string|max:60',
            'show_on_home' => 'nullable|boolean',
        ]);

        $payload = [
            'question' => $data['question'],
            'answer' => $data['answer'],
            'category' => $data['category'] ?? 'general',
            'show_on_home' => $request->boolean('show_on_home', true),
            'is_active' => true,
        ];

        if (! empty($data['id'])) {
            $faq = Faq::findOrFail($data['id']);
            $before = $this->faqSnapshot($faq);
            DB::transaction(function () use ($faq, $payload, $before) {
                $faq->update($payload);
                $this->audit->record('faq.updated', $faq, $before, $this->faqSnapshot($faq));
            });
            SiteContentService::flushCache();
            return redirect()->route('admin.cms', ['tab' => 'faqs'])
                ->with('success', 'FAQ updated!');
        }

        $payload['sort_order'] = (Faq::max('sort_order') ?? 0) + 1;
        DB::transaction(function () use ($payload) {
            $faq = Faq::create($payload);
            $this->audit->record('faq.created', $faq, [], $this->faqSnapshot($faq));
        });
        SiteContentService::flushCache();

        return redirect()->route('admin.cms', ['tab' => 'faqs'])
            ->with('success', 'New FAQ published!');
    }

    public function deleteFaq($id)
    {
        $faq = Faq::find($id);
        if ($faq) {
            $before = $this->faqSnapshot($faq);
            $target = ['type' => 'Faq', 'id' => (int) $faq->id];
            DB::transaction(function () use ($faq, $before, $target) {
                $faq->delete();
                $this->audit->record('faq.deleted', $target, $before, []);
            });
            SiteContentService::flushCache();
        }

        return redirect()->route('admin.cms', ['tab' => 'faqs'])
            ->with('success', 'FAQ deleted.');
    }

    protected function instructorSnapshot(Instructor $instructor): array
    {
        return [
            'name' => $instructor->name,
            'designation' => $instructor->designation,
            'rating' => $instructor->rating,
            'image' => $instructor->image,
            'is_active' => (bool) $instructor->is_active,
        ];
    }

    protected function testimonialSnapshot(Testimonial $testimonial): array
    {
        return [
            'headline' => $testimonial->headline,
            'student_name' => $testimonial->student_name,
            'student_batch' => $testimonial->student_batch,
            'rating' => $testimonial->rating,
            'avatar' => $testimonial->avatar,
            'is_active' => (bool) $testimonial->is_active,
        ];
    }

    protected function faqSnapshot(Faq $faq): array
    {
        return [
            'question' => $faq->question,
            'category' => $faq->category,
            'show_on_home' => (bool) $faq->show_on_home,
            'is_active' => (bool) $faq->is_active,
        ];
    }
}
