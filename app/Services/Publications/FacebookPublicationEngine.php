<?php

namespace App\Services\Publications;

use App\Models\AiArticle;
use App\Models\AiImage;
use App\Models\Publication;
use App\Models\WordPressSite;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class FacebookPublicationEngine
{
    public function __construct(
        private readonly FacebookPageClient $client,
        private readonly CompanyArticleUrlResolver $articleUrls,
    ) {}

    public function publishNow(WordPressSite $profile, AiArticle $article, ?AiImage $image = null): Publication
    {
        $publication = Publication::query()
            ->where('wordpress_site_id', $profile->id)
            ->where('ai_article_id', $article->id)
            ->where('status', '!=', Publication::STATUS_DELETED)
            ->latest('id')
            ->first();
        $link = $this->articleUrls->resolve($profile, $article);
        $message = $this->message($article, $link);
        $images = $this->imagesForPublication($article, $image);
        $videos = $this->videosForPublication($article, $image);
        $hasLocalImage = $images->isNotEmpty();
        $hasVideo = $videos->isNotEmpty();
        $hasCompanyWordPress = $this->articleUrls->hasActiveWordPressProfile($profile);
        $payload = [
            'platform' => WordPressSite::TYPE_FACEBOOK_PAGE,
            'message' => $message,
            'article_url' => $link,
            'publication_type' => $hasVideo ? 'video' : ($hasLocalImage ? 'photo' : ($link ? 'link' : 'text')),
        ];

        if (! $publication) {
            $publication = Publication::query()->create([
                'user_id' => $article->user_id ?: $profile->user_id,
                'wordpress_site_id' => $profile->id,
                'ai_article_id' => $article->id,
                'ai_image_id' => $hasVideo ? $videos->first()?->id : $images->first()?->id,
                'status' => Publication::STATUS_DRAFT,
                'last_action' => 'prepared_facebook',
                'request_payload' => $payload,
            ]);
        } else {
            $publication->update([
                'ai_image_id' => $hasVideo ? $videos->first()?->id : $images->first()?->id,
                'request_payload' => $payload,
                'error_message' => null,
            ]);
        }

        if (blank($link) && $hasCompanyWordPress && ! $hasVideo) {
            $publication->update([
                'status' => Publication::STATUS_FAILED,
                'last_action' => 'publish_facebook_failed',
                'error_message' => 'Primero publica el artículo en WordPress. Facebook necesita la URL pública del artículo para crear un post con enlace.',
            ]);

            return $publication->fresh();
        }

        try {
            if ($hasVideo) {
                $video = $videos->first();
                $response = $this->client->uploadVideo(
                    $profile,
                    $video->file_path,
                    basename($video->file_path),
                    $video->mime_type ?: Storage::disk('local')->mimeType($video->file_path) ?: 'video/mp4',
                    $message,
                );
                $remoteKey = (string) $response->json('id');

                if ($remoteKey === '') {
                    throw new RuntimeException('Facebook no devolvió el identificador del video subido.');
                }

                $remoteUrl = $this->postUrl($profile, $remoteKey);
                try {
                    $remoteUrl = $this->client->publicationUrl($profile, $remoteKey) ?: $remoteUrl;
                } catch (Throwable) {
                    // El video ya fue recibido; la consulta de permalink puede tardar durante el procesamiento.
                }

                $publication->update([
                    'remote_post_key' => $remoteKey,
                    'remote_url' => $remoteUrl,
                    'status' => Publication::STATUS_PUBLISHED,
                    'last_action' => 'publish_facebook_video',
                    'full_response' => ['video' => $response->json()],
                    'published_at' => now(),
                    'error_message' => null,
                ]);

                return $publication->fresh();
            }

            $photoResponses = [];
            $photoIds = [];

            foreach ($images as $uploadedImage) {
                $photoResponse = $this->client->uploadPhoto(
                    $profile,
                    Storage::disk('local')->get($uploadedImage->file_path),
                    basename($uploadedImage->file_path),
                    $uploadedImage->mime_type ?: Storage::disk('local')->mimeType($uploadedImage->file_path) ?: 'image/jpeg',
                );
                $photoId = (string) $photoResponse->json('id');

                if ($photoId === '') {
                    throw new RuntimeException('Facebook no devolvió el identificador de la imagen subida.');
                }

                $photoIds[] = $photoId;
                $photoResponses[] = $photoResponse->json();
            }

            // A photo post makes the image independent from Facebook's Open Graph
            // scraper. The article URL remains visible and clickable in the message.
            $response = $this->client->publishPost(
                $profile,
                $message,
                $hasLocalImage ? null : $link,
                $photoIds,
            );
            $remoteKey = (string) $response->json('id');
            $remoteUrl = $this->postUrl($profile, $remoteKey);

            try {
                $remoteUrl = $this->client->publicationUrl($profile, $remoteKey) ?: $remoteUrl;
            } catch (Throwable) {
                // La publicación ya existe; una consulta de permalink no debe marcarla como fallida.
            }

            $publication->update([
                'remote_post_key' => $remoteKey,
                'remote_url' => $remoteUrl,
                'status' => Publication::STATUS_PUBLISHED,
                'last_action' => $hasLocalImage
                    ? 'publish_facebook_photo_post'
                    : ($link ? 'publish_facebook_link_post' : 'publish_facebook_text_post'),
                'full_response' => [
                    'photos' => $photoResponses,
                    'post' => $response->json(),
                ],
                'published_at' => now(),
                'error_message' => null,
            ]);

            return $publication->fresh();
        } catch (Throwable $exception) {
            $response = $exception instanceof RequestException ? ($exception->response?->json() ?: []) : [];
            $message = data_get($response, 'error.message')
                ?: $exception->getMessage()
                ?: 'Facebook rechazó la publicación.';

            $publication->update([
                'status' => Publication::STATUS_FAILED,
                'last_action' => 'publish_facebook_failed',
                'full_response' => $response,
                'error_message' => $message,
            ]);

            return $publication->fresh();
        }
    }

    private function message(AiArticle $article, ?string $link): string
    {
        $content = $this->plainText((string) $article->content);
        $body = $link
            ? trim((string) ($article->excerpt ?: $content))
            : $content;
        $bodyLimit = $link ? 1800 : 5000;
        $tags = collect($article->tags ?: [])
            ->map(fn (mixed $tag) => '#'.preg_replace('/[^\pL\pN_]+/u', '', str_replace(' ', '', (string) $tag)))
            ->filter(fn (string $tag) => mb_strlen($tag) > 1)
            ->take(5)
            ->implode(' ');

        return collect([
            trim((string) $article->title),
            str($body)->limit($bodyLimit, '…')->toString(),
            $link,
            $tags,
        ])->filter()->implode("\n\n");
    }

    private function postUrl(WordPressSite $profile, string $remoteKey): ?string
    {
        if ($remoteKey === '' || blank($profile->facebook_page_id)) {
            return null;
        }

        $postId = str_contains($remoteKey, '_')
            ? str($remoteKey)->afterLast('_')->toString()
            : $remoteKey;

        return 'https://www.facebook.com/'.trim((string) $profile->facebook_page_id).'/posts/'.$postId;
    }

    /** @return Collection<int, AiImage> */
    private function imagesForPublication(AiArticle $article, ?AiImage $fallback): Collection
    {
        $isSocialTemplate = $fallback?->isSocialTemplate();
        $images = $isSocialTemplate
            ? collect([$fallback])
            : ($article->relationLoaded('images')
            ? $article->images
            : $article->images()->where('status', AiImage::STATUS_GENERATED)->get());

        return collect($images)
            ->when(! $isSocialTemplate && $fallback && ! $images->contains('id', $fallback->id), fn ($collection) => $collection->prepend($fallback))
            ->filter(fn (AiImage $candidate): bool => $candidate->status === AiImage::STATUS_GENERATED
                && ($isSocialTemplate || ! $candidate->isSocialTemplate())
                && filled($candidate->file_path)
                && $candidate->type !== AiImage::TYPE_VIDEO
                && ! str_starts_with((string) $candidate->mime_type, 'video/')
                && Storage::disk('local')->exists($candidate->file_path))
            ->sortBy(fn (AiImage $candidate): int => $candidate->type === AiImage::TYPE_MAIN ? 0 : 1)
            ->take(10)
            ->values();
    }

    /** @return Collection<int, AiImage> */
    private function videosForPublication(AiArticle $article, ?AiImage $fallback): Collection
    {
        $media = $article->relationLoaded('images')
            ? $article->images
            : $article->images()->where('status', AiImage::STATUS_GENERATED)->get();

        return collect($media)
            ->when($fallback && ! $media->contains('id', $fallback->id), fn ($collection) => $collection->prepend($fallback))
            ->filter(fn (AiImage $candidate): bool => $candidate->status === AiImage::STATUS_GENERATED
                && filled($candidate->file_path)
                && str_starts_with((string) $candidate->mime_type, 'video/')
                && Storage::disk('local')->exists($candidate->file_path))
            ->take(1)
            ->values();
    }

    private function plainText(string $html): string
    {
        $withBreaks = preg_replace('/<(br\s*\/?|\/p|\/h[1-6]|\/li)>/i', "\n", $html) ?: $html;
        $text = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text) ?: $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?: $text);
    }
}
