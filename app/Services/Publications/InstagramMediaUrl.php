<?php

namespace App\Services\Publications;

use App\Models\AiImage;
use DateTimeInterface;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class InstagramMediaUrl
{
    public function __construct(
        private readonly InstagramImageTransformer $images,
    ) {}

    public function temporary(AiImage $image, DateTimeInterface $expiration): string
    {
        $expires = $expiration->getTimestamp();

        // Meta fetches this address from its own servers. Serve a pre-rendered,
        // public JPEG instead of asking that crawler to wait for Laravel to
        // transform an image through a signed route on every retry.
        $path = "instagram-media/{$image->id}.jpg";
        $jpeg = $this->images->jpeg($image);

        if (Storage::disk('public')->put($path, $jpeg)) {
            return Storage::disk('public')->url($path).'?v='.$expires;
        }

        // Keep the signed endpoint as a safe fallback for installations where
        // public storage is unavailable.
        $path = route('publication-media.show', [
            'aiImage' => $image->id,
            'expires' => $expires,
            'token' => $this->token($image->id, $expires),
        ], absolute: false);

        return rtrim((string) config('app.url'), '/').$path;
    }

    public function isValid(AiImage $image, string $expires, string $token): bool
    {
        if (! ctype_digit($expires) || (int) $expires < now()->timestamp) {
            return false;
        }

        return hash_equals($this->token($image->id, (int) $expires), $token);
    }

    private function token(int $imageId, int $expires): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new RuntimeException('APP_KEY debe estar configurada para publicar imágenes en Instagram.');
        }

        return hash_hmac('sha256', "instagram-media|{$imageId}|{$expires}", $key);
    }
}
