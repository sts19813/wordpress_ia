<?php

namespace Tests\Feature\Scheduler;

use App\Jobs\GenerateSourceArticle;
use App\Jobs\ScanSourceSite;
use App\Models\AiArticle;
use App\Models\Publication;
use App\Models\Scheduler;
use App\Models\SourcePost;
use App\Models\SourceSite;
use App\Models\User;
use App\Models\WordPressSite;
use App\Services\AiPromptProfileService;
use App\Services\SourcePipelineService;
use App\Services\SourcePublicationPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SourcePipelineQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_due_sources_are_enqueued_once_and_receive_their_next_execution_date(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $site = $this->sourceSite($user, $profile->id, [
            'frequency_minutes' => 1440,
            'next_scan_at' => now()->subMinute(),
        ]);

        $this->artisan('sources:scan-due')->assertSuccessful();

        $task = Scheduler::query()->sole();
        $this->assertSame(Scheduler::TYPE_SOURCE_SCAN, $task->type);
        $this->assertSame($site->id, $task->source_site_id);
        $this->assertTrue($site->fresh()->next_scan_at->isAfter(now()->addMinutes(50)));
        Queue::assertPushedOn('source-pipeline', ScanSourceSite::class);

        $this->artisan('sources:scan-due')->assertSuccessful();
        $this->assertDatabaseCount('schedulers', 1);
    }

    public function test_programmer_lists_every_next_source_run_and_allows_manual_queueing(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $company = $user->companies()->create(['name' => 'Empresa programada', 'active' => true]);
        $site = $this->sourceSite($user, $profile->id, [
            'name' => 'Forbes programado',
            'company_id' => $company->id,
            'daily_publication_target' => 2,
            'frequency_minutes' => 24 * 60,
            'next_scan_at' => now()->addDay(),
        ]);

        $this->actingAs($user)
            ->get(route('admin.scheduler.index'))
            ->assertOk()
            ->assertSee('Próximas consultas de sitios fuente')
            ->assertSee('Forbes programado')
            ->assertSee('2 artículos')
            ->assertSee($site->next_scan_at->format('d/m/y H:i'))
            ->assertSee('<span class="badge badge-light-primary">Empresa programada</span>', false)
            ->assertSee('Consultar')
            ->assertDontSee('Máximo')
            ->assertDontSee('class="table-responsive"', false);

        $this->actingAs($user)
            ->post(route('admin.scheduler.sources.run', $site))
            ->assertRedirect();

        $task = Scheduler::query()->sole();
        $this->assertSame('manual', $task->payload['trigger']);
        Queue::assertPushed(ScanSourceSite::class);
    }

    public function test_programmer_displays_inactive_sources_with_a_visible_status(): void
    {
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $this->sourceSite($user, $profile->id, [
            'name' => 'Fuente detenida',
            'active' => false,
            'next_scan_at' => null,
        ]);

        $this->actingAs($user)
            ->get(route('admin.scheduler.index'))
            ->assertOk()
            ->assertSee('Fuente detenida')
            ->assertSee('Inactivo')
            ->assertSee('scheduler-inactive-badge', false);
    }

    public function test_a_queued_source_scan_can_be_requested_without_running_it_in_the_http_request(): void
    {
        Queue::fake();
        Http::fake([
            'source.test/wp-json/wp/v2/posts*' => Http::response([]),
        ]);
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $site = $this->sourceSite($user, $profile->id);

        $this->actingAs($user)->post(route('admin.scheduler.sources.run', $site))->assertRedirect();
        $task = Scheduler::query()->sole();

        $this->actingAs($user)
            ->post(route('admin.scheduler.execute', $task))
            ->assertRedirect(route('admin.scheduler.index', ['task' => $task->id]));

        $this->assertSame(Scheduler::STATUS_QUEUED, $task->fresh()->status);
        $this->assertSame('Esperando un procesador de cola', $task->fresh()->step);
        $this->assertTrue(collect($task->fresh()->events)->contains(
            fn (array $event) => str_contains($event['message'], 'continuará en segundo plano'),
        ));
        Queue::assertPushed(ScanSourceSite::class);
    }

    public function test_complete_pipeline_scans_generates_and_publishes_accepted_notes_as_tracked_jobs(): void
    {
        Queue::fake();
        config(['services.openai.api_key' => 'test-key']);
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $profile->update(['generate_image' => false]);
        $destinationOwner = User::factory()->create();
        $firstCompany = $user->companies()->create(['name' => 'Empresa Uno', 'active' => true]);
        $secondCompany = $user->companies()->create(['name' => 'Empresa Dos', 'active' => true]);
        $wordpressSite = $user->wordpressSites()->create([
            'name' => 'Destino editorial',
            'company_id' => $firstCompany->id,
            'rest_api_url' => 'https://target.test',
            'username' => 'editor',
            'application_password' => 'app-pass',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]);
        $secondWordpressSite = $destinationOwner->wordpressSites()->create([
            'name' => 'Destino secundario',
            'company_id' => $secondCompany->id,
            'rest_api_url' => 'https://second-target.test',
            'username' => 'editor',
            'application_password' => 'app-pass',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]);
        $sourceSite = $this->sourceSite($user, $profile->id, [
            'company_id' => $firstCompany->id,
            'wordpress_site_id' => $wordpressSite->id,
            'publication_profile_ids' => [$wordpressSite->id, $secondWordpressSite->id],
            'auto_publish' => true,
        ]);

        Http::fake([
            'source.test/wp-json/wp/v2/posts*' => Http::response([[
                'title' => ['rendered' => 'Congreso aprueba paquete económico'],
                'content' => ['rendered' => $this->completeSourceHtml()],
                'excerpt' => ['rendered' => '<p>La medida fue aprobada por el Congreso.</p>'],
                'date' => '2026-07-28T12:00:00',
                'link' => 'https://source.test/politica/paquete-economico',
                'slug' => 'paquete-economico',
                '_embedded' => [
                    'author' => [['name' => 'Redacción']],
                    'wp:term' => [],
                ],
            ]]),
            '*/responses' => Http::response([
                'model' => 'gpt-4.1-mini',
                'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
                    'title' => 'Nuevo análisis del paquete económico',
                    'content' => '<p>Contenido generado con los hechos de la fuente.</p>',
                    'excerpt' => 'Resumen del paquete económico.',
                    'meta_description' => 'Descripción para buscadores.',
                    'slug' => 'analisis-paquete-economico',
                    'categories' => [],
                    'tags' => [],
                    'seo_keywords' => ['economía'],
                    'faqs' => [],
                    'conclusion' => 'La medida entrará en vigor.',
                ], JSON_THROW_ON_ERROR)]]]],
                'usage' => ['total_tokens' => 120],
            ]),
            'target.test/wp-json/wp/v2/posts' => Http::response([
                'id' => 987,
                'link' => 'https://target.test/analisis-paquete-economico',
                'status' => 'publish',
            ], 201),
        ]);

        $this->actingAs($user)->post(route('admin.scheduler.sources.run', $sourceSite))->assertRedirect();
        $scanTask = Scheduler::query()->sole();

        app()->call([new ScanSourceSite($scanTask->id, $sourceSite->id), 'handle']);

        $scanTask->refresh();
        $articleTask = Scheduler::query()->where('type', Scheduler::TYPE_SOURCE_ARTICLE)->sole();
        $this->assertSame(Scheduler::STATUS_COMPLETED, $scanTask->status);
        $this->assertSame(1, SourcePost::query()->count());
        $this->assertTrue(SourcePost::query()->sole()->filter_applies);
        Queue::assertPushed(GenerateSourceArticle::class);

        $articleTask->update(['payload' => [
            ...$articleTask->payload,
            'publication_profile_ids' => [$wordpressSite->id],
            'wordpress_site_id' => null,
            'company_id' => null,
        ]]);

        app()->call([new GenerateSourceArticle($articleTask->id, $sourceSite->id), 'handle']);

        $articleTask->refresh();
        $this->assertSame(Scheduler::STATUS_COMPLETED, $articleTask->status);
        $this->assertSame(AiArticle::STATUS_DRAFT, AiArticle::query()->sole()->status);
        $this->assertSame(1, Publication::query()->where('status', Publication::STATUS_PUBLISHED)->count());
        $this->assertEqualsCanonicalizing(
            [$wordpressSite->id],
            Publication::query()->pluck('wordpress_site_id')->all(),
        );
        $this->assertTrue(collect($articleTask->fresh()->events)->contains(
            fn (array $event) => str_contains($event['message'], '1 perfil'),
        ));

        $this->actingAs($user)
            ->get(route('admin.scheduler.index', ['task' => $articleTask->id]))
            ->assertOk()
            ->assertSee('Completados')
            ->assertSee('Nuevo análisis del paquete económico')
            ->assertSee('Ver borrador')
            ->assertSee('Ver fuente')
            ->assertSee('Ver publicado')
            ->assertSee('https://target.test/analisis-paquete-economico');
    }

    public static function sourceImages(): array
    {
        return [
            'foto de la fuente' => [true, true],
            'foto generada por IA' => [false, true],
            'sin foto disponible' => [false, false],
        ];
    }

    #[DataProvider('sourceImages')]
    public function test_daily_posts_share_a_branded_image_on_meta_only(bool $sourcePhoto, bool $generate): void
    {
        Queue::fake();
        Storage::fake('local');
        Storage::fake('public');
        config(['services.openai.api_key' => 'test-key']);
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $profile->update(['use_source_image' => true, 'generate_image' => $generate]);
        $company = $user->companies()->create(['name' => 'Cancún News', 'active' => true]);
        $destinations = [];
        foreach ([
            WordPressSite::TYPE_WORDPRESS => ['rest_api_url' => 'https://wp.test', 'username' => 'editor', 'application_password' => 'demo'],
            WordPressSite::TYPE_FACEBOOK_PAGE => ['facebook_page_id' => '123', 'facebook_access_token' => 'demo'],
            WordPressSite::TYPE_INSTAGRAM => ['instagram_account_id' => '456', 'instagram_access_token' => 'demo'],
        ] as $type => $attributes) {
            $destinations[$type] = $user->wordpressSites()->create([
                'company_id' => $company->id,
                'name' => $type,
                'type' => $type,
                'status' => WordPressSite::STATUS_ACTIVE,
                'active' => true,
                ...$attributes,
            ]);
        }
        $site = $this->sourceSite($user, $profile->id, ['company_id' => $company->id, 'auto_publish' => true]);
        $source = SourcePost::create([
            'source_site_id' => $site->id,
            'title' => 'Paquete económico',
            'content' => strip_tags($this->completeSourceHtml()),
            'url' => 'https://source.test/nota',
            'hash' => hash('sha256', 'nota'),
            'status' => SourcePost::STATUS_FETCHED,
            'image_url' => $sourcePhoto ? 'https://source.test/nota.jpg' : null,
        ]);
        $photo = UploadedFile::fake()->image('nota.jpg', 1200, 800)->get();
        Http::preventStrayRequests();
        Http::fake([
            'source.test/nota.jpg' => Http::response($photo, 200, ['Content-Type' => 'image/jpeg']),
            '*/responses' => Http::response(['output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
                'title' => 'Aprueban el paquete económico',
                'content' => $this->completeSourceHtml(),
                'excerpt' => 'Resumen de la nota',
                'slug' => 'paquete-economico',
            ])]]]]]),
            '*/images/generations' => Http::response(['data' => [['b64_json' => base64_encode($photo)]]]),
            'wp.test/wp-json/wp/v2/media' => Http::response(['id' => 32, 'source_url' => 'https://wp.test/foto.jpg']),
            'wp.test/wp-json/wp/v2/posts' => Http::response(['id' => 45, 'link' => 'https://wp.test/nota', 'status' => 'publish']),
            'graph.facebook.com/*/me?*' => Http::response(['id' => '123', 'name' => 'Noticias', 'category' => 'News']),
            'graph.facebook.com/*/123/photos' => Http::response(['id' => 'photo']),
            'graph.facebook.com/*/123/feed' => Http::response(['id' => '123_789']),
            'graph.facebook.com/*/123_789*' => Http::response(['permalink_url' => 'https://www.facebook.com/123/posts/789']),
            'graph.facebook.com/*/456/media' => Http::response(['id' => 'container']),
            'graph.facebook.com/*/container*' => Http::response(['status_code' => 'FINISHED']),
            'graph.facebook.com/*/456/media_publish' => Http::response(['id' => 'ig-post']),
            'graph.facebook.com/*/ig-post*' => Http::response(['permalink' => 'https://www.instagram.com/p/demo/']),
        ]);

        $pipeline = app(SourcePipelineService::class);
        $task = $pipeline->enqueueArticles($pipeline->enqueueScan($site), [$source->id])->sole();
        app()->call([new GenerateSourceArticle($task->id, $site->id), 'handle']);

        $this->assertSame(Scheduler::STATUS_COMPLETED, $task->refresh()->status, (string) $task->last_error);
        $article = $task->article;
        $template = $article->images()->where('model', 'social-template')->sole();
        $this->assertSame($company->id, $template->source_context['template']['company_id']);
        $this->assertSame($article->mainImage()?->id, $template->source_context['template']['source_image_id']);
        $this->assertSame($sourcePhoto ? 'original' : ($generate ? $profile->image_model : null), $article->mainImage()?->model);
        foreach ($destinations as $destination) {
            $post = $article->publications()->where('wordpress_site_id', $destination->id)->sole();
            $this->assertSame(Publication::STATUS_PUBLISHED, $post->status, (string) $post->error_message);
            $this->assertSame($destination->isSocial() ? $template->id : $article->mainImage()?->id, $post->ai_image_id);
        }
        $this->assertCount((int) (! $sourcePhoto && $generate), Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/images/generations')));
        $this->assertCount((int) ($sourcePhoto || $generate), Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/wp-json/wp/v2/media')));
        Storage::disk('public')->assertExists("instagram-media/{$template->id}.jpg");
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/123/photos')
            && $r->hasFile('source', Storage::disk('local')->get($template->file_path), basename($template->file_path)));
    }

    public function test_scan_creates_only_the_configured_number_of_generation_jobs(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $destination = $user->wordpressSites()->create([
            'name' => 'Destino con cupo',
            'rest_api_url' => 'https://destination.test',
            'username' => 'editor',
            'application_password' => 'app-pass',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]);
        $sourceSite = $this->sourceSite($user, $profile->id, [
            'max_posts_per_scan' => 3,
            'max_generations_per_scan' => 1,
            'publication_profile_ids' => [$destination->id],
            'publication_schedules' => [
                $destination->id => ['daily_target' => 1, 'priority_time' => '00:00'],
            ],
            'auto_publish' => true,
        ]);
        $posts = collect(range(1, 3))->map(fn (int $number) => [
            'title' => ['rendered' => "Nota económica {$number}"],
            'content' => ['rendered' => $this->completeSourceHtml()],
            'excerpt' => ['rendered' => '<p>Resumen económico.</p>'],
            'date' => "2026-07-28T1{$number}:00:00",
            'link' => "https://source.test/nota-{$number}",
            'slug' => "nota-{$number}",
            '_embedded' => ['author' => [['name' => 'Redacción']], 'wp:term' => []],
        ])->all();

        Http::fake([
            'source.test/wp-json/wp/v2/posts*' => Http::response($posts),
        ]);

        $this->actingAs($user)->post(route('admin.scheduler.sources.run', $sourceSite))->assertRedirect();
        $scanTask = Scheduler::query()->sole();
        app()->call([new ScanSourceSite($scanTask->id, $sourceSite->id), 'handle']);

        $this->assertSame(3, SourcePost::query()->count());
        $this->assertSame(1, Scheduler::query()->where('type', Scheduler::TYPE_SOURCE_ARTICLE)->count());
        $this->assertSame(2, $scanTask->fresh()->payload['generation_skipped']);
        $this->assertTrue(collect($scanTask->fresh()->events)->contains(
            fn (array $event) => str_contains($event['message'], 'alcanzaron su cantidad diaria'),
        ));
    }

    public function test_daily_destination_targets_allocate_every_generated_article_to_available_profiles(): void
    {
        Carbon::setTestNow('2026-08-12 09:00:00');
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $destinations = collect(['Destino A', 'Destino B'])->map(fn (string $name) => $user->wordpressSites()->create([
            'name' => $name,
            'rest_api_url' => 'https://'.str($name)->slug().'.test',
            'username' => 'editor',
            'application_password' => 'app-pass',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]));
        $site = $this->sourceSite($user, $profile->id, [
            'publication_profile_ids' => $destinations->pluck('id')->all(),
            'publication_schedules' => [
                $destinations[0]->id => ['daily_target' => 2, 'priority_time' => '08:00'],
                $destinations[1]->id => ['daily_target' => 4, 'priority_time' => '09:00'],
            ],
            'auto_publish' => true,
        ]);

        $planner = app(SourcePublicationPlanner::class);
        $this->assertSame(4, $planner->generationCapacity($site));
        $this->assertSame([
            [$destinations[0]->id, $destinations[1]->id],
            [$destinations[0]->id, $destinations[1]->id],
            [$destinations[0]->id, $destinations[1]->id],
            [$destinations[0]->id, $destinations[1]->id],
        ], $planner->allocate($site, 4));

        Carbon::setTestNow();
    }

    public function test_company_daily_target_counts_each_generated_article_once_for_all_destinations(): void
    {
        Carbon::setTestNow('2026-08-12 09:00:00');
        $user = User::factory()->create();
        $profile = app(AiPromptProfileService::class)->ensureDefaultFor($user);
        $company = $user->companies()->create(['name' => 'Empresa completa', 'active' => true]);
        $destinations = collect(['Portal', 'Facebook'])->map(fn (string $name) => $user->wordpressSites()->create([
            'company_id' => $company->id,
            'type' => $name === 'Facebook' ? WordPressSite::TYPE_FACEBOOK_PAGE : WordPressSite::TYPE_WORDPRESS,
            'name' => $name,
            'rest_api_url' => $name === 'Portal' ? 'https://portal.test' : null,
            'facebook_page_id' => $name === 'Facebook' ? '123' : null,
            'facebook_access_token' => $name === 'Facebook' ? 'token' : null,
            'username' => $name === 'Portal' ? 'editor' : null,
            'application_password' => $name === 'Portal' ? 'app-pass' : null,
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]));
        $site = $this->sourceSite($user, $profile->id, [
            'company_id' => $company->id,
            'daily_publication_target' => 2,
            'publication_priority_time' => '08:00',
            'auto_publish' => true,
        ]);

        Scheduler::query()->create([
            'user_id' => $user->id,
            'source_site_id' => $site->id,
            'type' => Scheduler::TYPE_SOURCE_ARTICLE,
            'name' => 'Artículo generado',
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'En cola',
            'progress' => 0,
            'attempts' => 0,
            'max_attempts' => 3,
            'payload' => ['publication_profile_ids' => $destinations->pluck('id')->all()],
            'events' => [],
        ]);

        $planner = app(SourcePublicationPlanner::class);
        $this->assertSame(1, $planner->generationCapacity($site));
        $this->assertSame([
            [$destinations[0]->id, $destinations[1]->id],
        ], $planner->allocate($site, 1));

        $instagram = $user->wordpressSites()->create([
            'company_id' => $company->id,
            'type' => WordPressSite::TYPE_INSTAGRAM,
            'name' => 'Instagram',
            'instagram_account_id' => '456',
            'instagram_access_token' => 'token',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]);

        $this->assertSame(1, $planner->generationCapacity($site->fresh()));
        $this->assertSame([
            [$destinations[0]->id, $destinations[1]->id, $instagram->id],
        ], $planner->allocate($site->fresh(), 1));

        Carbon::setTestNow();
    }

    private function sourceSite(User $user, int $profileId, array $overrides = []): SourceSite
    {
        return SourceSite::query()->create(array_merge([
            'automation_user_id' => $user->id,
            'ai_prompt_profile_id' => $profileId,
            'name' => 'Fuente programada',
            'url' => 'https://source.test',
            'type' => SourceSite::TYPE_WORDPRESS_REST,
            'status' => SourceSite::STATUS_ACTIVE,
            'frequency_minutes' => 60,
            'language' => 'es',
            'priority' => 5,
            'auth_method' => SourceSite::AUTH_NONE,
            'daily_limit' => 20,
            'max_posts_per_scan' => 20,
            'max_generations_per_scan' => 5,
            'auto_generate' => true,
            'auto_publish' => false,
            'active' => true,
        ], $overrides));
    }

    private function completeSourceHtml(): string
    {
        return <<<'HTML'
            <p>El Congreso aprobó un paquete económico después de una sesión pública en la que participaron representantes de distintos grupos parlamentarios.</p>
            <p>La iniciativa contiene medidas fiscales, reglas de aplicación y mecanismos de seguimiento para las autoridades responsables durante el próximo ejercicio.</p>
            <p>Los legisladores informaron que los resultados serán evaluados periódicamente y publicados para facilitar la rendición de cuentas.</p>
            HTML;
    }
}
