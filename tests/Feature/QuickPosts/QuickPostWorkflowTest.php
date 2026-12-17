<?php

namespace Tests\Feature\QuickPosts;

use App\Jobs\CaptureQuickPost;
use App\Jobs\GenerateAiArticle;
use App\Jobs\GenerateAiImage;
use App\Jobs\PublishQuickPost;
use App\Models\AiArticle;
use App\Models\AiImage;
use App\Models\AiPromptProfile;
use App\Models\Publication;
use App\Models\Scheduler;
use App\Models\SourcePost;
use App\Models\SourcePostMedia;
use App\Models\User;
use App\Models\WordPressSite;
use App\Services\AiArticleService;
use App\Services\AiPromptProfileService;
use App\Services\PublicationService;
use App\Services\QuickPosts\OriginalPostImageService;
use App\Services\QuickPosts\SocialPostCaptureService;
use App\Services\SchedulerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class QuickPostWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_social_url_returns_immediately_and_starts_the_capture_queue(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $url = 'https://www.facebook.com/share/p/1Zvt11XRZJ/';
        app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $selectedProfile = $user->aiPromptProfiles()->create([
            'name' => 'Social muy breve',
            'system_prompt' => AiPromptProfile::DEFAULT_SYSTEM_PROMPT,
            'content_length' => 'very_short',
        ]);
        $publicationProfile = $this->publicationProfile($user);

        $response = $this->actingAs($user)->post(route('admin.manual-posts.store-url'), [
            'url' => $url,
            'ai_prompt_profile_id' => $selectedProfile->id,
            'image_mode' => 'original',
            'publication_profile_ids' => [$publicationProfile->id],
        ]);

        $task = Scheduler::query()->sole();
        $response->assertRedirect(route('admin.quick-posts.index'));
        $this->assertSame($url, $task->payload['url']);
        $this->assertSame([], $task->payload['source_post_ids']);
        $this->assertSame('original', $task->payload['image_mode']);
        $this->assertSame($selectedProfile->id, $task->payload['profile_id']);
        $this->assertFalse($task->payload['generate_image']);
        $this->assertSame([$publicationProfile->id], $task->payload['publication_profile_ids']);
        $this->assertTrue($task->payload['requires_review']);
        $this->assertFalse($task->payload['publication_ready']);
        Queue::assertPushedOn('social-capture', CaptureQuickPost::class);
    }

    public function test_manual_post_creates_a_source_and_queues_ai_for_multiple_companies(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $firstCompany = $user->companies()->create(['name' => 'Empresa Uno', 'active' => true]);
        $secondCompany = $user->companies()->create(['name' => 'Empresa Dos', 'active' => true]);
        $firstDestination = $this->publicationProfile($user, [
            'company_id' => $firstCompany->id,
            'name' => 'WordPress Uno',
        ]);
        $secondDestination = $this->publicationProfile($user, [
            'company_id' => $secondCompany->id,
            'name' => 'WordPress Dos',
        ]);

        $content = 'Integran Comité de Contraloría Social del proyecto de mejoramiento del Barrio Mágico de Chetumal'
            ."\n\n".str_repeat('Contenido base para que la inteligencia artificial redacte una nota original con suficiente contexto. ', 4);

        $response = $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => $content,
                'ai_prompt_profile_id' => $profile->id,
                'company_ids' => [$firstCompany->id, $secondCompany->id],
                'publication_profile_ids' => [$firstDestination->id, $secondDestination->id],
            ]);

        $task = Scheduler::query()->sole();
        $sourcePost = SourcePost::query()->sole();
        $response->assertRedirect(route('admin.quick-posts.index'));
        $this->assertSame(SourcePost::ORIGIN_QUICK_POST, $sourcePost->origin_type);
        $this->assertSame('manual', $sourcePost->social_platform);
        $this->assertSame($sourcePost->id, $task->source_post_id);
        $this->assertSame('manual_post', $task->payload['origin']);
        $this->assertSame([$sourcePost->id], $task->payload['source_post_ids']);
        $this->assertSame([$firstCompany->id, $secondCompany->id], $task->payload['company_ids']);
        $this->assertNull($task->payload['company_id']);
        $this->assertSame([$firstDestination->id, $secondDestination->id], $task->payload['publication_profile_ids']);
        $this->assertSame('none', $task->payload['image_mode']);
        $this->assertFalse($task->payload['generate_image']);
        $this->assertTrue($task->payload['requires_review']);
        Queue::assertPushedOn('ai-text', GenerateAiArticle::class);
    }

    public function test_manual_template_uses_the_destination_brand_and_keeps_wordpress_original(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $first = $user->companies()->create(['name' => 'pulsorsur', 'active' => true]);
        $second = $user->companies()->create(['name' => 'cancun news', 'active' => true]);
        $sites = [
            $this->publicationProfile($user, ['company_id' => $first->id]),
            $this->publicationProfile($user, ['company_id' => $first->id, 'type' => WordPressSite::TYPE_FACEBOOK_PAGE]),
            $this->publicationProfile($user, ['company_id' => $second->id, 'type' => WordPressSite::TYPE_INSTAGRAM]),
        ];
        $this->actingAs($user)->post(route('admin.manual-posts.store'), [
            'content' => str_repeat('Contenido de prueba. ', 6),
            'publish_as_is' => true,
            'social_template' => true,
            'social_template_text' => 'Titular de la plantilla',
            'company_ids' => [$first->id, $second->id],
            'publication_profile_ids' => array_column($sites, 'id'),
            'images' => [UploadedFile::fake()->image('nota.jpg', 1200, 630)],
        ])->assertSessionHasNoErrors();
        $sent = [];
        $publisher = Mockery::mock(PublicationService::class);
        $publisher->shouldReceive('publishNow')->times(3)->andReturnUsing(
            function ($site, $article, $image) use (&$sent) {
                $sent[$site->id] = $image;

                return $article->publications()->create([
                    'wordpress_site_id' => $site->id,
                    'ai_image_id' => $image->id,
                    'status' => Publication::STATUS_PUBLISHED,
                ]);
            }
        );
        $task = Scheduler::query()->sole();
        (new PublishQuickPost($task->id))->handle($publisher, app(SchedulerService::class));
        $this->assertSame('original', $sent[$sites[0]->id]->model);
        foreach (array_slice($sites, 1) as $site) {
            $image = $sent[$site->id];
            $this->assertSame($site->company_id, $image->source_context['template']['company_id']);
        }
        $this->assertNotSame($sent[$sites[1]->id]->file_path, $sent[$sites[2]->id]->file_path);
    }

    public function test_manual_post_can_publish_supplied_content_and_images_without_ai_generation(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa directa', 'active' => true]);
        $destination = $this->publicationProfile($user, [
            'company_id' => $company->id,
            'name' => 'Sitio directo',
        ]);

        $content = "Título escrito por la persona\n\nEste texto debe conservarse tal cual y enviarse sin que la inteligencia artificial lo reescriba.";

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => $content,
                'publish_as_is' => true,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
                'images' => [UploadedFile::fake()->image('foto-directa.jpg', 1200, 630)],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.quick-posts.index'));

        $task = Scheduler::query()->sole();
        $article = AiArticle::query()->sole();

        $this->assertSame('Publicar contenido manual', $task->name);
        $this->assertTrue($task->payload['publish_as_is']);
        $this->assertFalse($task->payload['requires_review']);
        $this->assertTrue($task->payload['review_approved']);
        $this->assertSame([$destination->id], $task->payload['publication_profile_ids']);
        $this->assertSame(AiArticle::STATUS_DRAFT, $article->status);
        $this->assertSame('manual', $article->model);
        $this->assertStringContainsString('Este texto debe conservarse tal cual', $article->content);
        $this->assertNull($article->ai_prompt_profile_id);
        $this->assertSame(1, $article->images()->count());
        $this->assertSame('original', $article->images()->sole()->model);
        Queue::assertPushedOn('publication', PublishQuickPost::class);
        Queue::assertNotPushed(GenerateAiArticle::class);
    }

    public function test_manual_post_decodes_transport_encoded_content_before_direct_publication(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa directa', 'active' => true]);
        $destination = $this->publicationProfile($user, ['company_id' => $company->id]);
        $content = "LA DEMOCRACIA SÍ FUNCIONA\n\nTexto con acentos y caracteres editoriales.";

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'encoded_content' => base64_encode($content),
                'publish_as_is' => true,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
            ])
            ->assertRedirect(route('admin.quick-posts.index'));

        $this->assertSame($content, SourcePost::query()->sole()->content);
        $this->assertSame('manual_direct_publication', AiArticle::query()->sole()->full_response);
        Queue::assertPushedOn('publication', PublishQuickPost::class);
    }

    public function test_manual_post_can_be_scheduled_for_direct_publication_without_ai(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa programada', 'active' => true]);
        $destination = $this->publicationProfile($user, ['company_id' => $company->id]);
        $scheduledFor = now()->addHour()->startOfMinute();

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => 'Contenido escrito por la persona que se publicará en la fecha configurada.',
                'publish_as_is' => true,
                'scheduled_for' => $scheduledFor->format('Y-m-d\\TH:i'),
                'generate_image_if_missing' => true,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
                'images' => [UploadedFile::fake()->image('programada.jpg', 1200, 630)],
            ])
            ->assertRedirect(route('admin.quick-posts.index'));

        $task = Scheduler::query()->sole();
        $article = AiArticle::query()->sole();

        $this->assertSame('Publicación manual programada', $task->name);
        $this->assertTrue($task->payload['publish_as_is']);
        $this->assertFalse($task->payload['generate_image']);
        $this->assertFalse($task->payload['requires_review']);
        $this->assertTrue($task->scheduled_for->equalTo($scheduledFor));
        $this->assertNull($article->ai_prompt_profile_id);
        Queue::assertPushedOn('publication', PublishQuickPost::class);
        Queue::assertNotPushed(GenerateAiArticle::class);
        Queue::assertNotPushed(GenerateAiImage::class);
    }

    public function test_scheduled_manual_post_requires_a_future_date_and_time(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa programada', 'active' => true]);
        $destination = $this->publicationProfile($user, ['company_id' => $company->id]);

        $this->actingAs($user)
            ->postJson(route('admin.manual-posts.store'), [
                'content' => 'Contenido que no puede programarse en una fecha que ya pasó.',
                'publish_as_is' => true,
                'scheduled_for' => now()->subMinute()->format('Y-m-d\\TH:i'),
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scheduled_for');

        $this->assertDatabaseCount('schedulers', 0);
        Queue::assertNothingPushed();
    }

    public function test_direct_manual_post_with_an_uploaded_image_can_target_instagram(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa Instagram', 'active' => true]);
        $instagram = $this->publicationProfile($user, [
            'company_id' => $company->id,
            'type' => WordPressSite::TYPE_INSTAGRAM,
            'name' => 'Instagram de prueba',
        ]);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => 'Nota directa con una imagen cargada para Instagram.',
                'publish_as_is' => true,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$instagram->id],
                'images' => [UploadedFile::fake()->image('imagen.jpg', 1200, 630)],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.quick-posts.index'));

        Queue::assertPushedOn('publication', PublishQuickPost::class);
    }

    public function test_manual_post_returns_json_validation_errors_to_the_ajax_form(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('admin.manual-posts.store'), [
                'publish_as_is' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        Queue::assertNothingPushed();
    }

    public function test_manual_video_is_kept_original_and_is_only_accepted_for_direct_publication(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa de video', 'active' => true]);
        $destination = $this->publicationProfile($user, ['company_id' => $company->id]);
        $video = UploadedFile::fake()->create('video-original.mp4', 1024, 'video/mp4');

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => 'Video original para enviar directamente a las redes sociales.',
                'publish_as_is' => true,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
                'images' => [$video],
            ])
            ->assertSessionHasNoErrors();

        $article = AiArticle::query()->sole();
        $this->assertSame(AiImage::TYPE_VIDEO, $article->images()->sole()->type);
        $this->assertSame('video/mp4', $article->images()->sole()->mime_type);
        Queue::assertPushedOn('publication', PublishQuickPost::class);
        Queue::assertNotPushed(GenerateAiArticle::class);
    }

    public function test_manual_video_can_include_an_uploaded_image_for_the_wordpress_cover(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa de video', 'active' => true]);
        $destination = $this->publicationProfile($user, ['company_id' => $company->id]);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => 'Video original con una portada cargada para su publicación en WordPress.',
                'publish_as_is' => true,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
                'images' => [
                    UploadedFile::fake()->create('video-original.mp4', 1024, 'video/mp4'),
                    UploadedFile::fake()->image('portada.jpg', 1200, 630),
                ],
            ])
            ->assertSessionHasNoErrors();

        $article = AiArticle::query()->sole();
        $this->assertTrue($article->images()->where('type', AiImage::TYPE_VIDEO)->exists());
        $this->assertTrue($article->images()->where('type', AiImage::TYPE_MAIN)->exists());
        Queue::assertPushedOn('publication', PublishQuickPost::class);
    }

    public function test_manual_video_cannot_enter_the_ai_generation_flow(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $video = UploadedFile::fake()->create('video-original.mp4', 1024, 'video/mp4');

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => str_repeat('Texto suficiente para intentar una generación que debe rechazarse cuando contiene video. ', 2),
                'ai_prompt_profile_id' => $profile->id,
                'images' => [$video],
            ])
            ->assertSessionHasErrors('images');

        $this->assertDatabaseCount('schedulers', 0);
    }

    public function test_manual_content_published_directly_requires_an_image_for_instagram(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa Instagram', 'active' => true]);
        $instagram = $this->publicationProfile($user, [
            'company_id' => $company->id,
            'type' => WordPressSite::TYPE_INSTAGRAM,
            'rest_api_url' => '',
            'username' => '',
            'application_password' => '',
            'instagram_account_id' => '17841400000000000',
            'instagram_access_token' => 'instagram-token',
        ]);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => 'Texto breve para una publicación manual de Instagram.',
                'publish_as_is' => true,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$instagram->id],
            ])
            ->assertSessionHasErrors('images');

        $this->assertDatabaseCount('schedulers', 0);
    }

    public function test_manual_content_can_generate_an_image_without_rewriting_its_text(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $company = $user->companies()->create(['name' => 'Empresa con imagen IA', 'active' => true]);
        $destination = $this->publicationProfile($user, ['company_id' => $company->id]);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => 'Contenido exacto que debe publicarse sin que la IA modifique el texto original.',
                'publish_as_is' => true,
                'generate_image_if_missing' => true,
                'ai_prompt_profile_id' => $profile->id,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
            ])
            ->assertSessionHasNoErrors();

        $task = Scheduler::query()->sole();
        $article = AiArticle::query()->sole();

        $this->assertTrue($task->payload['publish_as_is']);
        $this->assertTrue($task->payload['generate_image']);
        $this->assertSame('generate', $task->payload['image_mode']);
        $this->assertSame($profile->id, $article->ai_prompt_profile_id);
        $this->assertStringContainsString('Contenido exacto que debe publicarse', $article->content);
        Queue::assertPushedOn('ai-image', GenerateAiImage::class);
        Queue::assertNotPushed(GenerateAiArticle::class);
        Queue::assertNotPushed(PublishQuickPost::class);
    }

    public function test_unified_form_lists_all_generation_modes(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $user->aiPromptProfiles()->create([
            'name' => 'Perfil para redes',
            'system_prompt' => AiPromptProfile::DEFAULT_SYSTEM_PROMPT,
            'content_length' => 'very_short',
        ]);
        $company = $user->companies()->create(['name' => 'Empresa editorial', 'active' => true]);
        $this->publicationProfile($user, ['name' => 'Mi sitio principal', 'company_id' => $company->id]);
        $this->publicationProfile($user, [
            'name' => 'Facebook Noticias',
            'company_id' => $company->id,
            'type' => WordPressSite::TYPE_FACEBOOK_PAGE,
            'rest_api_url' => '',
            'username' => '',
            'application_password' => '',
            'facebook_page_id' => '123456789',
            'facebook_access_token' => 'page-token',
        ]);
        $this->publicationProfile($user, ['name' => 'Perfil pausado', 'active' => false]);
        $this->publicationProfile($otherUser, ['name' => 'Perfil de otra cuenta']);

        $this->actingAs($user)
            ->get(route('admin.manual-posts.create', ['mode' => 'url']))
            ->assertOk()
            ->assertSee('Texto')
            ->assertSee('Desde URL')
            ->assertSee('Voz')
            ->assertSee('Grabar')
            ->assertSee('Cargar audio')
            ->assertSee('Generar con IA')
            ->assertSee('Conservar imágenes originales')
            ->assertSee('>Con IA<', false)
            ->assertSee('>Sin IA<', false)
            ->assertDontSee('>Programar<', false)
            ->assertSee('name="scheduled_for"', false)
            ->assertDontSee('Publicar contenido tal cual')
            ->assertSee('name="image_mode"', false)
            ->assertSee('name="ai_prompt_profile_id"', false)
            ->assertSee('Perfil para redes')
            ->assertSee('Muy corto (150–200 palabras)')
            ->assertDontSee('>Perfiles<', false)
            ->assertSee('name="publication_profile_ids[]"', false)
            ->assertSee('Mi sitio principal')
            ->assertSee('Facebook Noticias')
            ->assertDontSee('Perfil pausado')
            ->assertDontSee('Perfil de otra cuenta')
            ->assertDontSee('Posts, fotos e hilos públicos');
    }

    public function test_manual_post_waits_for_review_then_queues_every_selected_destination(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $firstDestination = $this->publicationProfile($user, ['name' => 'Sitio uno']);
        $secondDestination = $this->publicationProfile($user, ['name' => 'Sitio dos']);
        $article = $user->aiArticles()->create([
            'title' => 'Borrador por revisar',
            'content' => '<p>Contenido listo.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
        $task = Scheduler::query()->create([
            'user_id' => $user->id,
            'ai_article_id' => $article->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => 'Generar post',
            'status' => Scheduler::STATUS_COMPLETED,
            'step' => 'Borrador listo para revisión',
            'progress' => 100,
            'max_attempts' => 3,
            'payload' => [
                'requires_review' => true,
                'review_approved' => false,
                'publication_ready' => false,
                'publication_profile_ids' => [$firstDestination->id, $secondDestination->id],
            ],
            'events' => [],
        ]);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.publish', $task), [
                'publication_profile_ids' => [$firstDestination->id, $secondDestination->id],
            ])
            ->assertRedirect(route('admin.manual-posts.create', ['review_task' => $task->id]));

        $task->refresh();
        $this->assertSame(Scheduler::STATUS_QUEUED, $task->status);
        $this->assertTrue($task->payload['review_approved']);
        $this->assertTrue($task->payload['publication_ready']);
        Queue::assertPushedOn('publication', PublishQuickPost::class);
    }

    public function test_review_can_add_images_and_change_publication_destinations(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $company = $user->companies()->create(['name' => 'Empresa de revisión', 'active' => true]);
        $destination = $this->publicationProfile($user, ['company_id' => $company->id]);
        $article = $user->aiArticles()->create([
            'title' => 'Borrador sin imagen',
            'content' => '<p>Contenido listo.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
        $task = Scheduler::query()->create([
            'user_id' => $user->id,
            'ai_article_id' => $article->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => 'Generar post',
            'status' => Scheduler::STATUS_COMPLETED,
            'step' => 'Borrador listo para revisión',
            'progress' => 100,
            'max_attempts' => 3,
            'payload' => [
                'requires_review' => true,
                'review_approved' => false,
                'publication_profile_ids' => [],
                'company_ids' => [],
            ],
            'events' => [],
        ]);

        $this->actingAs($user)
            ->put(route('admin.manual-posts.review.update', $task), [
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
                'images' => [UploadedFile::fake()->image('portada.jpg', 1200, 630)],
            ])
            ->assertRedirect(route('admin.manual-posts.create', ['review_task' => $task->id]));

        $task->refresh();
        $image = $article->fresh('images')->images->sole();
        $this->assertSame([$company->id], $task->payload['company_ids']);
        $this->assertSame([$destination->id], $task->payload['publication_profile_ids']);
        $this->assertSame(AiImage::TYPE_MAIN, $image->type);
        $this->assertSame('upload', $image->model);
        Storage::disk('local')->assertExists($image->file_path);
    }

    public function test_url_only_generates_an_ai_image_when_that_option_is_selected(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store-url'), [
                'url' => 'https://x.com/openai/status/123456',
                'ai_prompt_profile_id' => $profile->id,
                'image_mode' => 'generate',
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Scheduler::query()->sole()->payload['generate_image']);
    }

    public function test_user_can_authorize_a_manual_post_for_direct_publication(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $company = $user->companies()->create(['name' => 'Empresa directa', 'active' => true]);
        $destination = $this->publicationProfile($user, ['company_id' => $company->id]);
        $content = str_repeat('Contenido suficiente para generar una nota y autorizar su publicación inmediata. ', 3);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store'), [
                'content' => $content,
                'ai_prompt_profile_id' => $profile->id,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
                'publish_without_review' => true,
            ])
            ->assertSessionHasNoErrors();

        $task = Scheduler::query()->sole();
        $this->assertFalse($task->payload['requires_review']);
        $this->assertSame([$destination->id], $task->payload['publication_profile_ids']);
    }

    public function test_direct_publication_requires_a_selected_destination(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store-url'), [
                'url' => 'https://x.com/openai/status/123456',
                'ai_prompt_profile_id' => $profile->id,
                'image_mode' => 'original',
                'publish_without_review' => true,
            ])
            ->assertSessionHasErrors('publication_profile_ids');

        $this->assertDatabaseCount('schedulers', 0);
    }

    public function test_audio_upload_is_transcribed_for_voice_mode(): void
    {
        config()->set('services.openai.api_key', 'test-key');
        Http::fake([
            'https://api.openai.com/v1/audio/transcriptions' => Http::response([
                'text' => 'Esta es una transcripción de prueba.',
            ]),
        ]);
        $user = User::factory()->create();
        $audio = UploadedFile::fake()->create('nota.mp3', 20, 'audio/mpeg');

        $this->actingAs($user)
            ->postJson(route('admin.manual-posts.transcribe'), ['audio' => $audio])
            ->assertOk()
            ->assertJsonPath('text', 'Esta es una transcripción de prueba.');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/audio/transcriptions'));
    }

    public function test_quick_post_can_use_the_same_global_profile_for_every_user(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $globalProfile = app(AiPromptProfileService::class)->ensureDefaultFor($otherUser);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store-url'), [
                'url' => 'https://x.com/openai/status/123456',
                'ai_prompt_profile_id' => $globalProfile->id,
                'image_mode' => 'original',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('schedulers', 1);
    }

    public function test_operator_can_publish_to_companies_configured_by_an_administrator(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $operator = User::factory()->create(['name' => 'Operadora Noticias', 'is_admin' => false]);
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($admin);
        $company = $admin->companies()->create(['name' => 'Empresa compartida', 'active' => true]);
        $destination = $this->publicationProfile($admin, [
            'company_id' => $company->id,
            'name' => 'Sitio administrado',
        ]);

        $this->actingAs($operator)
            ->get(route('admin.manual-posts.create'))
            ->assertOk()
            ->assertSee('Empresa compartida')
            ->assertSee('Sitio administrado');

        $this->actingAs($operator)
            ->post(route('admin.manual-posts.store'), [
                'content' => str_repeat('Información suficiente para crear una nota periodística con inteligencia artificial. ', 3),
                'ai_prompt_profile_id' => $profile->id,
                'company_ids' => [$company->id],
                'publication_profile_ids' => [$destination->id],
                'publish_without_review' => true,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.quick-posts.index'));

        $task = Scheduler::query()->sole();
        $this->assertSame($operator->id, $task->user_id);
        $this->assertSame([$destination->id], $task->payload['publication_profile_ids']);
        $this->assertFalse($task->payload['requires_review']);
    }

    public function test_operator_can_read_every_users_quick_post_log_but_not_review_their_drafts(): void
    {
        $operator = User::factory()->create(['name' => 'Operador lector', 'is_admin' => false]);
        $author = User::factory()->create(['name' => 'Autora externa']);
        $article = $author->aiArticles()->create([
            'title' => 'Nota global en bitácora',
            'content' => '<p>Contenido.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
        $task = Scheduler::query()->create([
            'user_id' => $author->id,
            'ai_article_id' => $article->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => 'Generar post',
            'status' => Scheduler::STATUS_COMPLETED,
            'step' => 'Borrador listo para revisión',
            'progress' => 100,
            'max_attempts' => 3,
            'payload' => ['requires_review' => true, 'publication_profile_ids' => []],
            'events' => [],
        ]);

        $this->actingAs($operator)
            ->get(route('admin.quick-posts.index'))
            ->assertOk()
            ->assertSee('Autora externa')
            ->assertSee('Nota global en bitácora')
            ->assertSee('Pendiente de revisión')
            ->assertDontSee(route('admin.manual-posts.create', ['review_task' => $task->id]), false);

        $this->actingAs($operator)
            ->get(route('admin.manual-posts.create', ['review_task' => $task->id]))
            ->assertOk()
            ->assertDontSee('Nota global en bitácora');
    }

    public function test_operator_status_and_image_endpoints_are_limited_to_quick_posts(): void
    {
        Storage::fake('local');
        $operator = User::factory()->create(['is_admin' => false]);
        $author = User::factory()->create();
        $quickArticle = $author->aiArticles()->create([
            'title' => 'Nota rápida',
            'content' => '<p>Contenido.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
        $regularArticle = $author->aiArticles()->create([
            'title' => 'Nota privada de IA',
            'content' => '<p>Contenido.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
        $quickTask = Scheduler::query()->create([
            'user_id' => $operator->id,
            'ai_article_id' => $quickArticle->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => 'Post rápido',
            'status' => Scheduler::STATUS_COMPLETED,
            'progress' => 100,
            'max_attempts' => 3,
            'payload' => ['requires_review' => true],
            'events' => [],
        ]);
        $regularTask = Scheduler::query()->create([
            'user_id' => $author->id,
            'ai_article_id' => $regularArticle->id,
            'type' => Scheduler::TYPE_AI_ARTICLE,
            'name' => 'Generación privada',
            'status' => Scheduler::STATUS_COMPLETED,
            'progress' => 100,
            'max_attempts' => 3,
            'payload' => [],
            'events' => [],
        ]);
        Storage::disk('local')->put('ai-images/quick.jpg', 'quick-image');
        Storage::disk('local')->put('ai-images/private.jpg', 'private-image');
        $quickImage = $quickArticle->images()->create([
            'type' => AiImage::TYPE_MAIN,
            'prompt' => 'Prueba',
            'model' => 'upload',
            'status' => AiImage::STATUS_GENERATED,
            'file_path' => 'ai-images/quick.jpg',
            'mime_type' => 'image/jpeg',
        ]);
        $regularImage = $regularArticle->images()->create([
            'type' => AiImage::TYPE_MAIN,
            'prompt' => 'Prueba',
            'model' => 'upload',
            'status' => AiImage::STATUS_GENERATED,
            'file_path' => 'ai-images/private.jpg',
            'mime_type' => 'image/jpeg',
        ]);

        $this->actingAs($operator)
            ->getJson(route('admin.scheduler.status', $quickTask))
            ->assertOk()
            ->assertJsonPath('article_url', route('admin.quick-posts.index'))
            ->assertJsonPath('review_url', route('admin.manual-posts.create', ['review_task' => $quickTask->id]));
        $this->actingAs($operator)
            ->getJson(route('admin.scheduler.status', $regularTask))
            ->assertForbidden();
        $this->actingAs($operator)
            ->get(route('admin.ai-images.file', $quickImage))
            ->assertOk();
        $this->actingAs($operator)
            ->get(route('admin.ai-images.file', $regularImage))
            ->assertForbidden();
    }

    public function test_quick_post_cannot_use_an_unavailable_publication_profile(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $otherPublicationProfile = $this->publicationProfile($otherUser, ['active' => false]);

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store-url'), [
                'url' => 'https://x.com/openai/status/123456',
                'ai_prompt_profile_id' => $profile->id,
                'image_mode' => 'original',
                'publication_profile_ids' => [$otherPublicationProfile->id],
            ])
            ->assertSessionHasErrors('publication_profile_ids.0');

        $this->assertDatabaseCount('schedulers', 0);
    }

    public function test_capture_job_archives_the_original_then_hands_off_to_the_ai_queue(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $url = 'https://x.com/openai/status/123456';
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $task = app(SchedulerService::class)->createQuickPostTask($user, $profile, $url);
        $sourcePost = SourcePost::query()->create([
            'origin_type' => SourcePost::ORIGIN_QUICK_POST,
            'social_platform' => 'x',
            'title' => 'Publicación original archivada',
            'content' => 'Contenido original.',
            'url' => $url,
            'canonical_url' => $url,
            'hash' => hash('sha256', 'quick-post-test'),
            'status' => SourcePost::STATUS_FETCHED,
            'captured_at' => now(),
        ]);
        $capture = Mockery::mock(SocialPostCaptureService::class);
        $capture->shouldReceive('capture')->once()->with($url)->andReturn($sourcePost->load('media'));

        (new CaptureQuickPost($task->id))->handle($capture, app(SchedulerService::class));

        $task->refresh();
        $this->assertSame($sourcePost->id, $task->source_post_id);
        $this->assertSame([$sourcePost->id], $task->payload['source_post_ids']);
        $this->assertSame(Scheduler::STATUS_QUEUED, $task->status);
        Queue::assertPushedOn('ai-text', GenerateAiArticle::class);
    }

    public function test_generated_posts_are_visible_in_the_history(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $article = $user->aiArticles()->create(['title' => 'Post visual generado', 'content' => '<p>Contenido.</p>', 'status' => AiArticle::STATUS_DRAFT]);
        $task = Scheduler::query()->create([
            'user_id' => $user->id,
            'ai_article_id' => $article->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => 'Generar post',
            'status' => Scheduler::STATUS_COMPLETED,
            'step' => 'Borrador listo para revisión',
            'progress' => 100,
            'max_attempts' => 3,
            'payload' => ['requires_review' => true, 'publication_profile_ids' => []],
            'events' => [],
        ]);

        $this->actingAs($user)
            ->get(route('admin.quick-posts.index'))
            ->assertOk()
            ->assertSee('Bitácora de publicación')
            ->assertSee('Post visual generado')
            ->assertSee('Revisar borrador')
            ->assertSee(route('admin.manual-posts.create', ['review_task' => $task->id]), false)
            ->assertDontSee('Nuevo desde URL');
    }

    public function test_owner_can_retry_a_failed_destination_from_the_quick_post_history(): void
    {
        Http::fake([
            'wp.test/wp-json/wp/v2/posts' => Http::response([
                'id' => 321,
                'link' => 'https://wp.test/nota-reintentada',
                'status' => 'publish',
            ], 201),
        ]);

        $user = User::factory()->create();
        $destination = $this->publicationProfile($user, ['name' => 'Blog de prueba']);
        $article = $user->aiArticles()->create([
            'title' => 'Nota para reintentar',
            'content' => '<p>Contenido listo para publicar.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
        Scheduler::query()->create([
            'user_id' => $user->id,
            'ai_article_id' => $article->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => 'Post rápido',
            'status' => Scheduler::STATUS_COMPLETED,
            'progress' => 100,
            'max_attempts' => 3,
            'payload' => ['publication_profile_ids' => [$destination->id]],
            'events' => [],
        ]);
        $publication = Publication::query()->create([
            'user_id' => $user->id,
            'wordpress_site_id' => $destination->id,
            'ai_article_id' => $article->id,
            'status' => Publication::STATUS_FAILED,
            'last_action' => 'publish_failed',
            'error_message' => 'rest_cannot_create',
        ]);

        $this->actingAs($user)
            ->get(route('admin.quick-posts.index'))
            ->assertOk()
            ->assertSee('El usuario de WordPress no tiene permiso para crear entradas.')
            ->assertSee(route('admin.quick-posts.publications.retry', $publication), false);

        $this->actingAs($user)
            ->post(route('admin.quick-posts.publications.retry', $publication))
            ->assertRedirect(route('admin.quick-posts.index'))
            ->assertSessionHas('status', 'Publicado correctamente en Blog de prueba.');

        $this->assertDatabaseHas('publications', [
            'id' => $publication->id,
            'status' => Publication::STATUS_PUBLISHED,
            'remote_url' => 'https://wp.test/nota-reintentada',
        ]);
    }

    public function test_history_is_paginated_in_groups_of_fifty(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 51) as $index) {
            Scheduler::query()->create([
                'user_id' => $user->id,
                'type' => Scheduler::TYPE_QUICK_POST,
                'name' => "Post {$index}",
                'status' => Scheduler::STATUS_COMPLETED,
                'step' => 'Finalizado',
                'progress' => 100,
                'max_attempts' => 3,
                'payload' => [],
                'events' => [],
            ]);
        }

        $this->actingAs($user)
            ->get(route('admin.quick-posts.index'))
            ->assertOk()
            ->assertSee('Mostrando 1 a 50 de 51 publicaciones')
            ->assertSee('Página 1 de 2')
            ->assertViewHas('tasks', fn ($tasks): bool => $tasks->total() === 51
                && $tasks->perPage() === 50
                && $tasks->count() === 50);
    }

    public function test_invalid_or_unsupported_urls_never_start_capture(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('admin.manual-posts.store-url'), ['url' => 'https://example.com/article'])
            ->assertSessionHasErrors('url');

        $this->assertDatabaseCount('schedulers', 0);
    }

    public function test_original_media_is_copied_to_the_generated_draft_for_later_publication(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $post = SourcePost::query()->create([
            'origin_type' => SourcePost::ORIGIN_QUICK_POST,
            'social_platform' => 'facebook',
            'title' => 'Post original',
            'content' => 'Contenido original.',
            'url' => 'https://www.facebook.com/story.php?story_fbid=1&id=2',
            'canonical_url' => 'https://www.facebook.com/story.php?story_fbid=1&id=2',
            'hash' => hash('sha256', 'quick-post-original-images'),
            'status' => SourcePost::STATUS_FETCHED,
            'captured_at' => now(),
        ]);
        $article = $user->aiArticles()->create([
            'source_post_ids' => [$post->id],
            'title' => 'Post recreado',
            'content' => '<p>Contenido recreado.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);

        foreach ([0, 1] as $position) {
            $sourcePath = "source-posts/test/original-{$position}.jpg";
            Storage::disk('local')->put($sourcePath, "image-{$position}");
            SourcePostMedia::query()->create([
                'source_post_id' => $post->id,
                'position' => $position,
                'original_url' => "https://facebook.test/original-{$position}.jpg",
                'url_hash' => hash('sha256', "original-image-{$position}"),
                'file_path' => $sourcePath,
                'mime_type' => 'image/jpeg',
                'width' => 1200,
                'height' => 630,
            ]);
        }

        $count = app(OriginalPostImageService::class)->attach($article, $post->fresh('media'));
        $images = $article->fresh('images')->images;

        $this->assertSame(2, $count);
        $this->assertSame(AiImage::TYPE_MAIN, $images->first()->type);
        $this->assertSame(AiImage::TYPE_VARIANT, $images->last()->type);
        $this->assertTrue($images->every(fn (AiImage $image) => $image->model === 'original'));
        $this->assertTrue($images->every(fn (AiImage $image) => Storage::disk('local')->exists($image->file_path)));
    }

    public function test_original_mode_finishes_the_ai_draft_without_generating_a_new_image(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $url = 'https://www.instagram.com/p/ORIGINAL123/';
        $task = app(SchedulerService::class)->createQuickPostTask($user, $profile, $url, 'original');
        $post = SourcePost::query()->create([
            'origin_type' => SourcePost::ORIGIN_QUICK_POST,
            'social_platform' => 'instagram',
            'title' => 'Post original',
            'content' => 'Contenido original.',
            'url' => $url,
            'canonical_url' => $url,
            'hash' => hash('sha256', 'quick-post-original-mode'),
            'status' => SourcePost::STATUS_FETCHED,
            'captured_at' => now(),
        ]);
        Storage::disk('local')->put('source-posts/test/original-mode.jpg', 'original');
        SourcePostMedia::query()->create([
            'source_post_id' => $post->id,
            'position' => 0,
            'original_url' => 'https://instagram.test/original-mode.jpg',
            'url_hash' => hash('sha256', 'original-mode-image'),
            'file_path' => 'source-posts/test/original-mode.jpg',
            'mime_type' => 'image/jpeg',
        ]);
        $task->update([
            'source_post_id' => $post->id,
            'payload' => [
                ...$task->payload,
                'source_post_ids' => [$post->id],
            ],
        ]);
        $article = $user->aiArticles()->create([
            'source_post_ids' => [$post->id],
            'ai_prompt_profile_id' => $profile->id,
            'title' => 'Post recreado con IA',
            'content' => '<p>Contenido recreado.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
        $articles = Mockery::mock(AiArticleService::class);
        $articles->shouldReceive('generateTextDraft')
            ->once()
            ->andReturnUsing(function ($taskUser, $taskProfile, $sourcePosts, $onPrepared) use ($article) {
                $onPrepared($article);

                return $article;
            });

        (new GenerateAiArticle($task->id))->handle(
            $articles,
            app(SchedulerService::class),
            app(OriginalPostImageService::class),
        );

        $this->assertSame(Scheduler::STATUS_COMPLETED, $task->fresh()->status);
        $this->assertDatabaseHas('ai_images', [
            'ai_article_id' => $article->id,
            'type' => AiImage::TYPE_MAIN,
            'model' => 'original',
            'status' => AiImage::STATUS_GENERATED,
        ]);
        Queue::assertNotPushed(GenerateAiImage::class);
    }

    public function test_ready_quick_post_is_queued_for_all_selected_publication_profiles(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $firstDestination = $this->publicationProfile($user, [
            'name' => 'Sitio uno',
            'rest_api_url' => 'https://one.test',
        ]);
        $secondDestination = $this->publicationProfile($user, [
            'name' => 'Sitio dos',
            'rest_api_url' => 'https://two.test',
        ]);
        $task = app(SchedulerService::class)->createQuickPostTask(
            $user,
            $profile,
            'https://x.com/example/status/123456',
            'original',
            [$firstDestination->id, $secondDestination->id],
        );
        $article = $user->aiArticles()->create([
            'title' => 'Post listo',
            'content' => '<p>Contenido listo.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);

        app(SchedulerService::class)->completeOrPublish(
            $task,
            $article,
            'El borrador y sus imágenes están listos.',
        );

        $task->refresh();
        $this->assertSame(Scheduler::STATUS_QUEUED, $task->status);
        $this->assertSame(90, $task->progress);
        $this->assertTrue($task->payload['publication_ready']);
        Queue::assertPushedOn('publication', PublishQuickPost::class);
    }

    public function test_review_post_completes_as_a_draft_without_publishing(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $destination = $this->publicationProfile($user);
        $task = app(SchedulerService::class)->createQuickPostTask(
            $user,
            $profile,
            'https://x.com/example/status/123456',
            'original',
            [$destination->id],
            null,
            true,
        );
        $article = $user->aiArticles()->create([
            'title' => 'Borrador pendiente de revisión',
            'content' => '<p>Contenido listo.</p>',
            'status' => AiArticle::STATUS_DRAFT,
        ]);

        app(SchedulerService::class)->completeOrPublish($task, $article, 'El borrador está listo.');

        $task->refresh();
        $this->assertSame(Scheduler::STATUS_COMPLETED, $task->status);
        $this->assertSame($article->id, $task->ai_article_id);
        $this->assertSame('Borrador listo para revisión', $task->step);
        $this->assertFalse($task->payload['publication_ready']);
        Queue::assertNotPushed(PublishQuickPost::class);
    }

    public function test_publication_job_publishes_in_every_selected_destination(): void
    {
        Queue::fake();
        Http::fake([
            'one.test/wp-json/wp/v2/posts' => Http::response([
                'id' => 101,
                'link' => 'https://one.test/post-rapido',
                'status' => 'publish',
            ], 201),
            'two.test/wp-json/wp/v2/posts' => Http::response([
                'id' => 202,
                'link' => 'https://two.test/post-rapido',
                'status' => 'publish',
            ], 201),
        ]);
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $firstDestination = $this->publicationProfile($user, [
            'name' => 'Sitio uno',
            'rest_api_url' => 'https://one.test',
        ]);
        $secondDestination = $this->publicationProfile($user, [
            'name' => 'Sitio dos',
            'rest_api_url' => 'https://two.test',
        ]);
        $task = app(SchedulerService::class)->createQuickPostTask(
            $user,
            $profile,
            'https://x.com/example/status/123456',
            'original',
            [$firstDestination->id, $secondDestination->id],
        );
        $article = $user->aiArticles()->create([
            'title' => 'Post listo para publicar',
            'content' => '<p>Contenido del post rápido.</p>',
            'excerpt' => 'Extracto',
            'slug' => 'post-listo',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
        $task->update([
            'ai_article_id' => $article->id,
            'payload' => [
                ...$task->payload,
                'publication_ready' => true,
            ],
        ]);

        (new PublishQuickPost($task->id))->handle(
            app(PublicationService::class),
            app(SchedulerService::class),
        );

        $this->assertSame(Scheduler::STATUS_COMPLETED, $task->fresh()->status);
        $this->assertDatabaseHas('publications', [
            'wordpress_site_id' => $firstDestination->id,
            'ai_article_id' => $article->id,
            'status' => Publication::STATUS_PUBLISHED,
            'remote_url' => 'https://one.test/post-rapido',
        ]);
        $this->assertDatabaseHas('publications', [
            'wordpress_site_id' => $secondDestination->id,
            'ai_article_id' => $article->id,
            'status' => Publication::STATUS_PUBLISHED,
            'remote_url' => 'https://two.test/post-rapido',
        ]);
        $this->assertDatabaseCount('publications', 2);
    }

    public function test_the_same_task_cannot_generate_two_drafts_concurrently(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $task = app(SchedulerService::class)->createQuickPostTask(
            $user,
            $profile,
            'https://x.com/example/status/123456',
            'original',
        );
        $lock = Cache::lock("scheduler:generate-ai-article:{$task->id}", 300);
        $this->assertTrue($lock->get());
        $articles = Mockery::mock(AiArticleService::class);
        $articles->shouldNotReceive('generateTextDraft');

        try {
            (new GenerateAiArticle($task->id))->handle(
                $articles,
                app(SchedulerService::class),
                app(OriginalPostImageService::class),
            );
        } finally {
            $lock->release();
        }

        $this->assertDatabaseCount('ai_articles', 0);
        $this->assertSame(Scheduler::STATUS_QUEUED, $task->fresh()->status);
    }

    private function publicationProfile(User $user, array $overrides = []): WordPressSite
    {
        return $user->wordpressSites()->create(array_merge([
            'type' => WordPressSite::TYPE_WORDPRESS,
            'name' => 'Perfil WordPress',
            'rest_api_url' => 'https://wp.test',
            'username' => 'editor',
            'application_password' => 'app-pass',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ], $overrides));
    }
}
