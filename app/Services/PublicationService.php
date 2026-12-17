<?php

namespace App\Services;

use App\Models\AiArticle;
use App\Models\AiImage;
use App\Models\Publication;
use App\Models\WordPressSite;
use App\Services\Images\VideoPosterService;
use App\Services\Publications\FacebookPageClient;
use App\Services\Publications\FacebookPublicationEngine;
use App\Services\Publications\InstagramClient;
use App\Services\Publications\InstagramPublicationEngine;
use App\Services\Publications\PublicationEngine;
use App\Services\Publications\WordPressRestClient;
use App\Services\Publications\XClient;
use App\Services\Publications\XPublicationEngine;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PublicationService
{
    public function __construct(
        private readonly PublicationEngine $engine,
        private readonly WordPressRestClient $client,
        private readonly FacebookPublicationEngine $facebook,
        private readonly FacebookPageClient $facebookClient,
        private readonly InstagramPublicationEngine $instagram,
        private readonly InstagramClient $instagramClient,
        private readonly XPublicationEngine $x,
        private readonly XClient $xClient,
        private readonly VideoPosterService $videoPosters,
    ) {}

    public function createPublication(WordPressSite $site, AiArticle $article, ?AiImage $image = null): Publication
    {
        return $this->engine->createPublication($site, $article, $image);
    }

    public function uploadImage(Publication $publication, string $contents, string $filename, string $mimeType = 'image/jpeg'): Publication
    {
        return $this->engine->uploadImage($publication, $contents, $filename, $mimeType);
    }

    /** @param iterable<int, AiImage> $images */
    public function uploadImages(Publication $publication, iterable $images, bool $firstImageIsFeatured = true): Publication
    {
        return $this->engine->uploadImages($publication, $images, $firstImageIsFeatured);
    }

    /** @param iterable<int, AiImage> $videos */
    public function uploadVideos(Publication $publication, iterable $videos): Publication
    {
        return $this->engine->uploadVideos($publication, $videos);
    }

    public function createCategory(WordPressSite $site, string $name): array
    {
        return $this->engine->createCategory($site, $name);
    }

    public function createTag(WordPressSite $site, string $name): array
    {
        return $this->engine->createTag($site, $name);
    }

    public function createArticle(Publication $publication, string $status = 'draft'): Publication
    {
        return $this->engine->createArticle($publication, $status);
    }

    public function updateArticle(Publication $publication, array $overrides = []): Publication
    {
        return $this->engine->updateArticle($publication, $overrides);
    }

    public function schedulePublication(Publication $publication, string $scheduledAt): Publication
    {
        return $this->engine->schedulePublication($publication, $scheduledAt);
    }

    public function deletePublication(Publication $publication, bool $force = false): Publication
    {
        return $this->engine->deletePublication($publication, $force);
    }

    public function testConnection(WordPressSite $site): array
    {
        if ($site->isFacebookPage()) {
            $connection = $this->facebookClient->testConnection($site);
            $response = $connection['response'];

            return [
                'id' => $response->json('id'),
                'name' => $response->json('name'),
                'link' => $response->json('link'),
                'roles' => [],
                'facebook_page_id' => $connection['page_id'],
                'facebook_access_token' => $connection['access_token'],
            ];
        }

        if ($site->isInstagram()) {
            $response = $this->instagramClient->testConnection($site);

            return [
                'id' => $response->json('id'),
                'name' => $response->json('username'),
                'roles' => [],
                'instagram_account_id' => (string) $response->json('id'),
            ];
        }

        if ($site->isX()) {
            $response = $this->xClient->testConnection($site);

            return [
                'id' => $response->json('data.id'),
                'name' => $response->json('data.name'),
                'roles' => [],
                'x_user_id' => (string) $response->json('data.id'),
                'x_username' => (string) $response->json('data.username'),
            ];
        }

        $response = $this->client->testConnection($site);

        return [
            'id' => $response->json('id'),
            'name' => $response->json('name'),
            'roles' => $response->json('roles', []),
        ];
    }

    public function publishNow(WordPressSite $site, AiArticle $article, ?AiImage $image = null): Publication
    {
        if ($image?->isSocialTemplate() && (! $site->isSocial()
            || data_get($image->source_context, 'template.company_id') !== $site->company_id
            || $image->ai_article_id !== $article->id)) {
            $image = $article->mainImage();
        }

        if ($site->isFacebookPage()) {
            return $this->facebook->publishNow($site, $article, $image);
        }

        if ($site->isInstagram()) {
            return $this->instagram->publishNow($site, $article, $image);
        }

        if ($site->isX()) {
            return $this->x->publishNow($site, $article, $image);
        }

        $this->videoPosters->ensureFor($article);

        $publication = Publication::query()
            ->where('wordpress_site_id', $site->id)
            ->where('ai_article_id', $article->id)
            ->where('status', '!=', Publication::STATUS_DELETED)
            ->latest('id')
            ->first();

        if (! $publication) {
            $publication = $this->createPublication($site, $article, $image);
        } else {
            $publication->update(['ai_image_id' => $image?->id]);
        }

        $publication->load(['wordpressSite', 'aiArticle.images']);
        $this->engine->refreshPayload($publication);

        $images = $publication->aiArticle->images
            ->filter(fn (AiImage $candidate): bool => $candidate->status === AiImage::STATUS_GENERATED
                && ! $candidate->isSocialTemplate()
                && filled($candidate->file_path)
                && $candidate->type !== AiImage::TYPE_VIDEO
                && ! str_starts_with((string) $candidate->mime_type, 'video/')
                && Storage::disk('local')->exists($candidate->file_path))
            ->sortBy(fn (AiImage $candidate): int => $candidate->type === AiImage::TYPE_MAIN ? 0 : 1)
            ->values();
        $videos = $publication->aiArticle->images
            ->filter(fn (AiImage $candidate): bool => $candidate->status === AiImage::STATUS_GENERATED
                && filled($candidate->file_path)
                && ($candidate->type === AiImage::TYPE_VIDEO || str_starts_with((string) $candidate->mime_type, 'video/'))
                && Storage::disk('local')->exists($candidate->file_path))
            ->values();
        $image ??= $images->first();

        $hasGallery = str_contains((string) data_get($publication->request_payload, 'content', ''), '<!-- pulsosur-gallery:start -->');
        $hasVideos = str_contains((string) data_get($publication->request_payload, 'content', ''), '<!-- pulsosur-videos:start -->');
        $needsFeaturedImage = ! $publication->remote_featured_media_id;
        $galleryImages = $needsFeaturedImage ? $images : $images->skip(1)->values();

        if ($galleryImages->isNotEmpty() && ($needsFeaturedImage || (! $hasGallery && $galleryImages->isNotEmpty()))) {
            try {
                $publication = $this->uploadImages($publication, $galleryImages, $needsFeaturedImage);
            } catch (Throwable) {
                // A missing media permission should not prevent publishing the text.
            }
        }

        if ($videos->isNotEmpty() && ! $hasVideos) {
            try {
                $publication = $this->uploadVideos($publication, $videos);
            } catch (Throwable) {
                // A host that blocks video uploads can still receive the article and its featured image.
            }
        }

        try {
            return $publication->remote_post_id
                ? $this->updateArticle($publication, ['status' => 'publish'])
                : $this->createArticle($publication, 'publish');
        } catch (Throwable $exception) {
            $response = $exception instanceof RequestException ? ($exception->response?->json() ?: []) : [];
            $message = is_string($response['message'] ?? null)
                ? $response['message']
                : 'No se pudo conectar con WordPress. Revisa el dominio, el usuario y la contraseña de aplicación.';

            return $this->engine->recordFailure($publication, $message, $response);
        }
    }
}
