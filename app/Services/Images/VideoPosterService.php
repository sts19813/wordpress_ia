<?php

namespace App\Services\Images;

use App\Models\AiArticle;
use App\Models\AiImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class VideoPosterService
{
    /**
     * Creates a lightweight local cover only when a video has no accompanying
     * image. This gives WordPress a featured image without spending AI tokens.
     */
    public function ensureFor(AiArticle $article): ?AiImage
    {
        $media = $article->relationLoaded('images')
            ? $article->images
            : $article->images()->get();
        $video = $media->first(fn (AiImage $item): bool => $this->isVideo($item));

        if (! $video || $media->contains(fn (AiImage $item): bool => ! $this->isVideo($item)
            && $item->status === AiImage::STATUS_GENERATED
            && filled($item->file_path)
            && Storage::disk('local')->exists($item->file_path))) {
            return null;
        }

        $existing = $article->images()
            ->where('model', 'video_poster')
            ->where('status', AiImage::STATUS_GENERATED)
            ->first();

        if ($existing && filled($existing->file_path) && Storage::disk('local')->exists($existing->file_path)) {
            return $existing;
        }

        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagejpeg')) {
            return null;
        }

        $path = "ai-images/{$article->id}/video-poster.jpg";
        Storage::disk('local')->put($path, $this->render((string) $article->title));

        return $article->images()->updateOrCreate(
            ['model' => 'video_poster', 'source_context->video_image_id' => $video->id],
            [
                'type' => AiImage::TYPE_MAIN,
                'title' => 'Portada del video',
                'prompt' => 'Portada local creada para acompañar un video original en WordPress.',
                'cost' => 0,
                'duration_ms' => 0,
                'resolution' => '1200x675',
                'quality' => 'local',
                'status' => AiImage::STATUS_GENERATED,
                'file_path' => $path,
                'mime_type' => 'image/jpeg',
                'source_context' => [
                    'origin' => 'video_poster',
                    'video_image_id' => $video->id,
                ],
            ],
        );
    }

    private function isVideo(AiImage $image): bool
    {
        return $image->type === AiImage::TYPE_VIDEO
            || str_starts_with((string) $image->mime_type, 'video/');
    }

    private function render(string $title): string
    {
        $width = 1200;
        $height = 675;
        $canvas = imagecreatetruecolor($width, $height);
        $dark = imagecolorallocate($canvas, 12, 33, 67);
        $blue = imagecolorallocate($canvas, 35, 105, 192);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        $muted = imagecolorallocate($canvas, 210, 224, 241);

        imagefill($canvas, 0, 0, $dark);
        imagefilledrectangle($canvas, 0, 0, $width, 22, $blue);
        imagefilledellipse($canvas, 600, 295, 168, 168, $blue);
        imagefilledpolygon($canvas, [575, 245, 575, 345, 665, 295], 3, $white);
        imagestring($canvas, 5, 66, 500, 'VIDEO', $white);
        imagestring($canvas, 3, 66, 535, 'Pulso Sur', $muted);

        $lines = str_split(Str::limit(Str::ascii(trim($title)), 96, ''), 42);
        foreach (array_slice($lines, 0, 2) as $index => $line) {
            imagestring($canvas, 5, 66, 70 + ($index * 32), $line, $white);
        }

        ob_start();
        imagejpeg($canvas, null, 88);

        return (string) ob_get_clean();
    }
}
