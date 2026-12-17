<?php

namespace Tests\Feature\Images;

use App\Models\AiImage;
use App\Models\User;
use App\Services\Images\SocialTemplateImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocialTemplateImageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_a_square_branded_image_from_the_article_image(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Pulsosur', 'active' => true]);
        $article = $user->aiArticles()->create([
            'title' => 'Titular de prueba',
            'content' => '<p>Contenido.</p>',
            'status' => 'draft',
        ]);
        $source = $article->images()->create([
            'type' => AiImage::TYPE_MAIN,
            'title' => 'Imagen original',
            'prompt' => 'Imagen original para plantilla.',
            'model' => 'original',
            'status' => AiImage::STATUS_GENERATED,
            'file_path' => 'ai-images/base.png',
            'mime_type' => 'image/png',
        ]);
        Storage::disk('local')->put(
            $source->file_path,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='),
        );

        $template = app(SocialTemplateImageService::class)->createForCompany(
            $article->fresh('images'),
            $company,
            'El Congreso aprobó medidas importantes para Quintana Roo',
        );

        $this->assertNotNull($template);
        $this->assertSame('social-template', $template->model);
        $this->assertSame($company->id, data_get($template->source_context, 'template.company_id'));
        Storage::disk('local')->assertExists($template->file_path);
        $binary = Storage::disk('local')->get($template->file_path);
        $this->assertStringStartsWith("\xFF\xD8", $binary);
        $size = getimagesizefromstring($binary);
        $this->assertSame(1080, $size[0]);
        $this->assertSame(1080, $size[1]);
    }
}
