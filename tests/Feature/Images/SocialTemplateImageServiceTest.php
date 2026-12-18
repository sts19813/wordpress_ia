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

    public function test_each_brand_has_its_own_asset_and_custom_uploads_take_priority(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        foreach ([
            'pulsorsur' => 'pulso-sur.png',
            'Noticias puerto morelos' => 'puerto-morelos.png',
            'web tulum noticias' => 'web-tulum.png',
            'cancun news' => 'cancunews.png',
            '5avnews' => '5avnews.png',
            'Yucatán Noticias' => 'yucatan-noticias.jpg',
            'Noticias Campeche' => 'noticias-campeche.jpg',
            'Tramafax Político' => 'tramafax-politico.jpg',
        ] as $name => $file) {
            $company = $user->companies()->create(['name' => $name]);
            $this->assertStringEndsWith('/'.$file, $company->socialLogoUrl());
            $this->assertNotFalse(getimagesize($company->socialLogoAbsolutePath()));
        }
        $company->name = 'Otra marca pulsosur';
        $this->assertNull($company->socialLogoUrl());
        $company->name = 'Pulso Sur';
        Storage::disk('public')->put('company-logos/custom.png', file_get_contents($company->socialLogoAbsolutePath()));
        $company->social_logo_path = 'company-logos/custom.png';
        $this->assertStringEndsWith('/company-logos/custom.png', $company->socialLogoAbsolutePath());
    }

    public function test_preview_always_uses_pulso_sur_even_without_destinations(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('admin.manual-posts.create'))
            ->assertOk()->assertSee('Vista previa · Pulso Sur')->assertDontSee('social-template-company');
        $payload = ['headline' => 'Quintana Roo aprueba presupuesto de 54 mil 803 millones de pesos para 2027, sin nuevos impuestos ni aumentos en las tasas vigentes; el Visitax permanecerá sin cambios.'];
        $route = route('admin.manual-posts.template');
        $response = $this->actingAs($user)->postJson($route, $payload);
        $response->assertOk()->assertHeader('Content-Type', 'image/png');
        $overlay = imagecreatefromstring($response->getContent());
        $this->assertSame(0x132C61, imagecolorat($overlay, 1079, 80));
        $this->assertSame(127, imagecolorat($overlay, 500, 753) >> 24);
        $this->assertSame(72, imagecolorat($overlay, 500, 754) >> 24);
        foreach ([800, 861, 922, 983] as $i => $y) {
            $white = array_filter(range(0, 1079), fn ($x) => imagecolorat($overlay, $x, $y) === 0xFFFFFF);
            $this->assertEqualsWithDelta([188, 331, 197, 454][$i], min($white), 22);
            $this->assertEqualsWithDelta(1052, max($white), 24);
        }
        $other = $user->companies()->create(['name' => 'cancun news', 'active' => true]);
        $this->postJson($route, $payload + ['company_id' => $other->id])
            ->assertOk()->assertContent($response->getContent());
    }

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
