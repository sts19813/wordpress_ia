<?php

namespace App\Services\Images;

use App\Models\AiArticle;
use App\Models\AiImage;
use App\Models\Company;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class SocialTemplateImageService
{
    private const WIDTH = 1080;

    private const HEIGHT = 1080;

    public function createForCompany(AiArticle $article, Company $company, string $text): ?AiImage
    {
        $source = $this->sourceImage($article);

        if (! $source) {
            return null;
        }

        $text = Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), 330, '…');
        $hash = hash('sha256', implode('|', [$source->id, $company->id, $text]));
        $existing = $article->images()
            ->where('model', 'social-template')
            ->get()
            ->first(fn (AiImage $image): bool => data_get($image->source_context, 'template.company_id') === $company->id
                && data_get($image->source_context, 'template.hash') === $hash
                && filled($image->file_path)
                && Storage::disk('local')->exists($image->file_path));

        if ($existing) {
            return $existing;
        }

        $binary = $this->render($source, $company, $text);
        $path = "ai-images/{$article->id}/social-template-{$company->id}-".substr($hash, 0, 16).'.jpg';
        Storage::disk('local')->put($path, $binary);

        return $article->images()->create([
            'type' => AiImage::TYPE_VARIANT,
            'title' => 'Plantilla social · '.$company->name,
            'prompt' => 'Plantilla informativa con titular y marca de la empresa.',
            'model' => 'social-template',
            'resolution' => self::WIDTH.'x'.self::HEIGHT,
            'quality' => 'high',
            'status' => AiImage::STATUS_GENERATED,
            'source_context' => [
                'origin' => 'social_template',
                'template' => [
                    'name' => 'informativa',
                    'company_id' => $company->id,
                    'source_image_id' => $source->id,
                    'hash' => $hash,
                ],
            ],
            'file_path' => $path,
            'mime_type' => 'image/jpeg',
        ]);
    }

    private function sourceImage(AiArticle $article): ?AiImage
    {
        return $article->images
            ->filter(fn (AiImage $image): bool => $image->model !== 'social-template'
                && $image->status === AiImage::STATUS_GENERATED
                && $image->type !== AiImage::TYPE_VIDEO
                && ! str_starts_with((string) $image->mime_type, 'video/')
                && filled($image->file_path)
                && Storage::disk('local')->exists($image->file_path))
            ->sortBy(fn (AiImage $image): int => $image->type === AiImage::TYPE_MAIN ? 0 : 1)
            ->first();
    }

    private function render(AiImage $source, Company $company, string $text): string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            throw new RuntimeException('El servidor necesita la extensión GD para crear la plantilla social.');
        }

        $image = @imagecreatefromstring(Storage::disk('local')->get((string) $source->file_path));

        if ($image === false) {
            throw new RuntimeException('La imagen elegida no es válida para crear la plantilla social.');
        }

        try {
            $canvas = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
            if ($canvas === false) {
                throw new RuntimeException('No fue posible preparar la plantilla social.');
            }

            try {
                imagealphablending($canvas, true);
                $this->copyCover($canvas, $image);
                $this->drawBottomOverlay($canvas);
                $this->drawBrand($canvas, $company);
                $this->drawHeadline($canvas, $text);

                ob_start();
                $encoded = imagejpeg($canvas, null, 92);
                $binary = ob_get_clean();

                if (! $encoded || ! is_string($binary) || $binary === '') {
                    throw new RuntimeException('No fue posible guardar la plantilla social.');
                }

                return $binary;
            } finally {
                $this->destroy($canvas);
            }
        } finally {
            $this->destroy($image);
        }
    }

    private function copyCover(\GdImage $canvas, \GdImage $source): void
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = max(self::WIDTH / $sourceWidth, self::HEIGHT / $sourceHeight);
        $width = (int) ceil($sourceWidth * $scale);
        $height = (int) ceil($sourceHeight * $scale);
        $x = (int) floor((self::WIDTH - $width) / 2);
        $y = (int) floor((self::HEIGHT - $height) / 2);

        imagecopyresampled($canvas, $source, $x, $y, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
    }

    private function drawBottomOverlay(\GdImage $canvas): void
    {
        for ($row = 0; $row < 420; $row++) {
            $alpha = min(112, 18 + (int) round(($row / 419) * 94));
            $black = imagecolorallocatealpha($canvas, 0, 0, 0, $alpha);
            imagefilledrectangle($canvas, 0, 660 + $row, self::WIDTH, 660 + $row, $black);
        }
    }

    private function drawBrand(\GdImage $canvas, Company $company): void
    {
        $left = 650;
        $top = 42;
        $width = 388;
        $height = 126;
        $background = imagecolorallocatealpha($canvas, 11, 38, 94, 12);
        $this->roundedRectangle($canvas, $left, $top, $left + $width, $top + $height, 42, $background);

        $logoPath = $company->socialLogoAbsolutePath();
        $logo = $logoPath ? @imagecreatefromstring((string) @file_get_contents($logoPath)) : false;

        if ($logo !== false) {
            try {
                $this->copyContained($canvas, $logo, $left + 22, $top + 18, $width - 44, $height - 36);
            } finally {
                $this->destroy($logo);
            }

            return;
        }

        $this->drawFittedText($canvas, $company->name, $left + 24, $top + 77, $width - 48, 31, [255, 255, 255], false);
    }

    private function drawHeadline(\GdImage $canvas, string $text): void
    {
        $fontSize = 48;
        $maxWidth = 950;
        $maxLines = 5;
        $lines = $this->wrap($text, $fontSize, $maxWidth);

        while (count($lines) > $maxLines && $fontSize > 30) {
            $fontSize -= 2;
            $lines = $this->wrap($text, $fontSize, $maxWidth);
        }

        $lines = array_slice($lines, 0, $maxLines);
        if ($lines === []) {
            return;
        }

        $lineHeight = (int) round($fontSize * 1.24);
        $startY = 1015 - ((count($lines) - 1) * $lineHeight);

        foreach ($lines as $index => $line) {
            $this->drawCenteredText($canvas, $line, 540, $startY + ($index * $lineHeight), $fontSize, [255, 255, 255], true);
        }
    }

    /** @return array<int, string> */
    private function wrap(string $text, int $fontSize, int $maxWidth): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $line = '';

        foreach ($words as $word) {
            $candidate = trim($line.' '.$word);
            if ($line !== '' && $this->textWidth($candidate, $fontSize) > $maxWidth) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $candidate;
            }
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    private function drawCenteredText(\GdImage $canvas, string $text, int $centerX, int $baselineY, int $fontSize, array $color, bool $shadow): void
    {
        $font = $this->font();
        if (! $font) {
            imagestring($canvas, 5, max(0, $centerX - (int) (strlen($text) * 4)), $baselineY - 16, $text, imagecolorallocate($canvas, ...$color));

            return;
        }

        $box = imagettfbbox($fontSize, 0, $font, $text);
        $width = abs((int) ($box[2] - $box[0]));
        $x = $centerX - (int) floor($width / 2);
        $foreground = imagecolorallocate($canvas, ...$color);

        if ($shadow) {
            $shadowColor = imagecolorallocatealpha($canvas, 0, 0, 0, 38);
            imagettftext($canvas, $fontSize, 0, $x + 3, $baselineY + 3, $shadowColor, $font, $text);
        }

        imagettftext($canvas, $fontSize, 0, $x, $baselineY, $foreground, $font, $text);
    }

    private function drawFittedText(\GdImage $canvas, string $text, int $x, int $baselineY, int $maxWidth, int $fontSize, array $color, bool $shadow): void
    {
        while ($fontSize > 16 && $this->textWidth($text, $fontSize) > $maxWidth) {
            $fontSize--;
        }

        $this->drawCenteredText($canvas, $text, $x + (int) floor($maxWidth / 2), $baselineY, $fontSize, $color, $shadow);
    }

    private function textWidth(string $text, int $fontSize): int
    {
        $font = $this->font();
        if (! $font) {
            return strlen($text) * imagefontwidth(5);
        }

        $box = imagettfbbox($fontSize, 0, $font, $text);

        return abs((int) ($box[2] - $box[0]));
    }

    private function font(): ?string
    {
        foreach ([
            '/usr/share/fonts/google-droid/DroidSans-Bold.ttf',
            '/System/Library/Fonts/Supplemental/Verdana Bold.ttf',
        ] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function copyContained(\GdImage $canvas, \GdImage $source, int $x, int $y, int $maxWidth, int $maxHeight): void
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min($maxWidth / $sourceWidth, $maxHeight / $sourceHeight);
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));
        $targetX = $x + (int) floor(($maxWidth - $width) / 2);
        $targetY = $y + (int) floor(($maxHeight - $height) / 2);

        imagecopyresampled($canvas, $source, $targetX, $targetY, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
    }

    private function roundedRectangle(\GdImage $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
    {
        imagefilledrectangle($image, $x1 + $radius, $y1, $x2 - $radius, $y2, $color);
        imagefilledrectangle($image, $x1, $y1 + $radius, $x2, $y2 - $radius, $color);
        imagefilledellipse($image, $x1 + $radius, $y1 + $radius, $radius * 2, $radius * 2, $color);
        imagefilledellipse($image, $x2 - $radius, $y1 + $radius, $radius * 2, $radius * 2, $color);
        imagefilledellipse($image, $x1 + $radius, $y2 - $radius, $radius * 2, $radius * 2, $color);
        imagefilledellipse($image, $x2 - $radius, $y2 - $radius, $radius * 2, $radius * 2, $color);
    }

    private function destroy(\GdImage $image): void
    {
        if (PHP_VERSION_ID < 80500) {
            imagedestroy($image);
        }
    }
}
