<?php

namespace Tests\Feature\Publications;

use App\Models\AiArticle;
use App\Models\AiImage;
use App\Models\Company;
use App\Models\Publication;
use App\Models\User;
use App\Models\WordPressSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FacebookPublishingWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_publication_profile_form_offers_wordpress_and_facebook_pages(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('admin.wordpress-sites.create'))
            ->assertOk()
            ->assertSee('Agregar perfil de publicación del post generado')
            ->assertSee('Página de Facebook')
            ->assertSee('Page Access Token')
            ->assertSee('Facebook no permite publicar automáticamente en perfiles personales');
    }

    public function test_user_can_save_and_verify_an_encrypted_facebook_page_profile(): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'category' => 'News & media website',
            ]),
            'graph.facebook.com/v24.0/123456789*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'link' => 'https://www.facebook.com/NoticiasDemo',
            ]),
        ]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->post(route('admin.wordpress-sites.store'), [
            'type' => WordPressSite::TYPE_FACEBOOK_PAGE,
            'name' => 'Facebook Noticias',
            'facebook_page_id' => '123456789',
            'facebook_access_token' => 'page-token-secret',
            'facebook_api_version' => 'v24.0',
            'active' => '1',
        ]);

        $profile = WordPressSite::query()->sole();

        $response->assertRedirect(route('admin.wordpress-sites.index'));
        $this->assertSame(WordPressSite::TYPE_FACEBOOK_PAGE, $profile->type);
        $this->assertSame('123456789', $profile->facebook_page_id);
        $this->assertSame('page-token-secret', $profile->facebook_access_token);
        $this->assertNotSame('page-token-secret', DB::table('wordpress_sites')->value('facebook_access_token'));
        $this->assertNotNull($profile->last_tested_at);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/v24.0/123456789')
            && $request['fields'] === 'id,name,link'
            && $request['access_token'] === 'page-token-secret');
    }

    public function test_a_user_token_is_resolved_to_its_only_managed_page_and_page_token(): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/me/accounts*' => Http::response([
                'data' => [[
                    'id' => '123456789',
                    'name' => 'Noticias Demo',
                    'tasks' => ['CREATE_CONTENT', 'MANAGE'],
                    'access_token' => 'resolved-page-token',
                ]],
            ]),
            'graph.facebook.com/v24.0/me*' => Http::response([
                'error' => [
                    'message' => '(#100) Tried accessing nonexisting field (category)',
                    'code' => 100,
                ],
            ], 400),
            'graph.facebook.com/v24.0/123456789*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'link' => 'https://www.facebook.com/NoticiasDemo',
            ]),
        ]);

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('admin.wordpress-sites.store'), [
            'type' => WordPressSite::TYPE_FACEBOOK_PAGE,
            'name' => 'Facebook Noticias',
            'facebook_page_id' => '999999999',
            'facebook_access_token' => 'user-token',
            'facebook_api_version' => 'v24.0',
            'active' => '1',
        ])->assertRedirect(route('admin.wordpress-sites.index'));

        $profile = WordPressSite::query()->sole();
        $this->assertSame('123456789', $profile->facebook_page_id);
        $this->assertSame('resolved-page-token', $profile->facebook_access_token);
        $this->assertSame(WordPressSite::STATUS_ACTIVE, $profile->status);
    }

    public function test_api_access_blocked_is_reported_as_an_app_restriction(): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'error' => [
                    'message' => 'API access blocked.',
                    'type' => 'OAuthException',
                    'code' => 200,
                ],
            ], 403),
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)->post(route('admin.wordpress-sites.store'), [
            'type' => WordPressSite::TYPE_FACEBOOK_PAGE,
            'name' => 'Facebook bloqueado',
            'facebook_page_id' => '123456789',
            'facebook_access_token' => 'blocked-token',
            'facebook_api_version' => 'v24.0',
            'active' => '1',
        ])->assertSessionHas('warning', fn (string $message): bool => str_contains($message, 'Meta bloqueó el acceso API'));

        $this->assertSame(WordPressSite::STATUS_ERROR, WordPressSite::query()->sole()->status);
        $this->assertStringContainsString('aplicación asociada al token', WordPressSite::query()->sole()->connection_error);
        Http::assertSentCount(1);
    }

    public function test_article_can_be_published_to_a_facebook_page(): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'category' => 'News & media website',
            ]),
            'graph.facebook.com/v24.0/123456789/feed' => Http::response([
                'id' => '123456789_987654321',
            ], 200),
            'graph.facebook.com/v24.0/123456789_987654321*' => Http::response([
                'id' => '123456789_987654321',
                'permalink_url' => 'https://www.facebook.com/NoticiasDemo/posts/987654321',
            ], 200),
        ]);

        $user = User::factory()->create();
        $company = $this->company($user, 'Cancún News');
        $profile = $this->facebookProfile($user, $company);
        $article = $this->article($user);
        $this->publishedWordPressPublication($user, $article, $company, 'https://cancunews.test/titulo-para-facebook', now()->subMinute());
        $otherCompany = $this->company($user, 'Quinta Avenida');
        $this->publishedWordPressPublication($user, $article, $otherCompany, 'https://5avnews.test/titulo-para-facebook');

        $response = $this->actingAs($user)->post(route('admin.publications.publish', $article), [
            'site_ids' => [$profile->id],
        ]);
        $publication = Publication::query()->where('wordpress_site_id', $profile->id)->sole();

        $response->assertRedirect(route('admin.ai-articles.show', $article));
        $this->assertSame($profile->id, $publication->wordpress_site_id);
        $this->assertSame(Publication::STATUS_PUBLISHED, $publication->status);
        $this->assertSame('123456789_987654321', $publication->remote_post_key);
        $this->assertSame('https://www.facebook.com/NoticiasDemo/posts/987654321', $publication->remote_url);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789/feed'
            && str_contains((string) $request['message'], 'Título para Facebook')
            && str_contains((string) $request['message'], 'Resumen del artículo para la publicación.')
            && str_contains((string) $request['message'], '#Política')
            && $request['link'] === 'https://cancunews.test/titulo-para-facebook'
            && $request['access_token'] === 'page-token-secret');
    }

    public function test_switching_an_existing_wordpress_profile_to_facebook_requires_a_page_token(): void
    {
        $user = User::factory()->create();
        $profile = $user->wordpressSites()->create([
            'type' => WordPressSite::TYPE_WORDPRESS,
            'name' => 'WordPress',
            'rest_api_url' => 'https://wp.test',
            'username' => 'editor',
            'application_password' => 'app-password',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]);

        $this->actingAs($user)
            ->put(route('admin.wordpress-sites.update', $profile), [
                'type' => WordPressSite::TYPE_FACEBOOK_PAGE,
                'name' => 'Facebook Noticias',
                'facebook_page_id' => '123456789',
                'facebook_api_version' => 'v24.0',
                'active' => '1',
            ])
            ->assertSessionHasErrors('facebook_access_token');

        $this->assertSame(WordPressSite::TYPE_WORDPRESS, $profile->fresh()->type);
    }

    public function test_facebook_uploads_the_generated_image_and_keeps_the_article_link_in_the_message(): void
    {
        Storage::fake('local');
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'category' => 'News & media website',
            ]),
            'graph.facebook.com/v24.0/123456789/photos' => Http::response([
                'id' => 'photo-456',
            ], 200),
            'graph.facebook.com/v24.0/123456789/feed' => Http::response([
                'id' => '123456789_987654321',
            ], 200),
            'graph.facebook.com/v24.0/123456789_987654321*' => Http::response([
                'id' => '123456789_987654321',
                'permalink_url' => 'https://www.facebook.com/NoticiasDemo/posts/987654321',
            ], 200),
        ]);

        $user = User::factory()->create();
        $company = $this->company($user, 'Cancún News');
        $profile = $this->facebookProfile($user, $company);
        $article = $this->article($user);
        $this->publishedWordPressPublication($user, $article, $company, 'https://cancunews.test/titulo-para-facebook');
        $image = AiImage::query()->create([
            'ai_article_id' => $article->id,
            'type' => AiImage::TYPE_MAIN,
            'prompt' => 'Imagen de prueba',
            'status' => AiImage::STATUS_GENERATED,
            'file_path' => 'ai-images/principal.png',
            'mime_type' => 'image/png',
        ]);
        Storage::disk('local')->put($image->file_path, 'contenido-de-imagen');

        $this->actingAs($user)
            ->post(route('admin.publications.publish', $article), ['site_ids' => [$profile->id]])
            ->assertRedirect(route('admin.ai-articles.show', $article));

        $this->assertDatabaseHas('publications', [
            'status' => Publication::STATUS_PUBLISHED,
            'remote_post_key' => '123456789_987654321',
            'remote_url' => 'https://www.facebook.com/NoticiasDemo/posts/987654321',
            'last_action' => 'publish_facebook_photo_post',
        ]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789/photos'
            && $request->hasFile('source', 'contenido-de-imagen', 'principal.png'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789/feed'
            && ! isset($request['link'])
            && str_contains((string) $request['message'], 'https://cancunews.test/titulo-para-facebook')
            && $request['attached_media[0]'] === json_encode(['media_fbid' => 'photo-456'], JSON_THROW_ON_ERROR));
    }

    public function test_facebook_publishes_an_original_video_without_requiring_an_article_link(): void
    {
        Storage::fake('local');
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'category' => 'News & media website',
            ]),
            'graph.facebook.com/v24.0/123456789/videos' => Http::response(['id' => 'video-456']),
            'graph.facebook.com/v24.0/video-456*' => Http::response([
                'id' => 'video-456',
                'permalink_url' => 'https://www.facebook.com/NoticiasDemo/videos/video-456',
            ]),
        ]);
        $user = User::factory()->create();
        $profile = $this->facebookProfile($user, $this->company($user, 'Cancún News'));
        $article = $this->article($user);
        $video = $article->images()->create([
            'type' => AiImage::TYPE_VIDEO,
            'prompt' => 'Video original',
            'status' => AiImage::STATUS_GENERATED,
            'file_path' => 'ai-images/video-original.mp4',
            'mime_type' => 'video/mp4',
        ]);
        Storage::disk('local')->put($video->file_path, 'contenido-de-video');

        $publication = app(\App\Services\PublicationService::class)->publishNow($profile, $article);

        $this->assertSame(Publication::STATUS_PUBLISHED, $publication->status);
        $this->assertSame('publish_facebook_video', $publication->last_action);
        $this->assertSame('video-456', $publication->remote_post_key);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789/videos');
    }

    public function test_facebook_publishes_every_available_article_image_in_one_post(): void
    {
        Storage::fake('local');
        $photoCount = 0;
        Http::fake(function (Request $request) use (&$photoCount) {
            if (str_contains($request->url(), '/me?')) {
                return Http::response(['id' => '123456789', 'name' => 'Noticias Demo', 'category' => 'News']);
            }
            if (str_ends_with($request->url(), '/photos')) {
                $photoCount++;

                return Http::response(['id' => 'photo-'.$photoCount]);
            }
            if (str_ends_with($request->url(), '/feed')) {
                return Http::response(['id' => '123456789_987654321']);
            }
            if (str_contains($request->url(), '123456789_987654321')) {
                return Http::response(['permalink_url' => 'https://facebook.test/post']);
            }

            return Http::response([], 404);
        });

        $user = User::factory()->create();
        $company = $this->company($user, 'Cancún News');
        $profile = $this->facebookProfile($user, $company);
        $article = $this->article($user);
        $this->publishedWordPressPublication($user, $article, $company, 'https://cancunews.test/nota');
        $main = $article->images()->create([
            'type' => AiImage::TYPE_MAIN,
            'prompt' => 'Principal',
            'status' => AiImage::STATUS_GENERATED,
            'file_path' => 'ai-images/principal.jpg',
            'mime_type' => 'image/jpeg',
        ]);
        $second = $article->images()->create([
            'type' => AiImage::TYPE_VARIANT,
            'prompt' => 'Segunda',
            'status' => AiImage::STATUS_GENERATED,
            'file_path' => 'ai-images/segunda.jpg',
            'mime_type' => 'image/jpeg',
        ]);
        Storage::disk('local')->put($main->file_path, 'principal');
        Storage::disk('local')->put($second->file_path, 'segunda');

        $this->actingAs($user)
            ->post(route('admin.publications.publish', $article), ['site_ids' => [$profile->id]])
            ->assertRedirect(route('admin.ai-articles.show', $article));

        $this->assertSame(2, $photoCount);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/feed')
            && $request['attached_media[0]'] === json_encode(['media_fbid' => 'photo-1'], JSON_THROW_ON_ERROR)
            && $request['attached_media[1]'] === json_encode(['media_fbid' => 'photo-2'], JSON_THROW_ON_ERROR));
    }

    public function test_facebook_falls_back_to_a_link_post_when_the_article_has_no_local_image(): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'category' => 'News & media website',
            ]),
            'graph.facebook.com/v24.0/123456789/feed' => Http::response([
                'id' => '123456789_987654321',
            ], 200),
            'graph.facebook.com/v24.0/123456789_987654321*' => Http::response([
                'id' => '123456789_987654321',
                'permalink_url' => 'https://www.facebook.com/NoticiasDemo/posts/987654321',
            ], 200),
        ]);

        $user = User::factory()->create();
        $company = $this->company($user, 'Cancún News');
        $profile = $this->facebookProfile($user, $company);
        $article = $this->article($user);
        $this->publishedWordPressPublication($user, $article, $company, 'https://cancunews.test/titulo-para-facebook');

        $this->actingAs($user)
            ->post(route('admin.publications.publish', $article), ['site_ids' => [$profile->id]])
            ->assertRedirect(route('admin.ai-articles.show', $article));

        $this->assertDatabaseHas('publications', [
            'status' => Publication::STATUS_PUBLISHED,
            'last_action' => 'publish_facebook_link_post',
        ]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789/feed'
            && $request['link'] === 'https://cancunews.test/titulo-para-facebook'
            && ! isset($request['attached_media[0]']));
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789/photos');
    }

    public function test_facebook_uses_the_configured_page_id_when_meta_cannot_read_the_permalink(): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'category' => 'News & media website',
            ]),
            'graph.facebook.com/v24.0/123456789/feed' => Http::response([
                'id' => '123456789_987654321',
            ]),
            'graph.facebook.com/v24.0/123456789_987654321*' => Http::response([
                'error' => ['message' => 'Missing pages_read_engagement'],
            ], 400),
        ]);
        $user = User::factory()->create();
        $company = $this->company($user, 'Cancún News');
        $profile = $this->facebookProfile($user, $company);
        $article = $this->article($user);
        $this->publishedWordPressPublication($user, $article, $company, 'https://cancunews.test/nota');

        $publication = app(\App\Services\PublicationService::class)->publishNow($profile, $article);

        $this->assertSame(
            'https://www.facebook.com/123456789/posts/987654321',
            $publication->remote_url,
        );
    }

    public function test_facebook_publishes_directly_when_its_company_has_no_wordpress_profile(): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'category' => 'News & media website',
            ]),
            'graph.facebook.com/v24.0/123456789/feed' => Http::response([
                'id' => '123456789_987654321',
            ]),
            'graph.facebook.com/v24.0/123456789_987654321*' => Http::response([
                'permalink_url' => 'https://www.facebook.com/NoticiasDemo/posts/987654321',
            ]),
        ]);

        $user = User::factory()->create();
        $profile = $this->facebookProfile($user, $this->company($user, 'Cancún News'));
        $article = $this->article($user);

        $this->actingAs($user)
            ->post(route('admin.publications.publish', $article))
            ->assertRedirect(route('admin.ai-articles.show', $article));

        $this->assertDatabaseHas('publications', [
            'wordpress_site_id' => $profile->id,
            'status' => Publication::STATUS_PUBLISHED,
            'last_action' => 'publish_facebook_text_post',
        ]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789/feed'
            && ! isset($request['link'])
            && str_contains((string) $request['message'], 'Contenido completo del artículo generado.'));
    }

    public function test_facebook_publishes_uploaded_images_directly_when_its_company_has_no_wordpress_profile(): void
    {
        Storage::fake('local');
        Http::fake([
            'graph.facebook.com/v24.0/me*' => Http::response([
                'id' => '123456789',
                'name' => 'Noticias Demo',
                'category' => 'News & media website',
            ]),
            'graph.facebook.com/v24.0/123456789/photos' => Http::response(['id' => 'photo-456']),
            'graph.facebook.com/v24.0/123456789/feed' => Http::response(['id' => '123456789_987654321']),
            'graph.facebook.com/v24.0/123456789_987654321*' => Http::response([
                'permalink_url' => 'https://www.facebook.com/NoticiasDemo/posts/987654321',
            ]),
        ]);

        $user = User::factory()->create();
        $profile = $this->facebookProfile($user, $this->company($user, 'Yucatán Noticias'));
        $article = $this->article($user);
        $image = $article->images()->create([
            'type' => AiImage::TYPE_MAIN,
            'prompt' => 'Imagen directa de prueba',
            'status' => AiImage::STATUS_GENERATED,
            'file_path' => 'manual-images/nota.jpg',
            'mime_type' => 'image/jpeg',
        ]);
        Storage::disk('local')->put($image->file_path, 'imagen directa');

        $publication = app(\App\Services\PublicationService::class)->publishNow($profile, $article);

        $this->assertSame(Publication::STATUS_PUBLISHED, $publication->status);
        $this->assertSame('publish_facebook_photo_post', $publication->last_action);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789/feed'
            && ! isset($request['link'])
            && $request['attached_media[0]'] === json_encode(['media_fbid' => 'photo-456'], JSON_THROW_ON_ERROR));
    }

    private function facebookProfile(User $user, ?Company $company = null): WordPressSite
    {
        return $user->wordpressSites()->create([
            'company_id' => $company?->id,
            'type' => WordPressSite::TYPE_FACEBOOK_PAGE,
            'name' => 'Facebook Noticias',
            'facebook_page_id' => '123456789',
            'facebook_access_token' => 'page-token-secret',
            'facebook_api_version' => 'v24.0',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]);
    }

    private function publishedWordPressPublication(
        User $user,
        AiArticle $article,
        Company $company,
        string $url,
        mixed $publishedAt = null,
    ): Publication
    {
        $site = $user->wordpressSites()->create([
            'company_id' => $company->id,
            'type' => WordPressSite::TYPE_WORDPRESS,
            'name' => 'WordPress Noticias',
            'rest_api_url' => 'https://noticias.test',
            'username' => 'editor',
            'application_password' => 'application-password',
            'status' => WordPressSite::STATUS_ACTIVE,
            'active' => true,
        ]);

        return Publication::query()->create([
            'user_id' => $user->id,
            'wordpress_site_id' => $site->id,
            'ai_article_id' => $article->id,
            'status' => Publication::STATUS_PUBLISHED,
            'remote_post_id' => 123,
            'remote_url' => $url,
            'published_at' => $publishedAt ?: now(),
        ]);
    }

    private function company(User $user, string $name): Company
    {
        return Company::query()->create([
            'user_id' => $user->id,
            'name' => $name,
            'active' => true,
        ]);
    }

    private function article(User $user): AiArticle
    {
        return $user->aiArticles()->create([
            'title' => 'Título para Facebook',
            'content' => '<p>Contenido completo del artículo generado.</p>',
            'excerpt' => 'Resumen del artículo para la publicación.',
            'tags' => ['Política'],
            'slug' => 'titulo-para-facebook',
            'status' => AiArticle::STATUS_DRAFT,
        ]);
    }
}
