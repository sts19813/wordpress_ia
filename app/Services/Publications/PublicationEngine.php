<?php

namespace App\Services\Publications;

use App\Models\AiArticle;
use App\Models\AiImage;
use App\Models\Publication;
use App\Models\WordPressSite;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PublicationEngine
{
    public function __construct(
        private readonly WordPressRestClient $client,
    ) {}

    public function createPublication(WordPressSite $site, AiArticle $article, ?AiImage $image = null): Publication
    {
        return Publication::query()->create([
            'user_id' => $article->user_id ?: $site->user_id,
            'wordpress_site_id' => $site->id,
            'ai_article_id' => $article->id,
            'ai_image_id' => $image?->id,
            'status' => Publication::STATUS_DRAFT,
            'last_action' => 'prepared',
            'request_payload' => $this->postPayload($article),
        ]);
    }

    public function uploadImage(Publication $publication, string $contents, string $filename, string $mimeType = 'image/jpeg'): Publication
    {
        $response = $this->client->uploadMedia($publication->wordpressSite, $contents, $filename, $mimeType);

        return $this->recordResponse($publication, 'upload_image', $response, [
            'remote_featured_media_id' => $response->json('id'),
        ]);
    }

    /**
     * Uploads every local article image. The first one remains the featured
     * image and the rest are appended as a gallery in the WordPress content.
     *
     * @param iterable<int, AiImage> $images
     */
    public function uploadImages(Publication $publication, iterable $images, bool $firstImageIsFeatured = true): Publication
    {
        $uploads = [];

        foreach ($images as $image) {
            if (! $image->file_path || ! Storage::disk('local')->exists($image->file_path)) {
                continue;
            }

            $response = $this->client->uploadMedia(
                $publication->wordpressSite,
                Storage::disk('local')->get($image->file_path),
                basename($image->file_path),
                $image->mime_type ?: Storage::disk('local')->mimeType($image->file_path) ?: 'image/jpeg',
            );
            $uploads[] = [
                'id' => (int) $response->json('id'),
                'url' => (string) $response->json('source_url'),
                'title' => (string) ($image->title ?: 'Imagen de la publicación'),
                'response' => $response->json(),
            ];
        }

        if ($uploads === []) {
            return $publication;
        }

        $payload = $publication->request_payload ?: $this->postPayload($publication->aiArticle);
        $payload['content'] = $this->contentWithGallery(
            (string) ($payload['content'] ?? ''),
            $uploads,
            $firstImageIsFeatured,
        );
        $publication->update([
            'remote_featured_media_id' => $publication->remote_featured_media_id
                ?: ($firstImageIsFeatured ? $uploads[0]['id'] : null),
            'request_payload' => $payload,
            'last_action' => 'upload_images',
            'full_response' => ['media' => $uploads],
        ]);

        return $publication->fresh();
    }

    /**
     * Uploads original videos to WordPress and appends playable video blocks to
     * the article. The featured image remains an image, never a video file.
     *
     * @param iterable<int, AiImage> $videos
     */
    public function uploadVideos(Publication $publication, iterable $videos): Publication
    {
        $uploads = [];

        foreach ($videos as $video) {
            if (! $video->file_path || ! Storage::disk('local')->exists($video->file_path)) {
                continue;
            }

            $response = $this->client->uploadMedia(
                $publication->wordpressSite,
                Storage::disk('local')->get($video->file_path),
                basename($video->file_path),
                $video->mime_type ?: Storage::disk('local')->mimeType($video->file_path) ?: 'video/mp4',
            );
            $uploads[] = [
                'id' => (int) $response->json('id'),
                'url' => (string) $response->json('source_url'),
                'title' => (string) ($video->title ?: 'Video de la publicación'),
                'response' => $response->json(),
            ];
        }

        if ($uploads === []) {
            return $publication;
        }

        $payload = $publication->request_payload ?: $this->postPayload($publication->aiArticle);
        $payload['content'] = $this->contentWithVideos((string) ($payload['content'] ?? ''), $uploads);
        $publication->update([
            'request_payload' => $payload,
            'last_action' => 'upload_videos',
            'full_response' => ['videos' => $uploads],
        ]);

        return $publication->fresh();
    }

    public function createCategory(WordPressSite $site, string $name): array
    {
        return $this->client->post($site, '/wp-json/wp/v2/categories', [
            'name' => $name,
        ])->json();
    }

    public function createTag(WordPressSite $site, string $name): array
    {
        return $this->client->post($site, '/wp-json/wp/v2/tags', [
            'name' => $name,
        ])->json();
    }

    public function createArticle(Publication $publication, string $status = 'draft'): Publication
    {
        $payload = [
            ...($publication->request_payload ?: $this->postPayload($publication->aiArticle)),
            'status' => $status,
        ];

        $payload = [...$payload, ...$this->taxonomyPayload($publication->wordpressSite, $publication->aiArticle)];

        if ($publication->remote_featured_media_id) {
            $payload['featured_media'] = $publication->remote_featured_media_id;
        }

        $response = $this->client->post($publication->wordpressSite, '/wp-json/wp/v2/posts', $payload);

        return $this->recordResponse($publication, 'create_article', $response, [
            'remote_post_id' => $response->json('id'),
            'remote_url' => $response->json('link'),
            'status' => $this->localStatusFromRemote($response->json('status')),
            'published_at' => $response->json('status') === 'publish' ? now() : null,
            'error_message' => null,
            'request_payload' => $payload,
        ]);
    }

    public function updateArticle(Publication $publication, array $overrides = []): Publication
    {
        $payload = [
            ...($publication->request_payload ?: $this->postPayload($publication->aiArticle)),
            ...$overrides,
        ];

        $payload = [...$payload, ...$this->taxonomyPayload($publication->wordpressSite, $publication->aiArticle)];

        if ($publication->remote_featured_media_id) {
            $payload['featured_media'] = $publication->remote_featured_media_id;
        }

        $response = $this->client->put($publication->wordpressSite, "/wp-json/wp/v2/posts/{$publication->remote_post_id}", $payload);

        return $this->recordResponse($publication, 'update_article', $response, [
            'remote_url' => $response->json('link') ?: $publication->remote_url,
            'status' => $this->localStatusFromRemote($response->json('status')),
            'published_at' => $response->json('status') === 'publish' ? now() : $publication->published_at,
            'error_message' => null,
            'request_payload' => $payload,
        ]);
    }

    public function schedulePublication(Publication $publication, string $scheduledAt): Publication
    {
        $payload = [
            ...($publication->request_payload ?: $this->postPayload($publication->aiArticle)),
            'status' => 'future',
            'date' => $scheduledAt,
        ];

        $response = $publication->remote_post_id
            ? $this->client->put($publication->wordpressSite, "/wp-json/wp/v2/posts/{$publication->remote_post_id}", $payload)
            : $this->client->post($publication->wordpressSite, '/wp-json/wp/v2/posts', $payload);

        return $this->recordResponse($publication, 'schedule_publication', $response, [
            'remote_post_id' => $response->json('id') ?: $publication->remote_post_id,
            'remote_url' => $response->json('link') ?: $publication->remote_url,
            'status' => Publication::STATUS_SCHEDULED,
            'scheduled_at' => $scheduledAt,
            'request_payload' => $payload,
        ]);
    }

    public function deletePublication(Publication $publication, bool $force = false): Publication
    {
        $response = $this->client->delete(
            $publication->wordpressSite,
            "/wp-json/wp/v2/posts/{$publication->remote_post_id}?force=".($force ? 'true' : 'false'),
        );

        return $this->recordResponse($publication, 'delete_publication', $response, [
            'status' => Publication::STATUS_DELETED,
        ]);
    }

    public function refreshPayload(Publication $publication): Publication
    {
        $payload = $this->postPayload($publication->aiArticle);
        $existingContent = (string) data_get($publication->request_payload, 'content', '');

        foreach (['gallery', 'videos'] as $section) {
            if (preg_match("/<!-- pulsosur-{$section}:start -->(.*?)<!-- pulsosur-{$section}:end -->/s", $existingContent, $match)) {
                $payload['content'] = trim((string) $payload['content'])."\n<!-- pulsosur-{$section}:start -->{$match[1]}<!-- pulsosur-{$section}:end -->";
            }
        }

        $publication->update([
            'request_payload' => $payload,
            'error_message' => null,
        ]);

        return $publication;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function recordFailure(Publication $publication, string $message, array $response = []): Publication
    {
        $publication->update([
            'status' => Publication::STATUS_FAILED,
            'last_action' => 'publish_failed',
            'error_message' => $message,
            'full_response' => $response,
        ]);

        return $publication;
    }

    /**
     * @return array<string, mixed>
     */
    private function postPayload(AiArticle $article): array
    {
        return [
            'title' => $article->title,
            'content' => $article->content,
            'excerpt' => $article->excerpt,
            'slug' => $article->slug,
            'status' => 'draft',
        ];
    }

    /** @param array<int, array{id:int, url:string, title:string, response:array<string,mixed>}> $uploads */
    private function contentWithGallery(string $content, array $uploads, bool $firstImageIsFeatured): string
    {
        $content = preg_replace('/\s*<!-- pulsosur-gallery:start -->.*?<!-- pulsosur-gallery:end -->/s', '', $content) ?: $content;
        $additionalImages = $firstImageIsFeatured ? array_slice($uploads, 1) : $uploads;

        if ($additionalImages === []) {
            return $content;
        }

        $figures = collect($additionalImages)
            ->filter(fn (array $image): bool => $image['url'] !== '')
            ->map(fn (array $image): string => '<figure class="wp-block-image size-large"><img src="'
                .e($image['url']).'" alt="'.e($image['title']).'" /></figure>')
            ->implode("\n");

        return $figures === ''
            ? $content
            : trim($content)."\n<!-- pulsosur-gallery:start -->\n<div class=\"pulsosur-gallery\">\n{$figures}\n</div>\n<!-- pulsosur-gallery:end -->";
    }

    /** @param array<int, array{id:int, url:string, title:string, response:array<string,mixed>}> $uploads */
    private function contentWithVideos(string $content, array $uploads): string
    {
        $content = preg_replace('/\s*<!-- pulsosur-videos:start -->.*?<!-- pulsosur-videos:end -->/s', '', $content) ?: $content;
        $videos = collect($uploads)
            ->filter(fn (array $video): bool => $video['url'] !== '')
            ->map(fn (array $video): string => '<figure class="wp-block-video"><video controls src="'
                .e($video['url']).'"></video></figure>')
            ->implode("\n");

        return $videos === ''
            ? $content
            : trim($content)."\n<!-- pulsosur-videos:start -->\n{$videos}\n<!-- pulsosur-videos:end -->";
    }

    /**
     * WordPress needs numeric term IDs. Term synchronization is best-effort so a
     * taxonomy permission never prevents the article itself from being published.
     *
     * @return array<string, array<int, int>>
     */
    private function taxonomyPayload(WordPressSite $site, AiArticle $article): array
    {
        $payload = [];

        foreach (['categories' => $article->categories ?: [], 'tags' => $article->tags ?: []] as $taxonomy => $names) {
            try {
                $ids = $this->termIds($site, $taxonomy, $names);

                if ($ids !== []) {
                    $payload[$taxonomy] = $ids;
                }
            } catch (Throwable) {
                // The post can still be published when this user cannot manage terms.
            }
        }

        return $payload;
    }

    /**
     * @param  array<int, string>  $names
     * @return array<int, int>
     */
    private function termIds(WordPressSite $site, string $taxonomy, array $names): array
    {
        $ids = [];

        foreach (collect($names)->map(fn ($name) => trim((string) $name))->filter()->unique() as $name) {
            $found = collect($this->client->get($site, "/wp-json/wp/v2/{$taxonomy}", [
                'search' => $name,
                'per_page' => 100,
            ])->json())->first(fn ($term) => mb_strtolower((string) ($term['name'] ?? '')) === mb_strtolower($name));

            $id = $found['id'] ?? $this->client->post($site, "/wp-json/wp/v2/{$taxonomy}", ['name' => $name])->json('id');

            if ($id) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function recordResponse(Publication $publication, string $action, Response $response, array $updates = []): Publication
    {
        $publication->update([
            'last_action' => $action,
            'full_response' => $response->json(),
            ...$updates,
        ]);

        return $publication;
    }

    private function localStatusFromRemote(?string $status): string
    {
        return match ($status) {
            'publish' => Publication::STATUS_PUBLISHED,
            'future' => Publication::STATUS_SCHEDULED,
            'pending' => Publication::STATUS_PENDING,
            default => Publication::STATUS_DRAFT,
        };
    }
}
